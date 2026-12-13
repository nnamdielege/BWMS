<?php

namespace Tests\Feature\Orders;

use App\Authorization\Permissions;
use App\Enums\OrderChannel;
use App\Integrations\Portal\PortalClient;
use App\Integrations\Portal\PortalSignature;
use App\Models\ChannelListing;
use App\Models\DeliveryArea;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\OrderFixtures;
use Tests\Support\StockFixtures;
use Tests\TestCase;

/**
 * Per-area next-day weekdays, matching the portal's next-day delivery:
 * Brisbane CBD Mon/Tue/Thu/Fri (never Wednesday), north Mon-Fri.
 * The week used: Mon 14 - Sun 20 Dec 2026.
 */
class NextDayWeekdaysTest extends TestCase
{
    use OrderFixtures, RefreshDatabase, StockFixtures;

    private const CBD = ['street' => '1 Queen St', 'suburb' => 'Brisbane City', 'postcode' => '4000'];

    private const NORTH = ['street' => '2 Anzac Ave', 'suburb' => 'Redcliffe', 'postcode' => '4020'];

    private const GOLD_COAST = ['street' => '3 Surf Pde', 'suburb' => 'Southport', 'postcode' => '4215'];

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-11 09:00', 'Australia/Brisbane')); // Friday before
        $this->seedStockReferenceData();
        $this->product = Product::factory()->create();
        $this->stockIn($this->product, 500);

        $this->area('CBDSOUTH', 'CBD, Valley, West End, south', [5], [1, 2, 4, 5], '4000');
        $this->area('ZONE1', 'Zone 1 · Peninsula', [1], [1, 2, 3, 4, 5], '4020');
        $this->area('GOLDCOAST', 'Gold Coast', [2], null, '4215');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function area(string $code, string $name, array $weekdays, ?array $nextDay, string $postcode): DeliveryArea
    {
        $area = DeliveryArea::create(['code' => $code, 'name' => $name, 'weekdays' => $weekdays, 'next_day_weekdays' => $nextDay, 'is_active' => true, 'sort_order' => 1]);
        $area->places()->create(['postcode' => $postcode, 'suburb' => '']);

        return $area;
    }

    private function areaCode(string $code): DeliveryArea
    {
        return DeliveryArea::where('code', $code)->firstOrFail();
    }

    private function order(?string $date, array $delivery, string $ref = 'o-1'): Order
    {
        return $this->channelOrder(OrderChannel::Ordermentum, $ref, 1, [[$this->product, 1]], delivery: $delivery, date: $date);
    }

    private function day(string $date): Carbon
    {
        return Carbon::parse($date, 'Australia/Brisbane');
    }

    // ── The rule: DeliveryArea::acceptsDeliveryOn() ──────────────────────────

    /** @return array<string, array{string, string, bool}> */
    public static function rule(): array
    {
        return [
            'CBD Monday' => ['CBDSOUTH', '2026-12-14', true],
            'CBD Tuesday' => ['CBDSOUTH', '2026-12-15', true],
            'CBD Wednesday rejected' => ['CBDSOUTH', '2026-12-16', false],
            'CBD Thursday' => ['CBDSOUTH', '2026-12-17', true],
            'CBD Friday (run day)' => ['CBDSOUTH', '2026-12-18', true],
            'North Monday (run day)' => ['ZONE1', '2026-12-14', true],
            'North Wednesday' => ['ZONE1', '2026-12-16', true],
            'North Friday' => ['ZONE1', '2026-12-18', true],
            'Gold Coast Tuesday (run day)' => ['GOLDCOAST', '2026-12-15', true],
            'Gold Coast Monday' => ['GOLDCOAST', '2026-12-14', false],
            'Gold Coast Wednesday' => ['GOLDCOAST', '2026-12-16', false],
            'Gold Coast Friday' => ['GOLDCOAST', '2026-12-18', false],
            'CBD Saturday' => ['CBDSOUTH', '2026-12-19', false],
            'CBD Sunday' => ['CBDSOUTH', '2026-12-20', false],
            'North Saturday' => ['ZONE1', '2026-12-19', false],
            'North Sunday' => ['ZONE1', '2026-12-20', false],
        ];
    }

    #[DataProvider('rule')]
    public function test_accepts_delivery_on(string $code, string $date, bool $accepted)
    {
        $this->assertSame($accepted, $this->areaCode($code)->acceptsDeliveryOn($this->day($date)));
    }

    public function test_a_weekend_is_rejected_even_if_listed_as_a_run_day()
    {
        $area = new DeliveryArea(['weekdays' => [6, 7], 'next_day_weekdays' => [1, 2, 3, 4, 5, 6, 7]]);

        $this->assertFalse($area->acceptsDeliveryOn($this->day('2026-12-19')));
        $this->assertFalse($area->acceptsDeliveryOn($this->day('2026-12-20')));
    }

