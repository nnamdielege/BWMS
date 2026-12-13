<?php

namespace Tests\Feature\Integrations;

use App\Authorization\Permissions;
use App\Integrations\Ordermentum\OrderIngestor;
use App\Jobs\ProcessOrdermentumOrder;
use App\Models\ChannelUnmappedVariant;
use App\Models\IntegrationInbox;
use App\Models\Order;
use App\Models\Product;
use App\Models\Reservation;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Support\OrdermentumFixtures;
use Tests\Support\StockFixtures;
use Tests\TestCase;

/** Dismissing a parked Ordermentum order on the Sync screen (filled outside BWMS, etc.). */
class OrdermentumDismissTest extends TestCase
{
    use OrdermentumFixtures, RefreshDatabase, StockFixtures;

    private const V1 = '2026-12-08T04:47:23.585Z';

    private const V2 = '2026-12-09T01:00:00.000Z';

    private Product $mapped;

    private Product $unmapped;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedStockReferenceData();
        $this->configureOrdermentum(['push' => false]);
        $this->mapped = Product::factory()->create(['sku' => 'BOOCHA']);
        $this->unmapped = Product::factory()->create(['sku' => 'COCO']);
        $this->stockIn($this->mapped, 10);
        $this->stockIn($this->unmapped, 10);
        $this->listing($this->mapped, 'var-boocha');
    }

    private function omOrder(string $id, string $updatedAt = self::V1): array
    {
        return ['id' => $id, 'number' => 'OMO1', 'status' => 'Paid', 'retailerId' => 'ret-1', 'updatedAt' => $updatedAt,
            'deliveryDate' => '2026-12-15T14:00:00.000Z', 'lineItems' => [
                ['id' => 'l1', 'variantId' => 'var-boocha', 'quantity' => 1],
                ['id' => 'l2', 'variantId' => 'var-coco', 'sku' => 'coco', 'name' => 'OK COCO', 'quantity' => 3],
            ]];
    }

    /** Laravel uses the first stub registered for a URL, so each re-fake starts from a fresh factory. */
    private function fakeHttp(array $stubs): void
    {
        Http::swap(new Factory);
        Http::fake($stubs);
    }

    /** An order parked as needs_mapping by a webhook, as in production. */
    private function parked(string $id = 'o-1', string $updatedAt = self::V1, string $key = 'a'): IntegrationInbox
    {
        $this->fakeHttp(['api.om.test/v1/orders/'.$id.'*' => Http::response($this->omOrder($id, $updatedAt))]);
        $inbox = IntegrationInbox::create(['channel' => 'ordermentum', 'event' => 'order_created', 'external_id' => $id,
            'dedupe_key' => str_repeat($key, 64), 'payload' => json_encode(['event' => 'order_created', 'data' => ['id' => $id, 'updatedAt' => $updatedAt]])]);
        $this->assertSame('needs_mapping', app(OrderIngestor::class)->ingest($id, $inbox));

        return $inbox->fresh();
    }

    private function mapCoco(): void
    {
        $this->actingAs($this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER))->post(route('sync.unmapped.map', ChannelUnmappedVariant::sole()), [
            'product_id' => $this->unmapped->id, 'product_unit_id' => $this->unmapped->units()->value('id'),
        ])->assertSessionHasNoErrors();
    }

    private function assertNothingCreated(): void
    {
        $this->assertSame(0, Order::count(), 'no order');
        $this->assertSame(0, Reservation::count(), 'no reservation');
    }

    public function test_dismiss_marks_every_parked_event_of_the_order_with_reason_user_and_version_and_writes_nothing_else()
    {
        $first = $this->parked();
        $second = $this->parked(key: 'b'); // a second parked event for the same order
        $other = $this->parked('o-2', key: 'c');
        $movements = StockMovement::count();
        $manager = $this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER);

        $this->actingAs($manager)->post(route('sync.inbox.dismiss', $first), ['reason' => 'fulfilled outside WMS – products unmapped'])
            ->assertSessionHasNoErrors();

        foreach ([$first, $second] as $row) {
            $row->refresh();
            $this->assertSame('dismissed', $row->status);
            $this->assertSame($manager->id, $row->dismissed_by);
            $this->assertSame('fulfilled outside WMS – products unmapped', $row->dismiss_reason);
            $this->assertSame((int) Carbon::parse(self::V1)->getPreciseTimestamp(3), (int) $row->dismissed_version);
            $this->assertNotNull($row->dismissed_at);
        }
        $this->assertSame('needs_mapping', $other->fresh()->status, 'other orders untouched');
        $this->assertNothingCreated();
        $this->assertSame($movements, StockMovement::count(), 'no stock moved');
        $this->assertDatabaseHas('audit_logs', ['event' => 'sync_inbox_dismissed']);

        $this->actingAs($manager)->get(route('sync.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('inbox', fn ($rows) => collect($rows)->firstWhere('id', $first->id)['dismissed_by'] === $manager->name
                && collect($rows)->firstWhere('id', $first->id)['dismissable'] === false
                && collect($rows)->firstWhere('id', $other->id)['dismissable'] === true));
    }

    public function test_mapping_the_products_afterwards_replays_only_the_orders_not_dismissed()
    {
        Queue::fake();
        $dismissed = $this->parked('o-1', key: 'a');
        $wanted = $this->parked('o-2', key: 'b');
        $this->actingAs($this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER))
            ->post(route('sync.inbox.dismiss', $dismissed), ['reason' => 'filled by hand'])->assertSessionHasNoErrors();

        $this->mapCoco();

        Queue::assertPushed(ProcessOrdermentumOrder::class, fn ($j) => $j->orderId === 'o-2');
        Queue::assertNotPushed(ProcessOrdermentumOrder::class, fn ($j) => $j->orderId === 'o-1');
        $this->assertSame('dismissed', $dismissed->fresh()->status);

        $this->fakeHttp(['api.om.test/v1/orders/o-2*' => Http::response($this->omOrder('o-2'))]);
        (new ProcessOrdermentumOrder('o-2', $wanted->id))->handle(app(OrderIngestor::class));
        $this->assertSame(['o-2'], Order::pluck('external_ref')->all());
    }

    public function test_repolling_or_a_webhook_at_the_same_version_does_not_resurrect_it()
    {
        Queue::fake();
        $inbox = $this->parked();
        $this->actingAs($this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER))
            ->post(route('sync.inbox.dismiss', $inbox), ['reason' => 'filled by hand'])->assertSessionHasNoErrors();
        $this->mapCoco(); // even with everything mapped

        $this->fakeHttp([
            'api.om.test/v2/orders*' => Http::response(['data' => [['id' => 'o-1', 'updatedAt' => self::V1]], 'links' => ['next' => null]]),
            'api.om.test/v1/orders/o-1*' => Http::response($this->omOrder('o-1')),
        ]);
        $this->artisan('channels:poll-ordermentum')->assertSuccessful();
        $this->artisan('channels:poll-ordermentum')->assertSuccessful(); // the same version again is stored once

        $polled = IntegrationInbox::where('event', 'poll')->sole();
        (new ProcessOrdermentumOrder('o-1', $polled->id))->handle(app(OrderIngestor::class));
        $this->assertSame('dismissed', $polled->fresh()->status);
        $this->assertStringContainsString('filled by hand', $polled->fresh()->error);
        $this->assertNothingCreated();

        $this->actingAs($this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER))
            ->post(route('sync.inbox.replay', $polled))->assertSessionHasErrors('inbox');
    }

    public function test_a_newer_ordermentum_version_brings_it_back()
    {
        $inbox = $this->parked();
        $this->actingAs($this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER))
            ->post(route('sync.inbox.dismiss', $inbox), ['reason' => 'filled by hand'])->assertSessionHasNoErrors();
        $this->mapCoco();

        $this->fakeHttp(['api.om.test/v1/orders/o-1*' => Http::response($this->omOrder('o-1', self::V2))]);
        $this->assertSame('processed', app(OrderIngestor::class)->ingest('o-1'));
        $this->assertSame(['o-1'], Order::pluck('external_ref')->all());
    }

    public function test_dismiss_needs_sync_manage_a_reason_and_a_parked_order_not_already_in_bwms()
    {
        $inbox = $this->parked();
        $this->actingAs($this->userWithRole(Permissions::ROLE_READ_ONLY))
            ->post(route('sync.inbox.dismiss', $inbox), ['reason' => 'x'])->assertForbidden();

        $manager = $this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER);
        $this->actingAs($manager)->post(route('sync.inbox.dismiss', $inbox), ['reason' => '   '])->assertSessionHasErrors('reason');

        $received = IntegrationInbox::create(['channel' => 'ordermentum', 'event' => 'order_created', 'external_id' => 'o-9', 'dedupe_key' => str_repeat('r', 64), 'payload' => '{}']);
        $this->actingAs($manager)->post(route('sync.inbox.dismiss', $received), ['reason' => 'x'])->assertSessionHasErrors('inbox');

        // In BWMS already: a later event parked for it can't be dismissed (cancel the order instead).
        $this->mapCoco();
        $this->fakeHttp(['api.om.test/v1/orders/o-1*' => Http::response($this->omOrder('o-1'))]);
        app(OrderIngestor::class)->ingest('o-1');
        $late = IntegrationInbox::create(['channel' => 'ordermentum', 'event' => 'order_updated', 'external_id' => 'o-1', 'dedupe_key' => str_repeat('f', 64), 'payload' => '{}', 'status' => 'failed']);
        $this->actingAs($manager)->post(route('sync.inbox.dismiss', $late), ['reason' => 'x'])->assertSessionHasErrors('inbox');
        $this->assertSame('failed', $late->fresh()->status);
    }
}
