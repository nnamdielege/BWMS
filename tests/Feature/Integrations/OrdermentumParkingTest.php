<?php

namespace Tests\Feature\Integrations;

use App\Authorization\Permissions;
use App\Enums\OrderStatus;
use App\Integrations\Ordermentum\OrderIngestor;
use App\Integrations\Ordermentum\StockPushService;
use App\Mail\OrdermentumAlertMail;
use App\Mail\ReorderSummaryMail;
use App\Models\IntegrationInbox;
use App\Models\Order;
use App\Models\Product;
use App\Models\Reservation;
use App\Models\SyncAttempt;
use Database\Factories\ProductFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use Tests\Support\OrdermentumFixtures;
use Tests\Support\StockFixtures;
use Tests\TestCase;

/**
 * Orders that can't be filled as sent are parked loudly, never dropped (the 2026-11/12 loss:
 * a mapped pack that wasn't sellable made orders "ignored"), plus the one-off replay and
 * check-changes commands and the guard that keeps a sold pack sellable.
 */
class OrdermentumParkingTest extends TestCase
{
    use OrdermentumFixtures, RefreshDatabase, StockFixtures;

    private const ID = 'c354347a-687c-4f6b-afd7-89c059562bfe';

    private const V1 = '2026-12-08T04:47:23.585Z';

    private const V2 = '2026-12-09T01:00:00.000Z';

