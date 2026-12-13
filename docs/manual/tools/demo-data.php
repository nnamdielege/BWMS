<?php

/**
 * Demo data for the user manual screenshots. FAKE data only: invented cafés,
 * suppliers, products and people; example.com emails.
 *
 *   APP_ENV=manual php artisan migrate:fresh --seed --force   (database must end in _test)
 *   APP_ENV=manual php docs/manual/tools/demo-data.php
 *
 * Everything goes through the real services (ledger, receiving, orders,
 * pick & pack), so the screens show states the app really produces.
 * Prints the admin TOTP secret used by capture.mjs.
 */

use App\Enums\MovementType;
use App\Enums\OrderChannel;
use App\Models\AllocationAccount;
use App\Models\AllocationReceipt;
use App\Models\AllocationStaff;
use App\Models\Batch;
use App\Models\Category;
use App\Models\ChannelListing;
use App\Models\ChannelUnmappedVariant;
use App\Models\Customer;
use App\Models\DeliveryRun;
use App\Models\IntegrationInbox;
use App\Models\Location;
use App\Models\Order;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchasingBudget;
use App\Models\Range;
use App\Models\ReasonCode;
use App\Models\SalesHistory;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\Supplier;
use App\Models\SyncAttempt;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\Finance\AllocationMath;
use App\Services\Finance\AllocationSettings;
use App\Services\Finance\IncomeAllocator;
use App\Services\Orders\ChannelOrderData;
use App\Services\Orders\OrderService;
use App\Services\Orders\PickListService;
use App\Services\Orders\PickPackService;
use App\Services\Purchasing\PurchaseOrderService;
use App\Services\Purchasing\ReceivingService;
use App\Services\Purchasing\ReorderService;
use App\Services\Stock\AdjustmentService;
use App\Services\Stock\CountTaskService;
use App\Services\Stock\GiveawayService;
use App\Services\Stock\QuarantineService;
use App\Services\Stock\MovementDraft;
use App\Services\Stock\StockLedger;
use App\Services\Stock\StocktakeService;
use App\Support\DatabaseSafety;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

DatabaseSafety::assertDestructiveAllowed('Seeding manual demo data');
if (Product::exists()) {
    fwrite(STDERR, "Products already exist. Run migrate:fresh --seed on the demo database first.\n");
    exit(1);
}

const TOTP_SECRET = 'JBSWY3DPEHPK3PXP';
$tz = config('bwms.business_timezone');
$today = Carbon::now($tz)->startOfDay();
$d = fn (int $days) => $today->copy()->addDays($days)->toDateString();

// --- People -----------------------------------------------------------------
$person = function (string $name, string $email, string $role, bool $twoFactor = false): User {
    $u = User::create(['name' => $name, 'email' => $email, 'password' => bcrypt('demo-password-1')]);
    $u->forceFill(['is_active' => true, 'email_verified_at' => now(), 'last_login_at' => now()->subHours(rand(1, 40))])->save();
    $u->assignRole($role);
    if ($twoFactor) {
        $u->forceFill([
            'two_factor_secret' => encrypt(TOTP_SECRET),
            'two_factor_recovery_codes' => encrypt(json_encode(collect(range(1, 8))->map(fn () => Str::random(10).'-'.Str::random(10))->all())),
            'two_factor_confirmed_at' => now(),
        ])->save();
    }

    return $u;
};
$admin = $person('Alex Admin', 'alex.admin@example.com', 'admin', true);
$manager = $person('Morgan Manager', 'morgan.manager@example.com', 'warehouse_manager');
$picker = $person('Sam Picker', 'sam.picker@example.com', 'warehouse_staff');
$person('Pat Purchasing', 'pat.purchasing@example.com', 'purchasing');
$person('Riley Viewer', 'riley.viewer@example.com', 'read_only');
$person('Casey Picker', 'casey.picker@example.com', 'warehouse_staff');
Auth::setUser($admin);
UserInvitation::issue('jordan.new@example.com', 'Jordan New', 'warehouse_staff', $admin);

Setting::put([
    'company.name' => 'Local Selection', 'company.abn' => '00 000 000 000 (demo)',
    'company.address' => "1 Example Street\nClontarf QLD 4019", 'company.phone' => '07 0000 0000',
    'company.email' => 'orders@example.com', 'company.delivery_address' => "Clontarf Warehouse\n1 Example Street, Clontarf QLD 4019",
    'po.terms' => 'Please quote the PO number on your delivery docket and invoice. Deliveries Mon–Fri 6 am – 2 pm.',
    // Never the real owner's address (the config default) in a screenshot.
    Setting::REORDER_EMAIL_TO => 'owner@example.com',
]);

// --- Locations ----------------------------------------------------------------
$site = Location::where('type', Location::TYPE_SITE)->firstOrFail();
$stockBin = Location::where('parent_id', $site->id)->where('code', 'STOCK')->firstOrFail();
$stockBin->update(['walk_seq' => 90, 'name' => 'General stock (overflow)']);
Location::where('parent_id', $site->id)->where('code', 'QUARANTINE')->update(['walk_seq' => 99]);
$zone = fn (string $code, string $name) => Location::create(['parent_id' => $site->id, 'type' => 'zone', 'code' => $code, 'name' => $name, 'is_sellable' => false]);
$amb = $zone('AMB', 'Ambient racking');
$cool = $zone('COOL', 'Cool room');
$bin = fn (Location $z, string $code, string $name, int $walk) => Location::create(['parent_id' => $z->id, 'type' => 'bin', 'code' => $code, 'name' => $name, 'walk_seq' => $walk]);
$b = [
    'A11' => $bin($amb, 'A-01-1', 'Aisle 1 bay 1 low', 10),
    'A12' => $bin($amb, 'A-01-2', 'Aisle 1 bay 1 high', 11),
    'A21' => $bin($amb, 'A-02-1', 'Aisle 2 bay 1 low', 20),
    'A22' => $bin($amb, 'A-02-2', 'Aisle 2 bay 1 high', 21),
    'C11' => $bin($cool, 'C-01-1', 'Cool room shelf 1', 50),
    'C12' => $bin($cool, 'C-01-2', 'Cool room shelf 2', 51),
];

