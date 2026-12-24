<?php

namespace App\Console\Commands;

use App\Enums\MovementType;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * NFR-9: asserts the balance projection equals SUM(ledger) for every slot, and that each
 * order line's dispatched count equals the sale movements posted for it.
 * Scheduled nightly; exits non-zero and logs an error on drift.
 */
class VerifyStockBalances extends Command
{
    protected $signature = 'stock:verify';

    protected $description = 'Check stock_balances and dispatched counts against the stock_movements ledger';

    private const PACK_REASON = 'Pack size changed after dispatch (Nov-Dec 2026); dispatched is right and stock was corrected by stocktake. Reviewed 2026-12-24.';

    /**
     * Mismatches reviewed and left as they are, by order line id. Each covers exactly these
     * figures on this order: the same line with any other figures fails like the rest.
     */
    public const KNOWN_LINE_EXCEPTIONS = [
        107 => ['order' => 'SO-2026-00020', 'ledger' => 5, 'dispatched' => 1, 'reason' => self::PACK_REASON],
        108 => ['order' => 'SO-2026-00020', 'ledger' => 5, 'dispatched' => 1, 'reason' => self::PACK_REASON],
        109 => ['order' => 'SO-2026-00020', 'ledger' => 4, 'dispatched' => 1, 'reason' => self::PACK_REASON],
        1520 => ['order' => 'SO-2026-00219', 'ledger' => 6, 'dispatched' => 1, 'reason' => self::PACK_REASON],
    ];

    public function handle(): int
    {
        $balancesOk = $this->checkBalances();
        $linesOk = $this->checkOrderLines();

        return $balancesOk && $linesOk ? self::SUCCESS : self::FAILURE;
    }

    private function checkOrderLines(): bool
    {
        [$known, $bad] = collect(self::findLineMismatches())->partition(fn (array $r) => self::isKnown($r));
        if ($known->isNotEmpty()) {
            $this->line($known->count().' known exception(s), not counted as a failure:');
            $this->table(['order', 'order_line_id', 'sku', 'ledger', 'dispatched', 'reason'],
                $known->map(fn (array $r) => $r + ['reason' => self::KNOWN_LINE_EXCEPTIONS[$r['order_line_id']]['reason']])->all());
        }
        if ($bad->isEmpty()) {
            $this->info('Dispatched counts match the ledger.');

            return true;
        }

        $this->error($bad->count().' order line(s) dispatched a different quantity from their sale movements:');
        $this->table(['order', 'order_line_id', 'sku', 'ledger', 'dispatched'], $bad->all());
        Log::error('Dispatched counts differ from the ledger', ['count' => $bad->count(), 'sample' => $bad->take(20)->values()->all()]);

        return false;
    }

    private static function isKnown(array $r): bool
    {
        $e = self::KNOWN_LINE_EXCEPTIONS[$r['order_line_id']] ?? null;

        return $e !== null && $e['order'] === $r['order'] && $e['ledger'] === $r['ledger'] && $e['dispatched'] === $r['dispatched'];
    }

    /**
     * Order lines whose dispatched count isn't what their pick lines' sale movements took out.
     * Services are dispatched without a movement, so they count only if they have one.
     *
     * @return list<array{order: string, order_line_id: int, sku: string, ledger: int, dispatched: int}>
     */
    public static function findLineMismatches(): array
    {
        return DB::table('order_lines as ol')
            ->join('orders as o', 'o.id', '=', 'ol.order_id')
            ->join('products as p', 'p.id', '=', 'ol.product_id')
            ->leftJoin('pick_list_lines as pll', 'pll.order_line_id', '=', 'ol.id')
            ->leftJoin('stock_movements as sm', fn ($j) => $j->on('sm.idempotency_key', '=', DB::raw("CONCAT('disp:', pll.id)"))->where('sm.type', MovementType::Sale->value))
            ->groupBy('ol.id', 'o.number', 'p.sku', 'p.is_stock_tracked', 'ol.qty_dispatched_base')
            ->selectRaw('o.number, ol.id, p.sku, ol.qty_dispatched_base AS dispatched, COALESCE(SUM(-sm.qty), 0) AS ledger')
            ->havingRaw('ledger <> dispatched AND (p.is_stock_tracked = 1 OR ledger <> 0)')
            ->orderBy('ol.id')->get()
            ->map(fn ($r) => ['order' => $r->number, 'order_line_id' => (int) $r->id, 'sku' => $r->sku, 'ledger' => (int) $r->ledger, 'dispatched' => (int) $r->dispatched])
            ->all();
    }

    private function checkBalances(): bool
    {
        $drift = self::findDrift();

        if ($drift === []) {
            $this->info('Stock balances match the ledger.');

            return true;
        }

        $this->error(count($drift).' balance(s) differ from the ledger:');
        $this->table(['product_id', 'location_id', 'batch_key', 'balance', 'ledger'], $drift);
        Log::error('Stock balance drift detected', ['count' => count($drift), 'sample' => array_slice($drift, 0, 20)]);

        return false;
    }

    /** @return list<array{product_id:int, location_id:int, batch_key:int, balance:int, ledger:int}> */
    public static function findDrift(): array
    {
        $ledger = DB::table('stock_movements')
            ->selectRaw('product_id, location_id, COALESCE(batch_id, 0) as batch_key, SUM(qty) as qty')
            ->groupBy('product_id', 'location_id', DB::raw('COALESCE(batch_id, 0)'))
            ->get()
            ->keyBy(fn ($r) => "{$r->product_id}-{$r->location_id}-{$r->batch_key}");

        $balances = DB::table('stock_balances')->get(['product_id', 'location_id', 'batch_key', 'on_hand'])
            ->keyBy(fn ($r) => "{$r->product_id}-{$r->location_id}-{$r->batch_key}");

        $drift = [];
        foreach ($ledger->keys()->merge($balances->keys())->unique() as $key) {
            $l = (int) ($ledger[$key]->qty ?? 0);
            $b = (int) ($balances[$key]->on_hand ?? 0);
            if ($l !== $b) {
                [$p, $loc, $bk] = array_map('intval', explode('-', $key));
                $drift[] = ['product_id' => $p, 'location_id' => $loc, 'batch_key' => $bk, 'balance' => $b, 'ledger' => $l];
            }
        }

        return $drift;
    }
}