    private Product $coco;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedStockReferenceData();
        $this->configureOrdermentum(['push' => false]);
        config(['bwms.reorder_email_to' => 'owner@example.test']);
        Mail::fake();
        $this->coco = Product::factory()->withPack('Carton', 12)->create(['sku' => '774411', 'name' => 'OK COCO Chocolate']);
        $this->stockIn($this->coco, 120);
    }

    private function omOrder(string $id = self::ID, array $lines = [['id' => 'l1', 'variantId' => 'var-coco', 'sku' => '774411', 'quantity' => 3]], string $updatedAt = self::V1): array
    {
        return ['id' => $id, 'number' => 'OMO13547', 'status' => 'Paid', 'retailerId' => 'ret-1', 'updatedAt' => $updatedAt,
            'deliveryDate' => '2026-12-15T14:00:00.000Z', 'lineItems' => $lines];
    }

    private function fakeOrder(array $order): void
    {
        Http::swap(new Factory); // the first stub registered for a URL wins
        Http::fake(['api.om.test/v1/orders/'.$order['id'].'*' => Http::response($order)]);
    }

    private function row(string $id = self::ID, string $status = 'received', string $key = 'a', ?string $error = null): IntegrationInbox
    {
        return IntegrationInbox::create(['channel' => 'ordermentum', 'event' => 'order_created', 'external_id' => $id, 'dedupe_key' => str_repeat($key, 64),
            'status' => $status, 'error' => $error, 'payload' => json_encode(['event' => 'order_created', 'data' => ['id' => $id, 'updatedAt' => self::V1]])]);
    }

    /** The order in BWMS on Carton, then dispatched. */
    private function dispatchedOrder(): Order
    {
        $this->listing($this->coco, 'var-coco', unitBaseQty: 12);
        $this->fakeOrder($this->omOrder());
        $this->assertSame('processed', app(OrderIngestor::class)->ingest(self::ID));
        $order = Order::sole();
        $order->forceFill(['status' => OrderStatus::Dispatched])->save();

        return $order;
    }

    public function test_a_mapped_pack_that_isnt_sellable_parks_the_order_loudly_instead_of_ignoring_it()
    {
        $case = $this->coco->units()->create(['name' => 'Case', 'base_qty' => 24, 'purchasable' => true, 'sellable' => false]);
        $this->listing($this->coco, 'var-coco', unitBaseQty: 24);
        $this->fakeOrder($this->omOrder());
        $row = $this->row();

        $this->assertSame('needs_attention', app(OrderIngestor::class)->ingest(self::ID, $row));

        $row->refresh();
        $this->assertStringContainsString('774411 "Case"', $row->error);
        $this->assertSame(0, Order::count());
        $this->assertSame(0, Reservation::count());
        $this->assertSame(['var-coco' => self::ID], app(StockPushService::class)->heldVariants(), 'its SKU is held from pushes like an unmapped one');
        Mail::assertQueued(OrdermentumAlertMail::class, fn ($m) => $m->hasTo('owner@example.test') && str_contains($m->heading, 'OMO13547') && str_contains($m->intro, 'Case'));

        // A replay that parks again doesn't email again; once the pack is sellable, it goes through.
        app(OrderIngestor::class)->ingest(self::ID, $row->fresh());
        Mail::assertQueuedCount(1);
        $case->forceFill(['sellable' => true])->save();
        $this->assertSame('processed', app(OrderIngestor::class)->ingest(self::ID, $row->fresh()));
        $this->assertSame(72, Order::sole()->lines()->sole()->qty_base, '3 cases of 24');
    }

    public function test_an_update_to_a_dispatched_order_is_ignored_only_when_its_lines_are_unchanged()
    {
        $order = $this->dispatchedOrder();

        $this->fakeOrder($this->omOrder(updatedAt: self::V2)); // payment/status only
        $statusOnly = $this->row(key: 'b');
        $this->assertSame('ignored', app(OrderIngestor::class)->ingest(self::ID, $statusOnly));
        $this->assertStringContainsString('no line changes', $statusOnly->fresh()->error);
        Mail::assertNothingQueued();

        $this->fakeOrder($this->omOrder(lines: [
            ['id' => 'l1', 'variantId' => 'var-coco', 'quantity' => 5],
            ['id' => 'l9', 'variantId' => 'var-coco', 'quantity' => 1],
        ], updatedAt: '2026-12-10T00:00:00.000Z'));
        $changed = $this->row(key: 'c');
        $this->assertSame('needs_attention', app(OrderIngestor::class)->ingest(self::ID, $changed));

        $error = $changed->fresh()->error;
        $this->assertStringContainsString("{$order->number} is Dispatched", $error);
        $this->assertStringContainsString('774411: 3 Carton → 5 Carton', $error);
        $this->assertStringContainsString('774411: added 1 Carton', $error);
        $this->assertSame(36, $order->lines()->sole()->qty_base, 'BWMS did not change the order');
        Mail::assertQueued(OrdermentumAlertMail::class, fn ($m) => str_contains($m->intro, '3 Carton → 5 Carton'));

        // In BWMS already: the warning can be acknowledged (dismissed) on the Sync screen.
        $this->actingAs($this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER))
            ->post(route('sync.inbox.dismiss', $changed), ['reason' => 'customer told'])->assertSessionHasNoErrors();
        $this->assertSame('dismissed', $changed->fresh()->status);
    }

    public function test_a_removed_line_counts_as_a_change()
    {
        $order = $this->dispatchedOrder();
        // l1 taken off and a new line put on (Ordermentum gives each line its own id).
        $this->fakeOrder($this->omOrder(lines: [['id' => 'l2', 'variantId' => 'var-coco', 'quantity' => 2]], updatedAt: self::V2));

        $plan = app(OrderIngestor::class)->assess(app(OrderIngestor::class)->fetchOrder(self::ID));

        $this->assertSame('needs_attention', $plan['outcome']);
        $this->assertSame(['774411: added 2 Carton', '774411: removed (was 3 Carton)'], $plan['changes']);
        $this->assertSame(36, $order->lines()->sole()->qty_base);
    }

    public function test_a_product_seen_for_the_first_time_emails_once_naming_it_and_the_waiting_order()
    {
        $this->fakeOrder($this->omOrder(lines: [['id' => 'l1', 'variantId' => 'var-new', 'sku' => 'ETN-IT-MHB-325', 'name' => 'Eternity Mango', 'quantity' => 1]]));
        app(OrderIngestor::class)->ingest(self::ID, $this->row());

        Mail::assertQueued(OrdermentumAlertMail::class, fn ($m) => str_contains($m->heading, 'ETN-IT-MHB-325 Eternity Mango')
            && $m->lists['Waiting orders'] === ['OMO13547 ('.self::ID.')']);

        $other = '14b6d54a-74b2-4417-bc1b-089ac9c1debd';
        $this->fakeOrder($this->omOrder($other, [['id' => 'l1', 'variantId' => 'var-new', 'sku' => 'ETN-IT-MHB-325', 'quantity' => 1]]));
        app(OrderIngestor::class)->ingest($other, $this->row($other, key: 'b'));
        Mail::assertQueuedCount(1);
    }

    public function test_parked_orders_show_on_the_dashboard_and_in_the_7am_email()
    {
        $this->row(status: 'needs_mapping');
        $this->row(status: 'needs_mapping', key: 'b'); // same order: counted once
        $this->row('2093a027-7b7d-454c-9cb5-0d6efcb605ae', 'needs_attention', 'c', 'Pack not sellable: …');
        $this->row('19d2b6fc-7fe0-45e9-88a1-84a52bff6d35', 'failed', 'd');
        $this->row('b9ea9cae-818d-4fd3-9bb6-05f56b855594', 'ignored', 'e');

        $this->actingAs($this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER))->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('widgets.ordermentum_parked', ['needs_mapping' => 1, 'needs_attention' => 1, 'failed' => 1]));

        $this->artisan('reorder:daily-email', ['--force' => true])->assertSuccessful();
        Mail::assertSent(ReorderSummaryMail::class, fn ($m) => $m->ordermentum['counts'] === ['needs_mapping' => 1, 'needs_attention' => 1, 'failed' => 1]
            && count($m->ordermentum['rows']) === 3 && str_contains($m->render(), 'Ordermentum orders waiting'));
    }

    public function test_replay_needs_named_orders_and_a_dry_run_writes_nothing()
    {
        $this->artisan('channels:ordermentum-replay')->assertFailed();
        $this->artisan('channels:ordermentum-replay', ['--only' => ['OMO13547']])->expectsOutputToContain("isn't an Ordermentum order id")->assertFailed();

        $this->listing($this->coco, 'var-coco', unitBaseQty: 12);
        $this->fakeOrder($this->omOrder());
        $this->artisan('channels:ordermentum-replay', ['--only' => [self::ID], '--dry-run' => true])
            ->expectsOutputToContain('would create the order')->assertSuccessful();

        $this->assertSame([0, 0, 0], [IntegrationInbox::count(), Order::count(), SyncAttempt::count()]);
    }

    public function test_replay_creates_the_named_order_once_and_only_that_one()
    {
        $this->listing($this->coco, 'var-coco', unitBaseQty: 12);
        $dropped = $this->row(status: 'ignored', error: '774411: pack "Case" is not sellable.');
        $this->row('14b6d54a-74b2-4417-bc1b-089ac9c1debd', 'ignored', 'b', 'ETN-IT-MHB-325: pack "Case" is not sellable.');
        $this->fakeOrder($this->omOrder());

        $this->artisan('channels:ordermentum-replay', ['--only' => [self::ID]])->expectsOutputToContain('processed')->assertSuccessful();
        $this->artisan('channels:ordermentum-replay', ['--only' => [self::ID]])->assertSuccessful(); // again: no second order

        $order = Order::sole();
        $this->assertSame(self::ID, $order->external_ref);
        $this->assertSame(36, $order->lines()->sole()->qty_base, '3 cartons of 12');
        $this->assertSame('ignored', $dropped->fresh()->status, 'the old row is history; the run has its own row');
        $this->assertSame(2, IntegrationInbox::where('event', 'manual_replay')->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'sync_inbox_replayed']);
    }

    public function test_dismiss_mode_dismisses_dropped_orders_at_ordermentums_current_version()
    {
        $id = '14b6d54a-74b2-4417-bc1b-089ac9c1debd';
        $user = $this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER);
        $dropped = $this->row($id, 'ignored', 'a', 'ETN-IT-MHB-325: pack "Case" is not sellable.');
        $this->listing($this->coco, 'var-coco', unitBaseQty: 12); // the pack is fine now
        $this->fakeOrder($this->omOrder($id, updatedAt: self::V2)); // changed in Ordermentum after the dropped event

        $this->artisan('channels:ordermentum-replay', ['--only' => [$id], '--dismiss' => 'fulfilled outside WMS – products unmapped'])
            ->expectsOutputToContain('--user')->assertFailed();
        $this->artisan('channels:ordermentum-replay', ['--only' => [$id], '--dismiss' => 'fulfilled outside WMS – products unmapped', '--user' => $user->email, '--dry-run' => true])
            ->expectsOutputToContain('would dismiss')->assertSuccessful();
        $this->assertSame('ignored', $dropped->fresh()->status);

        $this->artisan('channels:ordermentum-replay', ['--only' => [$id], '--dismiss' => 'fulfilled outside WMS – products unmapped', '--user' => $user->email])
            ->expectsOutputToContain('dismissed 1 event')->assertSuccessful();

        $dropped->refresh();
        $this->assertSame(['dismissed', $user->id, 'fulfilled outside WMS – products unmapped'], [$dropped->status, $dropped->dismissed_by, $dropped->dismiss_reason]);
        $this->assertSame((int) Carbon::parse(self::V2)->getPreciseTimestamp(3), (int) $dropped->dismissed_version, 'the current Ordermentum version, not the dropped event\'s');

        // Replaying it now (or a poll at that version) keeps it out.
        $this->artisan('channels:ordermentum-replay', ['--only' => [$id]])->expectsOutputToContain('dismissed')->assertFailed();
        $this->assertSame(0, Order::count());
    }

    public function test_check_changes_lists_dispatched_orders_whose_lines_changed_and_writes_nothing()
    {
        $order = $this->dispatchedOrder();
        $this->row(status: 'ignored', key: 'z', error: "{$order->number} is Dispatched and cannot be changed.");
        $this->fakeOrder($this->omOrder(lines: [['id' => 'l1', 'variantId' => 'var-coco', 'quantity' => 4]], updatedAt: self::V2));
        $counts = fn () => [IntegrationInbox::count(), SyncAttempt::count(), Order::count(), $order->lines()->sole()->qty_base, $order->fresh()->status];
        $before = $counts();

        $this->artisan('channels:ordermentum-check-changes')
            ->expectsOutputToContain('774411: 3 Carton → 4 Carton')
            ->expectsOutputToContain('1 with line changes')->assertSuccessful();

        $this->assertSame($before, $counts());
    }

    public function test_a_pack_a_channel_sells_must_stay_sellable_and_cant_be_removed()
    {
        $manager = $this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER);
        $this->listing($this->coco, 'var-coco', unitBaseQty: 12);
        $each = ProductFactory::unitOf($this->coco, 1);
        $carton = ProductFactory::unitOf($this->coco, 12);
        $payload = fn (array $units) => ['sku' => $this->coco->sku, 'name' => $this->coco->name, 'base_unit' => 'bottle', 'is_active' => true, 'units' => $units];

        $this->actingAs($manager)->put(route('products.update', $this->coco), $payload([
            ['id' => $each->id, 'name' => 'Each', 'base_qty' => 1],
            ['id' => $carton->id, 'name' => 'Carton', 'base_qty' => 12, 'sellable' => false],
        ]))->assertSessionHasErrors(['units' => 'Pack "Carton" is sold on Ordermentum, so it must stay sellable. Point the listing at another pack first.']);
        $this->assertTrue($carton->fresh()->sellable);

        $this->actingAs($manager)->put(route('products.update', $this->coco), $payload([
            ['id' => $each->id, 'name' => 'Each', 'base_qty' => 1],
        ]))->assertSessionHasErrors(['units' => 'Pack size "Carton" is sold on Ordermentum and cannot be removed. Point the listing at another pack first.']);
        $this->assertNotNull($carton->fresh());

        // A pack no channel sells can still be made unsellable.
        $this->actingAs($manager)->put(route('products.update', $this->coco), $payload([
            ['id' => $each->id, 'name' => 'Each', 'base_qty' => 1, 'sellable' => false],
            ['id' => $carton->id, 'name' => 'Carton', 'base_qty' => 12],
        ]))->assertSessionHasNoErrors();
        $this->assertFalse($each->fresh()->sellable);
    }
}