// --- Catalogue -----------------------------------------------------------------
$cat = fn (string $n) => Category::create(['name' => $n]);
$cats = ['coffee' => $cat('Coffee'), 'milk' => $cat('Milk'), 'tea' => $cat('Tea'), 'kombucha' => $cat('Kombucha'), 'juice' => $cat('Juice'), 'packaging' => $cat('Packaging'), 'syrup' => $cat('Syrups')];
$coldBrew = Range::create(['name' => 'Harbour Cold Brew']);
$komb = Range::create(['name' => 'Bay Kombucha']);

$product = function (array $p, array $packs) {
    $prod = Product::create($p);
    foreach ($packs as $i => [$name, $qty, $barcodes, $purchase, $sale]) {
        $u = $prod->units()->create(['name' => $name, 'base_qty' => $qty, 'is_base' => $qty === 1, 'purchasable' => true, 'sellable' => true,
            'default_purchase' => $purchase, 'default_sale' => $sale]);
        foreach ($barcodes as $code) {
            // Real barcodes carry a GS1 check digit (Capture barcodes refuses a wrong one): give the demo ones a right one.
            $body = substr($code, 0, -1);
            $sum = 0;
            for ($i = strlen($body) - 1, $w = 3; $i >= 0; $i--, $w = $w === 3 ? 1 : 3) {
                $sum += (int) $body[$i] * $w;
            }
            $code = $body.((10 - $sum % 10) % 10);
            $u->barcodes()->create(['barcode' => $code, 'type' => strlen($code) === 13 ? 'ean13' : 'other']);
        }
    }

    return $prod->load('units');
};
$P = [];
$P['cbo'] = $product(['sku' => 'HCB-ORIG-250', 'name' => 'Harbour Cold Brew Original 250 ml', 'category_id' => $cats['coffee']->id, 'range_id' => $coldBrew->id, 'base_unit' => 'can',
    'is_batch_tracked' => true, 'shelf_life_days' => 180, 'reorder_point' => 96, 'reorder_qty' => 240, 'sell_price' => '3.20', 'sell_channels' => 'both'],
    [['Can', 1, ['9300000000017'], false, false], ['Carton', 24, ['19300000000014'], true, true]]);
$P['cbv'] = $product(['sku' => 'HCB-VAN-250', 'name' => 'Harbour Cold Brew Vanilla 250 ml', 'category_id' => $cats['coffee']->id, 'range_id' => $coldBrew->id, 'base_unit' => 'can',
    'is_batch_tracked' => true, 'shelf_life_days' => 180, 'reorder_point' => 48, 'reorder_qty' => 120, 'sell_price' => '3.40', 'sell_channels' => 'ordermentum'],
    [['Can', 1, ['9300000000024'], false, false], ['Carton', 24, ['19300000000021'], true, true]]);
$P['oat'] = $product(['sku' => 'NOM-OAT-1L', 'name' => 'Northside Oat Milk 1 L', 'category_id' => $cats['milk']->id, 'base_unit' => 'bottle', 'is_chilled' => true,
    'is_batch_tracked' => true, 'shelf_life_days' => 21, 'short_dated_days' => 5, 'reorder_point' => 36, 'reorder_qty' => 72, 'sell_price' => '3.90', 'sell_channels' => 'both'],
    [['Bottle', 1, ['9300000000031'], false, false], ['Crate', 6, ['19300000000038'], true, true]]);
$P['full'] = $product(['sku' => 'BFC-FULL-2L', 'name' => 'Bayside Full Cream Milk 2 L', 'category_id' => $cats['milk']->id, 'base_unit' => 'bottle', 'is_chilled' => true,
    'is_batch_tracked' => true, 'shelf_life_days' => 12, 'reorder_point' => 24, 'reorder_qty' => 48, 'sell_price' => '4.10', 'sell_channels' => 'ordermentum'],
    [['Bottle', 1, ['9300000000048'], false, false], ['Crate', 9, ['19300000000045'], true, true]]);
$P['kgin'] = $product(['sku' => 'BAYK-GIN-330', 'name' => 'Bay Kombucha Ginger 330 ml', 'category_id' => $cats['kombucha']->id, 'range_id' => $komb->id, 'base_unit' => 'bottle', 'is_chilled' => true,
    'is_batch_tracked' => true, 'shelf_life_days' => 90, 'reorder_point' => 24, 'reorder_qty' => 48, 'sell_price' => '3.60', 'sell_channels' => 'both'],
    [['Bottle', 1, ['9300000000055'], false, false], ['Case', 12, ['19300000000052'], true, true]]);
$P['tea'] = $product(['sku' => 'LST-EB-100', 'name' => 'English Breakfast Tea 100 bags', 'category_id' => $cats['tea']->id, 'base_unit' => 'box',
    'reorder_point' => 10, 'reorder_qty' => 20, 'sell_price' => '9.50', 'sell_channels' => 'portal'],
    [['Box', 1, ['9300000000062'], false, true], ['Carton', 10, [], true, false]]);
$P['cup'] = $product(['sku' => 'CUP-8OZ-50', 'name' => 'Compostable Cup 8 oz (sleeve of 50)', 'category_id' => $cats['packaging']->id, 'base_unit' => 'sleeve',
    'reorder_point' => 40, 'reorder_qty' => 100, 'sell_price' => '6.80', 'sell_channels' => 'both'],
    [['Sleeve', 1, ['9300000000079'], false, true], ['Carton', 20, ['19300000000076'], true, false]]);