    public function test_null_and_empty_next_day_weekdays_mean_no_next_day()
    {
        foreach ([null, []] as $none) {
            $area = new DeliveryArea(['weekdays' => [2], 'next_day_weekdays' => $none]);
            $this->assertFalse($area->hasNextDay());
            $this->assertFalse($area->acceptsDeliveryOn($this->day('2026-12-16')));
        }
    }

    // ── The flag, for every channel ──────────────────────────────────────────

    public function test_a_cbd_wednesday_order_is_flagged_and_kept()
    {
        $order = $this->order('2026-12-16', self::CBD);

        $this->assertSame('2026-12-16', $order->delivery_date->toDateString());
        $this->assertSame(['not_delivery_day' => 'Not a delivery day for CBD, Valley, West End, south'], $order->review_notes);
    }

    public function test_cbd_next_day_orders_on_monday_tuesday_and_thursday_are_not_flagged()
    {
        foreach (['2026-12-14', '2026-12-15', '2026-12-17'] as $i => $date) {
            $order = $this->order($date, self::CBD, "cbd-{$i}");
            $this->assertFalse($order->needs_review, $date);
            $this->assertSame($date, $order->deliveryRun->run_date->toDateString(), 'A run on that date, not the Friday run');
            $this->assertTrue($order->isNextDay(), $date);
        }

        $friday = $this->order('2026-12-18', self::CBD, 'cbd-fri');
        $this->assertFalse($friday->needs_review);
        $this->assertFalse($friday->isNextDay(), 'Friday is the CBD run day');
    }

    public function test_a_north_wednesday_order_is_not_flagged()
    {
        $order = $this->order('2026-12-16', self::NORTH);

        $this->assertFalse($order->needs_review);
        $this->assertTrue($order->isNextDay());
    }

    public function test_an_area_without_next_day_is_flagged_off_its_run_day()
    {
        $this->assertFalse($this->order('2026-12-15', self::GOLD_COAST, 'gc-1')->needs_review);
        $this->assertArrayHasKey('not_delivery_day', $this->order('2026-12-17', self::GOLD_COAST, 'gc-2')->review_notes);
    }

    public function test_a_weekend_order_is_flagged()
    {
        $this->assertArrayHasKey('not_delivery_day', $this->order('2026-12-19', self::NORTH)->review_notes);
    }

    public function test_an_order_with_no_date_falls_back_to_a_cbd_next_day_date_but_never_wednesday()
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00', 'Australia/Brisbane')); // Tuesday noon

        $order = $this->order(null, self::CBD);

