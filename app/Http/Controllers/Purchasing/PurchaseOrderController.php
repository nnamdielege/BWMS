<?php

namespace App\Http\Controllers\Purchasing;

use App\Enums\PurchaseOrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApprovePurchaseOrderRequest;
use App\Jobs\SendPurchaseOrderEmail;
use App\Models\Location;
use App\Models\ProductUnit;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderEmail;
use App\Models\PurchaseOrderLine;
use App\Models\Receipt;
use App\Models\ReceiptLine;
use App\Models\Supplier;
use App\Services\Purchasing\OverBudget;
use App\Services\Purchasing\Pallets\PalletCalculator;
use App\Services\Purchasing\Pallets\PalletFill;
use App\Services\Purchasing\Pallets\PalletMinimumNotMet;
use App\Services\Purchasing\PurchaseOrderPdf;
use App\Services\Purchasing\PurchaseOrderService;
use App\Services\Purchasing\PurchasingBudgetService;
use App\Services\Purchasing\ReorderService;
use App\Services\Reports\MarginMath;
use App\Services\Reports\PackPricing;
use App\Services\Stock\Exceptions\StockException;
use App\Support\Audit;
use App\Support\BusinessDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseOrderController extends Controller
{
    public function __construct(private PurchaseOrderService $orders, private PurchasingBudgetService $budgets, private PalletCalculator $pallets) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', Rule::in(array_merge(['open', 'all'], array_column(PurchaseOrderStatus::cases(), 'value')))],
            'supplier_id' => ['nullable', 'integer'],
        ]);
        $status = $filters['status'] ?? 'open';

        $orders = PurchaseOrder::with(['supplier:id,name', 'site:id,code,name', 'latestEmail'])
            ->when($filters['q'] ?? null, fn ($q, $t) => $q->where('number', 'like', "%{$t}%"))
            ->when($filters['supplier_id'] ?? null, fn ($q, $s) => $q->where('supplier_id', $s))
            ->when($status === 'open', fn ($q) => $q->whereIn('status', PurchaseOrderStatus::values(array_filter(PurchaseOrderStatus::cases(), fn ($s) => $s->isOpen()))))
            ->when(! in_array($status, ['open', 'all'], true), fn ($q) => $q->where('status', $status))
            ->latest('id')->paginate(50)->withQueryString()
            ->through(fn (PurchaseOrder $po) => [
                'id' => $po->id,
                'number' => $po->number,
                'status' => $po->status->value,
                'status_label' => $po->status->label(),
                'supplier' => $po->supplier->name,
                'site' => $po->site->name,
                'order_date' => $po->order_date->toDateString(),
                'expected_date' => $po->expected_date?->toDateString(),
                'overdue' => $po->status->canReceive() && $po->expected_date && $po->expected_date->toDateString() < BusinessDate::today(),
                'payment_due_date' => $po->payment_due_date?->toDateString(),
                'over_budget' => $po->override_reason !== null,
                'paid' => $po->paid_at !== null,
                'total' => $po->total,
                'legacy' => $po->legacy_id !== null,
                // The latest email's failure reason (also while it is still being retried).
                'email_error' => $po->latestEmail && $po->latestEmail->status !== 'sent' ? $po->latestEmail->error : null,
            ]);

        return Inertia::render('purchase-orders/Index', [
            'orders' => $orders,
            'filters' => ['q' => $filters['q'] ?? '', 'status' => $status, 'supplier_id' => $filters['supplier_id'] ?? null],
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'statuses' => collect(PurchaseOrderStatus::cases())->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()]),
            'canManage' => $request->user()->can('purchase_orders.manage'),
            'budget' => $this->budgets->summary(),
        ]);
    }

    /** "Generate suggestions": the same run as the Monday purchasing:suggest. */
    public function suggest(Request $request, ReorderService $reorder): RedirectResponse
    {
        $this->budgets->ensureCurrentWeek(); // as the Monday run: this week's budget from the estimate, if none
        $results = $this->guard(fn () => $reorder->draftPurchaseOrders($request->user()));
        $counts = $results->countBy('action');
        Audit::record('purchase_orders_suggested', meta: ['source' => 'button'] + $counts->all());
        if ($results->isEmpty()) {
            return back()->with('success', 'Nothing to order: no suggested POs needed.');
        }
        $below = $results->where('below_minimum', true)->count();
        $filled = $results->filter(fn ($r) => ($r['po']->pallet_top_up['status'] ?? null) === 'filled' && $r['action'] !== 'cancelled')->count();
        $short = $results->filter(fn ($r) => ($r['po']->pallet_top_up['status'] ?? null) === 'not_filled' && $r['action'] !== 'cancelled')->count();
        $parts = collect(['created', 'updated', 'cancelled'])->filter(fn ($a) => $counts[$a] ?? 0)->map(fn ($a) => "{$counts[$a]} {$a}")->implode(', ');

        return redirect()->route('purchase-orders.index', ['status' => 'suggested'])
            ->with('success', "Suggested POs: {$parts}.".($below ? " {$below} below the supplier's minimum order." : '')
                .($filled ? " {$filled} topped up to the pallet minimum." : '').($short ? " {$short} couldn't be topped up to the pallet minimum: open it to see why." : ''));
    }

    public function approve(ApprovePurchaseOrderRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        try {
            $po = $this->orders->approve($purchaseOrder, $request->user(), $request->boolean('override'), $request->input('override_reason'), $this->palletReason($request));
        } catch (PalletMinimumNotMet $e) {
            throw ValidationException::withMessages(['pallet' => $e->getMessage()]);
        } catch (OverBudget $e) {
            throw ValidationException::withMessages(['budget' => $e->getMessage()]);
        } catch (StockException $e) {
            throw ValidationException::withMessages(['po' => $e->getMessage()]);
        }

        return back()->with('success', "{$po->number} approved".($po->override_reason ? ' over budget' : '').'.');
    }

    public function markPaid(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->guard(fn () => $this->orders->markPaid($purchaseOrder, $request->user()));

        return back()->with('success', "{$purchaseOrder->number} marked paid.");
    }

    public function create(): Response
    {
        return Inertia::render('purchase-orders/Form', $this->formProps(null));
    }

    public function store(Request $request): RedirectResponse
    {
        $po = $this->guard(fn () => $this->orders->saveDraft(null, $this->validated($request), $request->user()));

        return redirect()->route('purchase-orders.show', $po)->with('success', "{$po->number} created as draft.");
    }

    public function edit(PurchaseOrder $purchaseOrder): Response|RedirectResponse
    {
        if (! $purchaseOrder->status->isEditable()) {
            return redirect()->route('purchase-orders.show', $purchaseOrder)->with('error', 'Only draft POs can be edited.');
        }

        return Inertia::render('purchase-orders/Form', $this->formProps($purchaseOrder));
    }

    public function update(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        // Saved by a person, a suggested PO becomes a draft, so the next suggestion run leaves it alone.
        $this->guard(fn () => $this->orders->saveDraft($purchaseOrder, $this->validated($request), $request->user(), PurchaseOrderStatus::Draft));

        return redirect()->route('purchase-orders.show', $purchaseOrder)->with('success', "{$purchaseOrder->number} saved.");
    }

    public function show(Request $request, PurchaseOrder $purchaseOrder): Response
    {
        $po = $purchaseOrder->load(['supplier', 'site', 'lines.product.units', 'lines.product.channelListings', 'lines.unit:id,name,base_qty',
            'receipts.receiver:id,name', 'receipts.lines.location.parent', 'receipts.lines.batch', 'emails.queuer:id,name', 'creator:id,name',
            'approver:id,name', 'payer:id,name', 'palletOverrider:id,name']);
        $user = $request->user();
        // Worked out live until it's approved (or sent) with a result; after that, what was recorded then.
        $palletOpen = $po->status->canApprove() || ($po->status === PurchaseOrderStatus::Approved && $po->pallet_check === null);
        $pallet = $palletOpen ? $this->pallets->forPurchaseOrder($po) : $po->pallet_check;
        $min = $po->supplier->min_order_value !== null ? (float) $po->supplier->min_order_value : null;

        return Inertia::render('purchase-orders/Show', [
            'po' => [
                ...$po->only(['id', 'number', 'supplier_ref', 'notes', 'subtotal', 'tax_total', 'total', 'close_reason', 'legacy_status']),
                'status' => $po->status->value,
                'status_label' => $po->status->label(),
                'order_date' => $po->order_date->toDateString(),
                'expected_date' => $po->expected_date?->toDateString(),
                'sent_at' => $po->sent_at?->toIso8601String(),
                'supplier' => $po->supplier->only(['id', 'name', 'email', 'cc_emails', 'contact_name']),
                'site' => $po->site->name,
                'created_by' => $po->creator?->name,
                'legacy' => $po->legacy_id !== null,
                'payment_due_date' => $po->payment_due_date?->toDateString(),
                'payment_terms' => $po->supplier->payment_terms,
                'payment_terms_days' => $po->supplier->payment_terms_days,
                'approved_at' => $po->approved_at?->toIso8601String(),
                'approved_by' => $po->approver?->name,
                'override_reason' => $po->override_reason,
                'paid_at' => $po->paid_at?->toIso8601String(),
                'paid_by' => $po->payer?->name,
                'min_order_value' => $min,
                'below_minimum' => $min !== null && (float) $po->subtotal < $min,
                'pallet' => $pallet,
                'pallet_top_up' => $this->palletTopUp($po, $pallet),
                'pallet_blocked' => $palletOpen && $pallet !== null && $pallet['status'] !== PalletCalculator::MET,
                'pallet_override' => $po->pallet_override_reason === null ? null : [
                    'reason' => $po->pallet_override_reason, 'by' => $po->palletOverrider?->name, 'at' => $po->pallet_override_at?->toIso8601String(),
                ],
                'lines' => $po->lines->map(fn (PurchaseOrderLine $l) => [
                    'id' => $l->id,
                    'product' => $l->product->only(['id', 'sku', 'name', 'base_unit', 'is_batch_tracked']),
                    ...$this->lineMargin($l),
                    'unit' => $l->unit->name,
                    'base_qty_per_unit' => $l->base_qty_per_unit,
                    'qty_ordered' => $l->qty_ordered,
                    'qty_ordered_base' => $l->qty_ordered_base,
                    'qty_received_base' => $l->qty_received_base,
                    'qty_rejected_base' => $l->qty_rejected_base,
                    'unit_cost' => $l->unit_cost,
                    'tax_rate' => $l->tax_rate,
                    'line_subtotal' => $l->line_subtotal,
                    'notes' => $l->notes,
                    'suggestion' => $l->suggestion,
                ]),
                'receipts' => $po->receipts->map(fn (Receipt $r) => [
                    'id' => $r->id,
                    'number' => $r->number,
                    'received_at' => $r->received_at->toIso8601String(),
                    'received_by' => $r->receiver->name,
                    'supplier_ref' => $r->supplier_ref,
                    'lines' => $r->lines->map(fn (ReceiptLine $rl) => [
                        'po_line_id' => $rl->purchase_order_line_id,
                        'accepted' => $rl->qty_accepted_base,
                        'damaged' => $rl->qty_damaged_base,
                        'rejected' => $rl->qty_rejected_base,
                        'location' => $rl->location?->path(),
                        'batch' => $rl->batch?->label(),
                        'reason' => $rl->discrepancy_reason,
                        'note' => $rl->note,
                    ]),
                ]),
                'emails' => $po->emails->map(fn (PurchaseOrderEmail $e) => [
                    'id' => $e->id, 'to' => $e->to, 'cc' => $e->cc, 'status' => $e->status, 'error' => $e->error,
                    'queued_by' => $e->queuer?->name, 'created_at' => $e->created_at->toIso8601String(), 'sent_at' => $e->sent_at?->toIso8601String(),
                ]),
            ],
            'can' => [
                'manage' => $user->can('purchase_orders.manage'),
                'receive' => $user->can('receiving.perform') && $po->status->canReceive(),
                'edit' => $user->can('purchase_orders.manage') && $po->status->isEditable(),
                'approve' => $user->can('purchase_orders.manage') && $po->status->canApprove(),
                'override_minimum' => $user->can('purchase_orders.override_minimum'),
                'pay' => $user->can('purchase_orders.manage') && $po->paid_at === null && in_array($po->status, PurchaseOrderStatus::PAYABLE, true),
            ],
            // This week's position; for a PO awaiting approval, also whether approving it would go over.
            'budget' => $po->status->canApprove() ? $this->budgets->check($po) : $this->budgets->summary(),
            'gmThreshold' => self::GM_WARN_PERCENT,
        ]);
    }

    /** Lines under this gross margin are highlighted. */
    public const GM_WARN_PERCENT = 26;

    /** Sell price for the line's pack (PackPricing, as the margin reports) and GM % at the PO cost. @return array{sell_price: ?float, gm_percent: ?float} */
    private function lineMargin(PurchaseOrderLine $l): array
    {
        $sell = PackPricing::sellFor($l->product, $l->base_qty_per_unit);

        return ['sell_price' => $sell === null ? null : round($sell, 2), 'gm_percent' => MarginMath::gmPercent($sell, (float) $l->unit_cost)];
    }

    public function markSent(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $request->validate(ApprovePurchaseOrderRequest::palletRules(), ApprovePurchaseOrderRequest::palletMessages());
        $this->guard(fn () => $this->orders->markSent($purchaseOrder, $request->user(), $this->palletReason($request)));

        return back()->with('success', "{$purchaseOrder->number} marked as sent.");
    }

    /** Queue the PO email (PDF attached by the job). An approved PO becomes "sent". */
    public function email(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $data = $request->validate([
            'to' => ['required', 'email', 'max:255'],
            'cc' => ['nullable', 'string', 'max:512'],
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['nullable', 'string', 'max:5000'],
        ]);
        $request->validate(ApprovePurchaseOrderRequest::palletRules(), ApprovePurchaseOrderRequest::palletMessages());
        abort_if(in_array($purchaseOrder->status, [PurchaseOrderStatus::Cancelled], true), 422, 'Cancelled POs cannot be emailed.');

        $this->guard(fn () => $this->orders->markSent($purchaseOrder, $request->user(), $this->palletReason($request)));
        $email = $purchaseOrder->emails()->create($data + ['queued_by' => $request->user()->id, 'status' => 'queued']);
        SendPurchaseOrderEmail::dispatch($email);

        return back()->with('success', "Email to {$data['to']} queued.");
    }

    public function retryEmail(Request $request, PurchaseOrder $purchaseOrder, PurchaseOrderEmail $email): RedirectResponse
    {
        abort_unless($email->purchase_order_id === $purchaseOrder->id, 404);
        abort_unless($email->status === 'failed', 422, 'Only failed emails can be retried.');

        $email->forceFill(['status' => 'queued', 'error' => null])->save();
        SendPurchaseOrderEmail::dispatch($email);

        return back()->with('success', 'Email re-queued.');
    }

    public function cancel(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $this->guard(fn () => $this->orders->cancel($purchaseOrder, $request->user(), $data['reason'] ?? null));

        return back()->with('success', "{$purchaseOrder->number} cancelled.");
    }

    public function closeShort(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->guard(fn () => $this->orders->closeShort($purchaseOrder, $request->user(), $data['reason']));

        return back()->with('success', "{$purchaseOrder->number} closed short.");
    }

    public function pdf(PurchaseOrder $purchaseOrder, PurchaseOrderPdf $pdf): HttpResponse
    {
        return response($pdf->render($purchaseOrder), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$pdf->filename($purchaseOrder).'"',
        ]);
    }

    /** The PO form's pallet panel: the lines as typed, nothing saved. */
    public function palletPreview(Request $request): JsonResponse
    {
        [$supplier, $lines] = $this->palletInput($request);

        return response()->json(['pallet' => $this->pallets->check($supplier, $lines)]);
    }

    /** "Fill pallet" on the PO form: suggestions only, nothing saved. */
    public function palletFill(Request $request, PalletFill $fill): JsonResponse
    {
        [$supplier, $lines, $po] = $this->palletInput($request);

        return response()->json($fill->suggest($supplier, $lines, $po) ?? abort(422, 'This supplier has no pallet minimum.'));
    }

    /** @return array{0: Supplier, 1: list<array{product_id: int, qty_base: int}>, 2: ?PurchaseOrder} */
    private function palletInput(Request $request): array
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'purchase_order_id' => ['nullable', 'integer', 'exists:purchase_orders,id'],
            'lines' => ['present', 'array', 'max:200'],
            'lines.*.product_unit_id' => ['required', 'integer', 'exists:product_units,id'],
            'lines.*.qty_ordered' => ['nullable', 'integer', 'min:0', 'max:1000000'], // blank while it's being typed
        ]);
        $units = ProductUnit::whereIn('id', array_column($data['lines'], 'product_unit_id'))->get()->keyBy('id');

        return [
            Supplier::findOrFail($data['supplier_id']),
            array_map(fn ($l) => ['product_id' => $units[$l['product_unit_id']]->product_id, 'qty_base' => $units[$l['product_unit_id']]->toBase((int) ($l['qty_ordered'] ?? 0))], $data['lines']),
            isset($data['purchase_order_id']) ? PurchaseOrder::find($data['purchase_order_id']) : null,
        ];
    }

    /** What the suggestion added to reach the pallet minimum, or why it couldn't, unless it has been met since. */
    private function palletTopUp(PurchaseOrder $po, ?array $check): ?array
    {
        $met = $check === null || $check['status'] === PalletCalculator::MET;

        return ($po->pallet_top_up['status'] ?? null) === 'not_filled' && $met ? null : $po->pallet_top_up;
    }

    /** The reason for going below the pallet minimum, only when the override is ticked. */
    private function palletReason(Request $request): ?string
    {
        return $request->boolean('pallet_override') ? $request->input('pallet_override_reason') : null;
    }

    /** @return array<string, mixed> */
    private function formProps(?PurchaseOrder $po): array
    {
        $po?->load(['lines.product.units:id,product_id,name,base_qty,purchasable', 'lines.product:id,sku,name,base_unit,avg_cost']);

        return [
            'po' => $po ? [
                ...$po->only(['id', 'number', 'supplier_id', 'site_id', 'supplier_ref', 'notes']),
                'order_date' => $po->order_date->toDateString(),
                'expected_date' => $po->expected_date?->toDateString(),
                'pallet_top_up' => $this->palletTopUp($po, $this->pallets->forPurchaseOrder($po)),
                'lines' => $po->lines->map(fn (PurchaseOrderLine $l) => [
                    'product' => $l->product, 'product_unit_id' => $l->product_unit_id, 'qty_ordered' => $l->qty_ordered,
                    'unit_cost' => $l->unit_cost, 'tax_rate' => $l->tax_rate, 'notes' => $l->notes, 'suggestion' => $l->suggestion,
                ]),
            ] : null,
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name', 'min_order_pallets']),
            'sites' => Location::where('type', Location::TYPE_SITE)->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'today' => BusinessDate::today(),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'site_id' => ['required', 'integer', 'exists:locations,id'],
            'order_date' => ['required', 'date'],
            'expected_date' => ['nullable', 'date', 'after_or_equal:order_date'],
            'supplier_ref' => ['nullable', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'lines.*.product_unit_id' => ['required', 'integer', 'exists:product_units,id'],
            'lines.*.qty_ordered' => ['required', 'integer', 'min:1', 'max:1000000'],
            'lines.*.unit_cost' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'lines.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.notes' => ['nullable', 'string', 'max:255'],
        ]);
    }

    private function guard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (PalletMinimumNotMet $e) {
            throw ValidationException::withMessages(['pallet' => $e->getMessage()]);
        } catch (StockException $e) {
            throw ValidationException::withMessages(['po' => $e->getMessage()]);
        }
    }
}