$P['syr'] = $product(['sku' => 'SYR-CAR-750', 'name' => 'Caramel Syrup 750 ml', 'category_id' => $cats['syrup']->id, 'base_unit' => 'bottle',
    'reorder_point' => 6, 'reorder_qty' => 12, 'sell_price' => '11.00', 'sell_channels' => 'ordermentum'],
    [['Bottle', 1, ['9300000000086'], true, true]]);
$P['oj'] = $product(['sku' => 'CPJ-OJ-1L', 'name' => 'Cold-pressed Orange Juice 1 L', 'category_id' => $cats['juice']->id, 'base_unit' => 'bottle', 'is_chilled' => true,
    'is_batch_tracked' => true, 'shelf_life_days' => 14, 'sell_price' => '6.50', 'sell_channels' => 'ordermentum'],
    [['Bottle', 1, ['9300000000093'], true, true]]);
$P['del'] = $product(['sku' => 'SVC-DELIVERY', 'name' => 'Delivery fee', 'base_unit' => 'each', 'is_stock_tracked' => false, 'sell_channels' => 'ordermentum', 'sell_price' => '15.00'],
    [['Each', 1, [], false, true]]);
$unit = fn (string $k, int $qty) => $P[$k]->units->firstWhere('base_qty', $qty);
// The default sell price is for the default sale pack (as the margin reports and PO GM % read it):
// the prices above are per base unit, so restate them for a Carton, Crate and so on.
foreach ($P as $prod) {
    $sale = $prod->units->firstWhere('default_sale', true);
    if ($sale && $sale->base_qty > 1 && (float) $prod->sell_price > 0) {
        $prod->update(['sell_price' => round((float) $prod->sell_price * $sale->base_qty, 2)]);
    }
}
// One price typed per bottle by mistake ($7.90 for a Case of 6 that costs $24.60), so the sell price
// check on Products has something to show. Not on any PO, so it doesn't skew other screens.
$vanilla = $product(['sku' => 'SYR-VAN-750', 'name' => 'Vanilla Syrup 750 ml', 'category_id' => $cats['syrup']->id, 'base_unit' => 'bottle',
    'sell_price' => '7.90', 'sell_channels' => 'ordermentum'], [['Bottle', 1, [], false, false], ['Case', 6, [], true, true]]);
$vanilla->forceFill(['avg_cost' => '4.1000'])->save();

// --- Suppliers and purchase orders ------------------------------------------------
// Fresh milk and juice are GST-free: their PO lines start at 0% GST.
Product::whereIn('sku', ['BFC-FULL-2L', 'CPJ-OJ-1L'])->update(['gst_free' => true]);

$sup = fn (string $code, string $name, string $contact, int $lead, string $terms, int $termsDays) => Supplier::create(['code' => $code, 'name' => $name, 'contact_name' => $contact,
    'email' => strtolower($code).'@example.com', 'phone' => '07 0000 00'.rand(10, 99), 'payment_terms' => $terms, 'payment_terms_days' => $termsDays, 'lead_time_days' => $lead,
    'review_period_days' => 7, 'address' => "Unit 2, 10 Sample Road\nBrisbane QLD 4000", 'is_active' => true]);
$roaster = $sup('HARBOUR', 'Harbour Roasters (demo)', 'Jamie Roaster', 3, '30 days', 30);
$dairy = $sup('NORTHDAIRY', 'Northside Dairy Co (demo)', 'Taylor Dairy', 1, '7 days', 7);
$pack = $sup('BAYPACK', 'Bayside Packaging (demo)', 'Robin Packer', 5, 'COD', 0);

$pos = app(PurchaseOrderService::class);
$recv = app(ReceivingService::class);
// GST per line comes from the product (0% GST-free, else 10%).
$po = function (Supplier $s, array $lines, int $orderedDaysAgo, ?int $expectedIn, User $by) use ($pos, $site, $d) {
    return $pos->saveDraft(null, ['supplier_id' => $s->id, 'site_id' => $site->id, 'order_date' => $d(-$orderedDaysAgo),
        'expected_date' => $expectedIn === null ? null : $d($expectedIn), 'notes' => null,
        'lines' => array_map(fn ($l) => ['product_id' => $l[0]->id, 'product_unit_id' => $l[1]->id, 'qty_ordered' => $l[2], 'unit_cost' => $l[3]], $lines)], $by);
};

// This week's purchasing budget, ex GST: generous while the older POs are approved, then set to $800 (below).
$weekStart = $today->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
$budget = PurchasingBudget::create(['week_start' => $weekStart, 'budget' => 100000, 'notes' => 'Checked against Xero receipts']);
// Older POs: approved and back-dated to their order date, so they count in their own week.
$approveAndSend = function (PurchaseOrder $o, User $by) use ($pos): PurchaseOrder {
    $o = $pos->approve($o, $by);
    $o->forceFill(['approved_at' => Carbon::parse($o->order_date->toDateString().' 09:00', config('bwms.business_timezone'))->utc()])->save();

    return $pos->markSent($o, $by);
};
$line = fn (PurchaseOrder $o, Product $p) => $o->lines()->where('product_id', $p->id)->firstOrFail();
$rl = fn (PurchaseOrder $o, Product $p, int $acc, Location $to, ?string $lot = null, ?string $bb = null, int $dmg = 0, int $rej = 0, ?string $reason = null, ?string $note = null) => [
    'purchase_order_line_id' => $line($o, $p)->id, 'qty_accepted_base' => $acc, 'qty_damaged_base' => $dmg, 'qty_rejected_base' => $rej,
    'location_id' => $to->id, 'lot_code' => $lot, 'best_before' => $bb, 'discrepancy_reason' => $reason, 'note' => $note];