        $this->assertSame('2026-12-17', $order->delivery_date->toDateString()); // Thursday: Wednesday's cut-off is open, but CBD has no Wednesday
        $this->assertArrayNotHasKey('not_delivery_day', $order->review_notes ?? []);
    }

    // ── Pick queue ───────────────────────────────────────────────────────────

    public function test_next_day_orders_surface_in_the_pick_queue_on_their_date_with_a_badge()
    {
        $this->order('2026-12-18', self::CBD, 'fri');
        $this->order('2026-12-15', self::CBD, 'tue');
        $this->order('2026-12-16', self::NORTH, 'wed');

        $this->actingAs($this->userWithRole(Permissions::ROLE_WAREHOUSE_STAFF))->get(route('pick.queue'))
            ->assertInertia(fn (AssertableInertia $p) => $p->component('warehouse/PickQueue')
                ->where('runs.0.date', '2026-12-15')->where('runs.0.orders.0.delivery.next_day', true)
                ->where('runs.1.date', '2026-12-16')->where('runs.1.area', 'Zone 1 · Peninsula')->where('runs.1.orders.0.delivery.next_day', true)
                ->where('runs.2.date', '2026-12-18')->where('runs.2.orders.0.delivery.next_day', false));
    }

    public function test_order_list_shows_the_badge()
    {
        $this->order('2026-12-17', self::CBD);

        $this->actingAs($this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER))->get(route('orders.index'))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('orders.data.0.delivery.next_day', true));
    }

    // ── Portal: delivery_type and delivery_cutoff_at ────────────────────────

    private function reservePortal(array $extra, string $ref = 'P-1'): \Illuminate\Testing\TestResponse
    {
        config(['bwms.portal' => array_merge(config('bwms.portal'), ['api_enabled' => true, 'inbound_keys' => ['k1' => 'secret-one'], 'push_enabled' => false, 'events_enabled' => false])]);
        $this->app->forgetInstance(PortalClient::class);
        if (! ChannelListing::where('channel', 'portal')->exists()) {
            ChannelListing::create(['channel' => 'portal', 'product_id' => $this->product->id, 'product_unit_id' => $this->product->units()->where('base_qty', 1)->value('id'),
                'external_product_id' => '501', 'external_variant_id' => '501']);
        }
        $raw = json_encode(array_merge([
            'order_ref' => $ref, 'customer' => ['portal_user_id' => 77, 'business_name' => 'Cafe Test'],
            'delivery' => ['street' => '1 Queen St', 'suburb' => 'Brisbane City', 'postcode' => '4000'],
            'lines' => [['line_ref' => 'L1', 'portal_product_id' => 501, 'qty' => 1]],
        ], $extra));
        $ts = (string) time();

        return $this->call('POST', '/api/portal/v1/reservations', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_BWMS_KEY_ID' => 'k1', 'HTTP_X_BWMS_TIMESTAMP' => $ts,
            'HTTP_X_BWMS_SIGNATURE' => PortalSignature::sign($ts, $raw, 'secret-one'), 'HTTP_IDEMPOTENCY_KEY' => "portal:order:{$ref}",
        ], $raw);
    }

    public function test_portal_delivery_type_and_cutoff_are_stored_and_shown()
    {
        $this->reservePortal([
            'requested_delivery_date' => '2026-12-17', 'delivery_type' => 'next_day_cbd', 'delivery_cutoff_at' => '2026-12-16T13:00:00+10:00',
        ])->assertCreated();

        $order = Order::where('external_ref', 'P-1')->firstOrFail();
        $this->assertSame('next_day_cbd', $order->delivery_type);
        $this->assertSame('2026-12-16 03:00:00', $order->getRawOriginal('delivery_cutoff_at'));
        $this->assertFalse($order->needs_review);
        $this->assertSame(['next_day' => true, 'type' => 'next_day_cbd', 'cutoff_at' => 'Wed 16 Dec, 1:00 pm'], $order->deliverySummary());

        $this->actingAs($this->userWithRole(Permissions::ROLE_WAREHOUSE_MANAGER))->get(route('orders.show', $order))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('order.delivery.next_day', true)->where('order.delivery.cutoff_at', 'Wed 16 Dec, 1:00 pm'));
    }

    public function test_portal_standard_type_means_no_badge_and_an_unknown_type_is_ignored_not_refused()
    {
        $this->reservePortal(['requested_delivery_date' => '2026-12-18', 'delivery_type' => 'standard'], 'P-1')->assertCreated();
        $this->assertFalse(Order::where('external_ref', 'P-1')->first()->isNextDay());

        $this->reservePortal(['requested_delivery_date' => '2026-12-18', 'delivery_type' => 'express', 'delivery_cutoff_at' => 'soon'], 'P-2')->assertCreated();
        $order = Order::where('external_ref', 'P-2')->first();
        $this->assertNull($order->delivery_type);
        $this->assertNull($order->delivery_cutoff_at);
    }

    // ── Area admin form ──────────────────────────────────────────────────────

    public function test_admin_sets_next_day_weekdays_with_toggles()
    {
        $admin = $this->userWithRole(Permissions::ROLE_ADMIN);
        $area = $this->areaCode('GOLDCOAST');

        $this->actingAs($admin)->put(route('admin.delivery-areas.update', $area), [
            'code' => 'GOLDCOAST', 'name' => 'Gold Coast', 'weekdays' => [2], 'next_day_weekdays' => [4, 1, 4], 'is_active' => true, 'places' => '4215',
        ])->assertSessionHasNoErrors();
        $this->assertSame([1, 4], $area->fresh()->next_day_weekdays);

        $this->actingAs($admin)->put(route('admin.delivery-areas.update', $area), [
            'code' => 'GOLDCOAST', 'name' => 'Gold Coast', 'weekdays' => [2], 'next_day_weekdays' => [], 'is_active' => true, 'places' => '4215',
        ])->assertSessionHasNoErrors();
        $this->assertNull($area->fresh()->next_day_weekdays);

        $this->actingAs($admin)->put(route('admin.delivery-areas.update', $area), [
            'code' => 'GOLDCOAST', 'name' => 'Gold Coast', 'weekdays' => [2], 'next_day_weekdays' => [6], 'is_active' => true, 'places' => '4215',
        ])->assertSessionHasErrors('next_day_weekdays.0');

        $this->actingAs($admin)->get(route('admin.delivery-areas.index'))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('areas', fn ($areas) => collect($areas)->firstWhere('code', 'CBDSOUTH')['next_day_weekdays'] === [1, 2, 4, 5]));
    }
}