// PO 1: received in full (cold brew, tea, cups, syrup)
$po1 = $po($roaster, [[$P['cbo'], $unit('cbo', 24), 10, '52.80'], [$P['cbv'], $unit('cbv', 24), 6, '55.20'], [$P['tea'], $unit('tea', 10), 3, '61.00'], [$P['syr'], $unit('syr', 1), 12, '7.20']], 12, -8, $manager);
$approveAndSend($po1, $manager);
Auth::setUser($picker);
$recv->receive($po1, $picker, [
    $rl($po1, $P['cbo'], 144, $b['A11'], 'HCB2610A', $d(160)), $rl($po1, $P['cbo'], 96, $b['A12'], 'HCB2611B', $d(175)),
    $rl($po1, $P['cbv'], 144, $b['A12'], 'HCV2610A', $d(150)),
    $rl($po1, $P['tea'], 30, $b['A21']), $rl($po1, $P['syr'], 12, $b['A22']),
], (string) Str::uuid(), 'DKT-10442');

// PO 2: chilled, received with a damaged crate and a rejected case -> partially received
$po2 = $po($dairy, [[$P['oat'], $unit('oat', 6), 12, '15.60'], [$P['full'], $unit('full', 9), 6, '27.00'], [$P['kgin'], $unit('kgin', 12), 4, '30.00'], [$P['oj'], $unit('oj', 1), 24, '0']], 4, -1, $manager);
$approveAndSend($po2, $manager);
$recv->receive($po2, $picker, [
    $rl($po2, $P['oat'], 60, $b['C11'], 'NOM-1027', $d(18), dmg: 6, note: 'Crate crushed in transit'),
    $rl($po2, $P['full'], 54, $b['C11'], 'BFC-1026', $d(9)),
    $rl($po2, $P['kgin'], 36, $b['C12'], 'BK-0915', $d(80), rej: 12, reason: 'wrong_item', note: 'Lemon sent instead of ginger'),
], (string) Str::uuid(), 'ND-55120');
// OJ came on a separate docket, already short-dated
$recv->receive($po2, $picker, [$rl($po2, $P['oj'], 12, $b['C12'], 'CPJ-1020', $d(-1))], (string) Str::uuid(), 'ND-55131');

// PO 3: sent and overdue (dashboard tile); PO 4: draft
Auth::setUser($manager);
$po3 = $po($pack, [[$P['cup'], $unit('cup', 20), 5, '96.00']], 9, -2, $manager);
$approveAndSend($po3, $manager);
$po($roaster, [[$P['cbo'], $unit('cbo', 24), 8, '52.80'], [$P['cbv'], $unit('cbv', 24), 4, '55.20']], 0, 4, $manager);

// Cups arrived on an earlier PO that was closed short
$po5 = $po($pack, [[$P['cup'], $unit('cup', 20), 6, '96.00']], 30, -22, $manager);
$approveAndSend($po5, $manager);
Auth::setUser($picker);
$recv->receive($po5, $picker, [$rl($po5, $P['cup'], 80, $b['A22'])], (string) Str::uuid(), 'BP-7781');
$pos->closeShort($po5->refresh(), $manager, 'Supplier out of stock; remaining 2 cartons cancelled');

// Cash-aware purchasing. PO 1 has been paid in Xero; PO 6 was approved this week and sent.
Auth::setUser($manager);
$pos->markPaid($po1->refresh(), $manager);
$budget->update(['budget' => 800]);
$po6 = $po($pack, [[$P['cup'], $unit('cup', 20), 3, '96.00']], 0, 5, $manager); // $288 ex GST
$pos->markSent($pos->approve($po6, $manager), $manager);
// PO 4 (the draft, $643.20) is now more than the $512 left: approving it asks for an override.

// --- Customers ----------------------------------------------------------------------
$cust = fn (string $code, string $name, string $street, string $suburb, string $pc, array $extra = []) => Customer::create($extra + [
    'code' => $code, 'name' => $name, 'contact_name' => 'Owner', 'email' => strtolower($code).'@example.com', 'phone' => '0400 000 000',
    'delivery_street' => $street, 'delivery_suburb' => $suburb, 'delivery_postcode' => $pc, 'is_active' => true]);
$C = [
    'beach' => $cust('C-BEACH', 'Pelican Beach Café (demo)', '5 Example Esplanade', 'Clontarf', '4019', ['ordermentum_retailer_id' => '00000000-0000-4000-8000-000000000001']),
    'redcl' => $cust('C-REDCL', 'Jetty Espresso Bar (demo)', '12 Sample Parade', 'Redcliffe', '4020', ['portal_user_id' => 9001]),
    'gold' => $cust('C-GOLD', 'Surfside Coffee Co (demo)', '3 Demo Highway', 'Surfers Paradise', '4217'),
    'west' => $cust('C-WEST', 'Riverbend Brew House (demo)', '40 Test Street', 'West End', '4101', ['ordermentum_retailer_id' => '00000000-0000-4000-8000-000000000002']),
    'sunny' => $cust('C-SUNNY', 'Hinterland Roasters (demo)', '8 Placeholder Lane', 'Nambour', '4560'),
    'far' => $cust('C-FAR', 'Far North Kiosk (demo)', '1 Nowhere Road', 'Cairns', '4870'),
];

// --- Orders -------------------------------------------------------------------------
$orders = app(OrderService::class);
$manual = function (Customer $c, array $lines, array $extra = [], bool $allowShort = false) use ($orders, $manager, $site) {
    return $orders->createManual($manager, $extra + ['customer_id' => $c->id, 'site_id' => $site->id, 'short_ship_policy' => 'backorder',
        'lines' => array_map(fn ($l) => ['product_id' => $l[0]->id, 'product_unit_id' => $l[1]->id, 'qty' => $l[2], 'unit_price' => $l[3] ?? null], $lines)], $allowShort);
};
$channel = function (OrderChannel $ch, string $ref, Customer $c, array $lines) use ($orders, $site) {
    return $orders->upsertFromChannel(new ChannelOrderData($ch, $ref, 1, 'confirmed', $site->id,
        array_map(fn ($l, $i) => ['line_ref' => (string) ($i + 1), 'product_id' => $l[0]->id, 'product_unit_id' => $l[1]->id, 'qty' => $l[2], 'unit_price' => $l[3] ?? null], $lines, array_keys($lines)),
        $c->id, null, null, ['street' => $c->delivery_street, 'suburb' => $c->delivery_suburb, 'postcode' => $c->delivery_postcode]));
};
Auth::setUser($manager);
// Zone 1 (Clontarf / Redcliffe) next run: three orders for the pick & pack walkthrough
$o1 = $channel(OrderChannel::Ordermentum, 'OM-10023', $C['beach'], [[$P['cbo'], $unit('cbo', 24), 2, '76.80'], [$P['oat'], $unit('oat', 6), 3, '23.40'], [$P['tea'], $unit('tea', 1), 4, '9.50'], [$P['del'], $unit('del', 1), 1, '15.00']]);
$o2 = $channel(OrderChannel::Portal, 'P-55012', $C['redcl'], [[$P['kgin'], $unit('kgin', 12), 1, '43.20'], [$P['cup'], $unit('cup', 1), 6, '6.80'], [$P['full'], $unit('full', 9), 1, '36.90']]);
$o3 = $manual($C['beach'], [[$P['syr'], $unit('syr', 1), 2, '11.00'], [$P['cbv'], $unit('cbv', 24), 1, '81.60']]);
// Other runs waiting to pick
$manual($C['gold'], [[$P['cbo'], $unit('cbo', 24), 1, '76.80'], [$P['cup'], $unit('cup', 1), 10, '6.80']]);
$channel(OrderChannel::Ordermentum, 'OM-10031', $C['west'], [[$P['oat'], $unit('oat', 6), 2, '23.40'], [$P['tea'], $unit('tea', 1), 2, '9.50']]);
$manual($C['sunny'], [[$P['kgin'], $unit('kgin', 12), 1, '43.20']], ['requested_delivery_date' => null]);
// No delivery area -> "Orders without a run"
$manual($C['far'], [[$P['syr'], $unit('syr', 1), 1, '11.00']]);
// Oversold: accepted beyond available stock
$manual($C['west'], [[$P['full'], $unit('full', 9), 8, '36.90']], ['notes' => 'Weekly standing order'], true);

// --- Pick & pack in progress on the Zone 1 run ----------------------------------------
$pp = app(PickPackService::class);
$run = DeliveryRun::findOrFail($o1->refresh()->delivery_run_id);
Auth::setUser($picker);
$list = $pp->startNew($run, $picker);
$lines = $pp->walkOrder($list);
foreach ($lines as $i => $pl) {
    $pl->loadMissing(['location', 'product.units.barcodes']);
    if ($pl->product->sku === 'BFC-FULL-2L') {
        // Short pick: only 6 of 9 found -> count task on the bin
        $pp->recordLine($pl, $picker, 6, $pl->location->barcode, [], 'label_damaged');

        continue;
    }
    if ($i >= 3) {
        continue; // leave the rest for the "picking" screenshot
    }
    $pp->recordLine($pl, $picker, $pl->qty_to_pick_base, $pl->location->barcode, [], 'scanner_fault');
}

// A second list on another run, fully picked and one order packed
$gold = Order::where('customer_id', $C['gold']->id)->firstOrFail();
$goldRun = DeliveryRun::findOrFail($gold->delivery_run_id);
Auth::setUser(User::where('email', 'casey.picker@example.com')->first());
$list2 = $pp->startNew($goldRun, Auth::user());
foreach ($pp->walkOrder($list2) as $pl) {
    $pl->loadMissing('location');
    $pp->recordLine($pl, Auth::user(), $pl->qty_to_pick_base, $pl->location->barcode, [], 'scanner_fault');
}
$pp->saveProgress($list2->refresh(), Auth::user(), $list2->lines()->whereIn('order_line_id', $gold->lines()->pluck('id'))->pluck('id')->all(), []);
$pp->pack($list2, $gold, Auth::user(), 2);

// --- Stock oddities: a negative bin and an expired batch already in stock ---------------
Auth::setUser($manager);
$ledger = app(StockLedger::class);
$ledger->post([new MovementDraft($P['syr'], $b['A21'], -2, MovementType::Sale, 'demo:neg:1', note: 'Picked from the wrong bin (demo)', allowNegative: true)], $manager);
app(CountTaskService::class)->raise($b['A21'], $P['syr'], 'negative_after_dispatch', null, null, -2);
$found = ReasonCode::where('code', 'FOUND')->first();
$ledger->post([new MovementDraft($P['cbo'], $stockBin, 12, MovementType::Adjustment, 'demo:found:1', Batch::findOrCreateFor($P['cbo'], 'HCB2608Z', $d(-3)), $found, note: 'Half carton found behind the racking')], $manager);

// --- Stocktakes: one posted, one counting -----------------------------------------------
$st = app(StocktakeService::class);
$posted = $st->create($manager, $b['A22'], 'Monthly cycle count: aisle 2 high');
foreach ($posted->lines()->get() as $sl) {
    $st->recordCount($sl, max(0, $sl->snapshot_qty - ($sl->snapshot_qty > 50 ? 1 : 0)), $manager);
}
$st->post($posted->refresh(), $manager);
$counting = $st->create($manager, $cool, 'Cool room weekly count');
foreach ($counting->lines()->get()->take(2) as $sl) {
    $st->recordCount($sl, $sl->snapshot_qty, $picker);
}

// --- Channel sync (switches stay off; these rows show what the screen looks like) --------
$listing = function (string $channel, Product $p, int $qty, array $state = []) {
    $packQty = $p->units->firstWhere('default_sale', true)?->base_qty ?? 1;
    $l = ChannelListing::create(['channel' => $channel, 'product_id' => $p->id, 'product_unit_id' => $p->units->firstWhere('base_qty', $packQty)->id,
        'external_product_id' => $channel === 'ordermentum' ? (string) Str::uuid() : null,
        'external_variant_id' => $channel === 'ordermentum' ? (string) Str::uuid() : (string) rand(1000, 9999), 'external_sku' => $p->sku, 'sync_enabled' => $state['enabled'] ?? true]);
    $l->forceFill(array_diff_key($state, ['enabled' => 1]) + ['last_pushed_qty' => $qty, 'last_pushed_at' => now()->subMinutes(rand(5, 300)), 'last_response_code' => 200])->save();

    return $l;
};
$listing('ordermentum', $P['cbo'], 13);
$listing('ordermentum', $P['cbv'], 5);
$listing('ordermentum', $P['oat'], 8);
$listing('ordermentum', $P['full'], 0, ['last_error' => '422 Unprocessable Entity: quantity must be an integer (demo)', 'last_response_code' => 422]);
$listing('ordermentum', $P['kgin'], 2, ['last_remote_qty' => 4, 'last_checked_at' => now()->subHours(9)]);
$listing('ordermentum', $P['syr'], 9, ['remote_status' => 'untracked']);
$listing('ordermentum', $P['oj'], 0, ['enabled' => false, 'last_pushed_at' => null, 'last_pushed_qty' => null, 'last_response_code' => null]);
$listing('portal', $P['tea'], 22);
$listing('portal', $P['cup'], 74);
$listing('portal', $P['kgin'], 2, ['enabled' => false]);
// The two failed pushes behind the BFC-FULL-2L push failure (dashboard "Sync failures" tile)
foreach ([2, 1] as $retry) {
    SyncAttempt::create(['channel' => 'ordermentum', 'operation' => 'push', 'product_id' => $P['full']->id, 'response_code' => 422,
        'success' => false, 'error' => 'quantity must be an integer (demo)', 'created_at' => now()->subHours($retry)]);
}
ChannelUnmappedVariant::create(['channel' => 'ordermentum', 'external_variant_id' => (string) Str::uuid(), 'external_sku' => 'HCB-MOCHA-250',
    'name' => 'Harbour Cold Brew Mocha 250 ml', 'occurrences' => 2]);
$inbox = function (string $event, string $ext, string $status, ?string $error = null, ?string $sig = 'valid_hex', int $attempts = 1) {
    IntegrationInbox::create(['channel' => 'ordermentum', 'event' => $event, 'external_id' => $ext, 'dedupe_key' => hash('sha256', $event.$ext.$status.microtime()),
        'status' => $status, 'payload' => '{"demo":true}', 'attempts' => $attempts, 'error' => $error, 'signature_status' => $sig,
        'processed_at' => $status === 'processed' ? now() : null]);
};
$inbox('order_created', 'OM-10023', 'processed');
$inbox('order_created', 'OM-10031', 'processed');
$inbox('order_updated', 'OM-10040', 'held', 'Ingestion is switched off (ORDERMENTUM_INGEST_ENABLED).');
$inbox('order_created', 'OM-10044', 'needs_mapping', 'Unmapped variant HCB-MOCHA-250', attempts: 2);
$inbox('order_created', 'OM-10045', 'failed', 'Order fetch timed out after 15s (demo)', attempts: 3);

// --- Sales history and suggested POs (Reorder, Cash out, Slow movers) ------------------------
// 8 weeks of imported Ordermentum sales a day per product; syrup has barely sold, so it's a slow mover.
$perDay = ['cbo' => 10, 'cbv' => 4, 'oat' => 6, 'full' => 5, 'kgin' => 2, 'tea' => 1, 'cup' => 3, 'oj' => 3];
foreach ($perDay as $k => $qty) {
    for ($i = 1; $i <= 56; $i++) {
        SalesHistory::create(['source' => SalesHistory::SOURCE_ORDERMENTUM, 'product_id' => $P[$k]->id, 'sale_date' => $d(-$i),
            'qty_base' => $qty, 'external_ref' => "DEMO-{$k}-{$i}", 'line_ref' => '1']);
    }
}
Product::whereIn('sku', ['HCB-ORIG-250', 'HCB-VAN-250', 'LST-EB-100', 'SYR-CAR-750'])->update(['supplier_id' => $roaster->id]);
Product::whereIn('sku', ['NOM-OAT-1L', 'BFC-FULL-2L', 'BAYK-GIN-330', 'CPJ-OJ-1L'])->update(['supplier_id' => $dairy->id]);
Product::where('sku', 'CUP-8OZ-50')->update(['supplier_id' => $pack->id]);
Product::where('sku', 'HCB-ORIG-250')->update(['safety_stock_days' => 5]);
Product::where('sku', 'BAYK-GIN-330')->update(['auto_reorder' => false]); // ordered by hand
$suggested = app(ReorderService::class)->draftPurchaseOrders();

// --- Four weeks of dispatched sales (Stock sold, reconciliation, GST in Income allocation) ------------
// Back-dated with Carbon::setTestNow, to customers outside every delivery area so they stay off the runs.
// Eggs are GST-free, so the GST figures show both kinds of sale.
$eggs = $product(['sku' => 'EGG-FR-15', 'name' => 'Free-range Eggs (tray of 15)', 'category_id' => $cats['milk']->id, 'base_unit' => 'tray', 'is_chilled' => true,
    'sell_price' => '7.50', 'sell_channels' => 'both', 'gst_free' => true], [['Tray', 1, ['9300000000109'], true, true]]);
$eggs->forceFill(['avg_cost' => '4.6000'])->save();
$ledger->post([new MovementDraft($eggs, $b['C12'], 120, MovementType::OpeningBalance, 'demo:eggs:opening')], $manager);
$P['cbo']->forceFill(['avg_cost' => '2.2000'])->save();
$far = [
    $cust('C-COAST', 'Coastline Deli (demo)', '9 Sample Street', 'Bundaberg', '4670'),
    $cust('C-RIDGE', 'Ridgeline Bakery (demo)', '22 Example Road', 'Toowoomba', '4350'),
    $cust('C-PORT', 'Harbourside Kiosk (demo)', '5 Test Wharf', 'Townsville', '4810'),
];
$pickLists = app(PickListService::class);
$history = [];
foreach ([[25, 0, OrderChannel::Ordermentum], [21, 1, OrderChannel::Portal], [18, 2, OrderChannel::Manual], [14, 0, OrderChannel::Ordermentum],
    [10, 1, OrderChannel::Portal], [7, 2, OrderChannel::Ordermentum], [4, 0, OrderChannel::Manual], [2, 1, OrderChannel::Portal]] as $i => [$ago, $who, $ch]) {
    Carbon::setTestNow($today->copy()->subDays($ago)->setTime(10, 30));
    $extra = $i % 2 === 0 ? [$P['tea'], $unit('tea', 1), 1, '9.50'] : [$P['cup'], $unit('cup', 1), 2, '6.80'];
    $order = $manual($far[$who], [[$P['cbo'], $unit('cbo', 1), 12, '3.20'], [$eggs, $eggs->units->first(), 6, '7.50'], $extra], ['short_ship_policy' => 'cancel']);
    $order->forceFill(['channel' => $ch] + match ($ch) {
        OrderChannel::Portal => ['external_ref' => 'ORD-'.(77800 + $i)],
        OrderChannel::Ordermentum => ['external_ref' => (string) Str::uuid(), 'channel_invoice_number' => 'INV-'.str_pad((string) (4500 + $i), 6, '0', STR_PAD_LEFT)],
        default => [],
    })->save();
    $pl = $pickLists->create($manager, $site, [$order->id])['pickList'];
    $pickLists->recordPicked($pl, $pl->lines()->pluck('qty_to_pick_base', 'id')->all());
    $pickLists->dispatch($pl->fresh(), $manager);
    $history[] = $order->fresh();
}

// --- Spoilage, unexplained loss, quarantine and a return to supplier ------------------------------
$reason = fn (string $code) => ReasonCode::where('code', $code)->firstOrFail();
$batchOf = fn (Product $p, string $lot) => Batch::where('product_id', $p->id)->where('lot_code', $lot)->firstOrFail();
$adjust = app(AdjustmentService::class);
Carbon::setTestNow($today->copy()->subDays(16)->setTime(8, 15));
$adjust->adjust($manager, $P['oat'], $b['C11'], -6, $reason('SPOILED'), 'Cool room door left open overnight', (string) Str::uuid(), $batchOf($P['oat'], 'NOM-1027'));
Carbon::setTestNow($today->copy()->subDays(9)->setTime(13, 5));
$adjust->adjust($manager, $P['cbv'], $b['A12'], -4, $reason('DAMAGED'), 'Carton dropped from the top shelf', (string) Str::uuid(), $batchOf($P['cbv'], 'HCV2610A'));
Carbon::setTestNow($today->copy()->subDays(6)->setTime(21, 40)); // after hours: shows on Exceptions & audit
$adjust->adjust($manager, $P['syr'], $b['A22'], -1, $reason('LOST'), 'Missing from the shelf', (string) Str::uuid());
Carbon::setTestNow($today->copy()->subDays(3)->setTime(11, 20));
$adjust->adjust($manager, $P['tea'], $b['A21'], -1, $reason('LOST'), 'Not found at the shelf check', (string) Str::uuid());
Carbon::setTestNow($today->copy()->subDays(2)->setTime(9, 0));
$quarantine = app(QuarantineService::class);
$qBin = Location::where('parent_id', $site->id)->where('code', 'QUARANTINE')->firstOrFail();
$quarantine->moveIn($manager, $P['oj'], $b['C12'], $qBin, 12, 'expired', (string) Str::uuid(), $batchOf($P['oj'], 'CPJ-1020'), 'Past best-before on arrival');
$quarantine->writeOff($manager, $P['oat'], $qBin, 3, $reason('DAMAGED'), (string) Str::uuid(), $batchOf($P['oat'], 'NOM-1027'), 'Crushed crate from the delivery');
$quarantine->returnToSupplier($manager, $P['oat'], $qBin, 3, $dairy, (string) Str::uuid(), $batchOf($P['oat'], 'NOM-1027'), 'Picked up by the driver, credit promised');
Carbon::setTestNow();

// --- Give-aways (Stock → Give away, its report and the dashboard tile) -----------------------------
Setting::put([Setting::GIVEAWAY_BUDGET => '150']);
$give = app(GiveawayService::class);
foreach ([[12, $P['cbo'], $unit('cbo', 1), 6, $reason('SAMPLE'), $C['redcl'], null, 'Tasting for the new cold brew menu'],
    [8, $P['cup'], $unit('cup', 1), 2, $reason('GIFT'), null, 'Clontarf school P&C (demo)', 'Cups for the school fete'],
    [5, $P['kgin'], $unit('kgin', 1), 4, $reason('SAMPLE'), $C['gold'], null, 'New café: trying kombucha'],
    [1, $P['tea'], $unit('tea', 1), 1, $reason('STAFF'), null, 'Warehouse team', 'Staff room']] as [$ago, $p, $u, $packs, $r, $to, $name, $purpose]) {
    // Recorded today: costs only exist from the demo receipts, which are posted today.
    $from =$p->id === $P['kgin']->id ? $b['C12'] : ($p->id === $P['cbo']->id ? $b['A12'] : ($p->id === $P['tea']->id ? $b['A21'] : $b['A22']));
    $batch = $p->is_batch_tracked ? Batch::whereIn('id', StockBalance::where('product_id', $p->id)->where('location_id', $from->id)->where('on_hand', '>', 0)->select('batch_id'))
        ->orderBy('best_before')->first() : null;
    $give->record($manager, $p, $u, $packs, $from, $batch, $r, $to, $name, $purpose, $manager, (string) Str::uuid());
}
Carbon::setTestNow();

// --- Batch tracking: two ranges with nothing on an open pick list, to show "Apply to whole range" -----
// Fresh produce (eggs and honey, not batch-tracked yet) to turn on; Juices (two batches of apple, and
// orange juice past its best-before in quarantine) to turn off.
$fresh = Range::create(['name' => 'Fresh produce']);
$honey = $product(['sku' => 'HNY-RAW-500', 'name' => 'Raw Honey 500 g', 'category_id' => $cats['syrup']->id, 'range_id' => $fresh->id, 'base_unit' => 'jar',
    'sell_price' => '8.90', 'sell_channels' => 'portal'], [['Jar', 1, [], true, true]]);
$ledger->post([new MovementDraft($honey, $b['A21'], 24, MovementType::OpeningBalance, 'demo:honey:opening')], $manager);
$eggs->update(['range_id' => $fresh->id]);
$juices = Range::create(['name' => 'Juices']);
$apple = $product(['sku' => 'CPJ-APL-1L', 'name' => 'Cold-pressed Apple Juice 1 L', 'category_id' => $cats['juice']->id, 'range_id' => $juices->id, 'base_unit' => 'bottle',
    'is_chilled' => true, 'is_batch_tracked' => true, 'shelf_life_days' => 14, 'sell_price' => '6.50', 'sell_channels' => 'ordermentum'], [['Bottle', 1, [], true, true]]);
$ledger->post([
    new MovementDraft($apple, $b['C12'], 8, MovementType::OpeningBalance, 'demo:apple:1', Batch::findOrCreateFor($apple, 'CPA-1101', $d(6))),
    new MovementDraft($apple, $b['C12'], 12, MovementType::OpeningBalance, 'demo:apple:2', Batch::findOrCreateFor($apple, 'CPA-1112', $d(12))),
], $manager);
$P['oj']->update(['range_id' => $juices->id]);

// --- Finance → Income allocation ------------------------------------------------------------------
foreach (['income' => ['Demo Bank', '1010'], 'tax' => ['Demo Bank', '1012'], 'stock' => ['Demo Bank', '1011'], 'owners_comp' => ['Demo Bank', '1013'],
    'opex' => ['Demo Bank', '1014'], 'profit' => ['Demo Bank', '1015'], 'vault' => ['Other Demo Bank', '1016'], 'payroll' => ['Demo Bank', '1017']] as $role => [$bank, $last4]) {
    AllocationAccount::where('role', $role)->update(['institution' => $bank, 'last4' => $last4] + ($role === 'payroll' ? ['xero_code' => '1017'] : []));
}
Setting::put([AllocationSettings::FIXED_COSTS_WEEKLY => '2500', AllocationSettings::DIRECTOR_SALARIES => '3000', AllocationSettings::COMPANY_TAX_RATE => '25']);
Auth::setUser($admin);
AllocationStaff::create(['name' => 'Jordan Demo', 'role' => 'Warehouse hand', 'pay_type' => 'hourly', 'rate' => 30, 'hours_per_week' => 20, 'super_percent' => 12,
    'start_date' => $d(-200), 'is_active' => true]);
AllocationStaff::create(['name' => 'Taylor Demo', 'role' => 'Driver', 'pay_type' => 'salary', 'rate' => 58000, 'super_percent' => 12,
    'start_date' => $d(-6), 'is_active' => true]);
AllocationStaff::create(['name' => 'Casey Demo', 'role' => 'Casual picker', 'pay_type' => 'hourly', 'rate' => 32, 'hours_per_week' => 8, 'super_percent' => 12,
    'start_date' => $d(-300), 'end_date' => $d(-40), 'is_active' => false]);
AllocationStaff::syncPayrollAccount();

$allocator = app(IncomeAllocator::class);
$days = AllocationSettings::days();
$next = AllocationMath::nextDate($today->toDateString(), $days);
$prev = AllocationMath::previousDate($next, $days);
$last = $allocator->defaults($prev);
foreach ([[2, 'Card settlement', 3120.40], [5, 'Direct credit Pelican Beach Cafe', 1480.00], [9, 'Card settlement', 2905.15]] as [$offset, $desc, $amount]) {
    $allocator->addReceipt($admin, ['received_on' => Carbon::parse($last['from'])->addDays(min($offset, 13))->toDateString(), 'description' => $desc, 'amount' => $amount]);
}
$run = $allocator->record($admin, $prev, $last['from'], $last['to'], [], AllocationMath::cents(AllocationReceipt::waiting()->sum('amount')));

// This period's bank statement, imported as a CSV: matched to orders by SO number, portal ORD- ref and Ordermentum invoice number.
$fmt = fn (int $ago) => Carbon::parse($today)->subDays(min($ago, (int) Carbon::parse($prev)->diffInDays($today)))->format('d/m/Y');
$allocator->import($admin, [
    ['Date', 'Description', 'Amount', 'Balance'],
    [$fmt(6), 'Direct credit Coastline Deli '.$history[6]->number, '106.20', '0'],
    [$fmt(5), 'Stripe payout '.$history[7]->external_ref, '109.20', '0'],
    [$fmt(5), 'Ordermentum '.$history[5]->channel_invoice_number, '106.20', '0'],
    [$fmt(4), 'Card settlement', '2840.55', '0'],
    [$fmt(3), 'Bank fee', '-12.00', '0'],
    [$fmt(2), 'Card settlement', '3315.90', '0'],
    [$fmt(1), 'Direct credit Jetty Espresso Bar', '1265.00', '0'],
], 'demo-statement.csv');

echo "Demo data ready.\n";
echo "Income allocation: last run {$run->allocation_date->toDateString()}, next {$next}.\n";
echo 'Suggested POs: '.$suggested->map(fn ($r) => $r['po']->number.' '.$r['po']->supplier->name)->implode(', ').PHP_EOL;
echo 'Admin: alex.admin@example.com / demo-password-1, TOTP secret '.TOTP_SECRET.PHP_EOL;
echo "Zone 1 pick list {$list->number} (Sam), packed list {$list2->number} (Casey). Run {$run->id} / {$goldRun->id}\n";
