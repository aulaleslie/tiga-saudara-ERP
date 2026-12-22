<?php

namespace Modules\Pos\Tests\Feature;

use App\Models\User;
use App\Support\SalesLocationResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Currency\Entities\Currency;
use Modules\People\Entities\Customer;
use Modules\Pos\Entities\PosSession;
use Modules\Pos\Entities\PosTerminal;
use Modules\Pos\Entities\PosTerminalPolicy;
use Modules\Pos\Services\PosCartService;
use Modules\Pos\Services\PosCartSessionStore;
use Modules\Product\Entities\Category;
use Modules\Product\Entities\Product;
use Modules\Product\Entities\ProductPrice;
use Modules\Product\Entities\ProductStock;
use Modules\Product\Entities\ProductUnitConversion;
use Modules\Product\Entities\ProductUnitConversionPrice;
use Modules\Setting\Entities\Location;
use Modules\Setting\Entities\Setting;
use Modules\Setting\Entities\Unit;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * @group pos-selected-conversion-pricing
 */
class PosSelectedConversionPricingTest extends TestCase
{
    use RefreshDatabase;

    private int $terminalSequence = 1;

    protected function setUp(): void
    {
        parent::setUp();

        Currency::create([
            'currency_name' => 'Rupiah',
            'code' => 'IDR',
            'symbol' => 'Rp',
            'thousand_separator' => '.',
            'decimal_separator' => ',',
            'exchange_rate' => 1,
        ]);

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        foreach ([
            'pos.access',
            'pos.sell',
            'pos.sessions.open',
        ] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function conversionCreationOrderProvider(): array
    {
        return [
            'pack 100 created before pack 50' => [true],
            'pack 50 created before pack 100' => [false],
        ];
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function addOrderProvider(): array
    {
        return [
            'pack 50 added before pack 100' => [true],
            'pack 100 added before pack 50' => [false],
        ];
    }

    /**
     * @dataProvider conversionCreationOrderProvider
     */
    public function test_selected_pack_50_and_pack_100_use_their_own_configured_prices_regardless_of_creation_order(
        bool $createPack100First
    ): void {
        $setting = $this->createSetting('RJ45-SELECT-' . ($createPack100First ? '100FIRST' : '50FIRST'));
        [$cashier1, $location] = $this->createCashierAndOpenSession($setting, 'CASHIER-SEL-A-' . ($createPack100First ? '1' : '2'));
        [$cashier2] = $this->createCashierAndOpenSession($setting, 'CASHIER-SEL-B-' . ($createPack100First ? '1' : '2'));

        [$product, $pack50, $pack100] = $this->createRj45ProductWithTwoPacks(
            $setting,
            $location,
            $cashier1->id,
            $createPack100First
        );

        // Select 1 x 50-piece pack -> qty 50, total Rp50,000, 1 x PK50
        $resp50 = $this->actingAs($cashier1)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.cart.lines.store'), [
                'product_id' => $product->id,
                'qty' => 1,
                'conversion_id' => $pack50->id,
            ]);

        $resp50->assertOk();
        $lines50 = array_values($resp50->json('cart_snapshot.lines'));
        $this->assertCount(1, $lines50);
        $line50 = $lines50[0];

        $this->assertSame('PACKED', $line50['price_source']);
        $this->assertSame(50, $line50['qty']);
        $this->assertSame($pack50->id, $line50['conversion_id']);
        $this->assertSame($pack50->id, $line50['pricing_basis']['conversion_id']);
        $this->assertEquals(50000.0, (float) $line50['line_total']);
        $this->assertSame(1, $line50['breakdown']['box_count']);
        $this->assertSame(0, $line50['breakdown']['loose_count']);
        $this->assertSame(50, $line50['breakdown']['factor']);
        $this->assertSame('PK50', $line50['breakdown']['conversion_unit_label']);
        $this->assertSame('PCS', $line50['breakdown']['base_unit_label']);

        // Select 1 x 100-piece pack in second cashier's cart -> qty 100, total Rp100,000, 1 x PK100
        $resp100 = $this->actingAs($cashier2)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.cart.lines.store'), [
                'product_id' => $product->id,
                'qty' => 1,
                'conversion_id' => $pack100->id,
            ]);

        $resp100->assertOk();
        $lines100 = array_values($resp100->json('cart_snapshot.lines'));
        $this->assertCount(1, $lines100);
        $line100 = $lines100[0];

        $this->assertSame('PACKED', $line100['price_source']);
        $this->assertSame(100, $line100['qty']);
        $this->assertSame($pack100->id, $line100['conversion_id']);
        $this->assertSame($pack100->id, $line100['pricing_basis']['conversion_id']);
        $this->assertEquals(100000.0, (float) $line100['line_total']);
        $this->assertSame(1, $line100['breakdown']['box_count']);
        $this->assertSame(0, $line100['breakdown']['loose_count']);
        $this->assertSame(100, $line100['breakdown']['factor']);
        $this->assertSame('PK100', $line100['breakdown']['conversion_unit_label']);
        $this->assertSame('PCS', $line100['breakdown']['base_unit_label']);
    }

    public function test_active_business_determines_selected_pack_price(): void
    {
        $setting1 = $this->createSetting('RJ45-BIZ-1');
        $setting2 = $this->createSetting('RJ45-BIZ-2');

        [$cashier1, $location1] = $this->createCashierAndOpenSession($setting1, 'CASHIER-BIZ-1');
        [$cashier2, $location2] = $this->createCashierAndOpenSession($setting2, 'CASHIER-BIZ-2');

        [$product, $pack50, $pack100] = $this->createRj45ProductWithTwoPacks(
            $setting1,
            $location1,
            $cashier1->id,
            true,
            5000.0,
            50000.0,
            100000.0
        );

        // Configure product stock and acting-business prices in setting 2
        ProductPrice::create([
            'product_id' => $product->id,
            'setting_id' => $setting2->id,
            'sale_price' => 5000.0,
        ]);

        ProductStock::create([
            'product_id' => $product->id,
            'location_id' => $location2->id,
            'quantity' => 1000,
            'quantity_non_tax' => 1000,
            'quantity_tax' => 0,
            'broken_quantity_non_tax' => 0,
            'broken_quantity_tax' => 0,
            'broken_quantity' => 0,
        ]);

        ProductUnitConversionPrice::create([
            'product_unit_conversion_id' => $pack100->id,
            'setting_id' => $setting2->id,
            'price' => 110000.0,
            'sales_enabled' => true,
        ]);

        ProductUnitConversionPrice::create([
            'product_unit_conversion_id' => $pack50->id,
            'setting_id' => $setting2->id,
            'price' => 60000.0,
            'sales_enabled' => true,
        ]);

        $resp = $this->actingAs($cashier2)
            ->withSession(['setting_id' => $setting2->id])
            ->postJson(route('pos.sell.cart.lines.store'), [
                'product_id' => $product->id,
                'qty' => 1,
                'conversion_id' => $pack50->id,
            ]);

        $resp->assertOk();
        $line = array_values($resp->json('cart_snapshot.lines'))[0];

        $this->assertSame('PACKED', $line['price_source']);
        $this->assertSame(50, $line['qty']);
        $this->assertSame($pack50->id, $line['pricing_basis']['conversion_id']);
        $this->assertEquals(60000.0, (float) $line['line_total']);
    }

    public function test_missing_selected_conversion_price_falls_back_to_base_price_without_substituting_sibling_pack(): void
    {
        $setting = $this->createSetting('RJ45-NO-PRICE');
        [$cashier, $location] = $this->createCashierAndOpenSession($setting, 'CASHIER-NOPRICE');

        $product = $this->createStockedProduct(
            $setting,
            $location,
            'RJ45-NOPRICE-001',
            'RJ45 TEMBUS',
            5000.0,
            $cashier->id
        );

        $unit100 = Unit::firstOrCreate(['name' => 'Pack 100', 'short_name' => 'PK100']);
        $unit50 = Unit::firstOrCreate(['name' => 'Pack 50', 'short_name' => 'PK50']);

        $pack100 = ProductUnitConversion::create([
            'product_id' => $product->id,
            'unit_id' => $unit100->id,
            'base_unit_id' => $product->base_unit_id,
            'conversion_factor' => 100,
            'barcode' => 'BC-NOPRICE-100',
        ]);

        ProductUnitConversionPrice::create([
            'product_unit_conversion_id' => $pack100->id,
            'setting_id' => $setting->id,
            'price' => 100000.0,
            'sales_enabled' => true,
        ]);

        // Pack 50 has NO ProductUnitConversionPrice row for this setting
        $pack50 = ProductUnitConversion::create([
            'product_id' => $product->id,
            'unit_id' => $unit50->id,
            'base_unit_id' => $product->base_unit_id,
            'conversion_factor' => 50,
            'barcode' => 'BC-NOPRICE-50',
        ]);

        // Adding 2 x pack 50 = 100 base units: must NOT substitute pack 100 (Rp100,000);
        // must use base-price fallback (100 x Rp5,000 = Rp500,000)
        $resp = $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.cart.lines.store'), [
                'product_id' => $product->id,
                'qty' => 2,
                'conversion_id' => $pack50->id,
            ]);

        $resp->assertOk();
        $line = array_values($resp->json('cart_snapshot.lines'))[0];

        $this->assertSame('BASE', $line['price_source']);
        $this->assertSame(100, $line['qty']);
        $this->assertSame($pack50->id, $line['conversion_id']);
        $this->assertEquals(5000.0, (float) $line['unit_price']);
        $this->assertEquals(500000.0, (float) $line['line_total']);
        $this->assertNull($line['pricing_basis'] ?? null);
    }

    public function test_cached_selected_basis_survives_quantity_update_and_master_price_change_without_pricing_queries(): void
    {
        $setting = $this->createSetting('RJ45-CACHED-QTY');
        [$cashier, $location] = $this->createCashierAndOpenSession($setting, 'CASHIER-CACHED');

        [$product, $pack50] = $this->createRj45ProductWithTwoPacks($setting, $location, $cashier->id, true);

        $addResp = $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.cart.lines.store'), [
                'product_id' => $product->id,
                'qty' => 1,
                'conversion_id' => $pack50->id,
            ]);

        $addResp->assertOk();
        $lineId = array_values($addResp->json('cart_snapshot.lines'))[0]['line_id'];

        // Mutate master product price and conversion price after cart capture
        ProductPrice::query()
            ->where('product_id', $product->id)
            ->where('setting_id', $setting->id)
            ->update(['sale_price' => 9000.0]);

        ProductUnitConversionPrice::query()
            ->where('product_unit_conversion_id', $pack50->id)
            ->where('setting_id', $setting->id)
            ->update(['price' => 75000.0]);

        DB::enableQueryLog();
        DB::flushQueryLog();

        // Update qty to 51 base units -> 1 x Rp50,000 + 1 x Rp5,000 = Rp55,000
        $updateResp = $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->patchJson(route('pos.sell.cart.lines.update', ['lineId' => $lineId]), [
                'qty' => 51,
            ]);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $updateResp->assertOk();
        $line = array_values($updateResp->json('cart_snapshot.lines'))[0];

        $this->assertSame('PACKED', $line['price_source']);
        $this->assertSame(51, $line['qty']);
        $this->assertEquals(55000.0, (float) $line['line_total']);
        $this->assertSame(1, $line['breakdown']['box_count']);
        $this->assertSame(1, $line['breakdown']['loose_count']);
        $this->assertSame(50, $line['breakdown']['factor']);
        $this->assertSame('PK50', $line['breakdown']['conversion_unit_label']);
        $this->assertSame('PCS', $line['breakdown']['base_unit_label']);

        $this->assertNoPricingLookupQueries($queries);
    }

    public function test_missing_basis_recovery_rebuilds_using_row_explicit_conversion_and_acting_business_price(): void
    {
        $setting = $this->createSetting('RJ45-REBUILD');
        [$cashier, $location, $session] = $this->createCashierAndOpenSession($setting, 'CASHIER-REBUILD');

        [$product, $pack50] = $this->createRj45ProductWithTwoPacks($setting, $location, $cashier->id, true);

        $addResp = $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.cart.lines.store'), [
                'product_id' => $product->id,
                'qty' => 1,
                'conversion_id' => $pack50->id,
            ]);

        $addResp->assertOk();
        $lineId = array_values($addResp->json('cart_snapshot.lines'))[0]['line_id'];

        // Simulate missing cached pricing_basis on stored cart row
        $store = app(PosCartSessionStore::class);
        $cart = $store->getCart($setting->id, $session->id);
        unset($cart['lines'][$lineId]['pricing_basis']);
        $store->putCart($setting->id, $session->id, $cart);

        // Trigger automatic repricing via customer selection update (non-tier customer)
        $walkIn = Customer::create([
            'customer_name' => 'Walk-in Non-Tier',
            'customer_email' => 'walkin-rebuild@example.com',
            'customer_phone' => '0811111111',
            'tier' => null,
        ]);

        $repriceResp = $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->patchJson(route('pos.sell.cart.customer.update'), [
                'customer_id' => $walkIn->id,
            ]);

        $repriceResp->assertOk();
        $line = array_values($repriceResp->json('cart_snapshot.lines'))[0];

        $this->assertSame('PACKED', $line['price_source']);
        $this->assertSame(50, $line['qty']);
        $this->assertEquals(50000.0, (float) $line['line_total']);
        $this->assertSame($pack50->id, $line['pricing_basis']['conversion_id']);
        $this->assertSame(50, $line['pricing_basis']['factor']);
        $this->assertSame(5000000, $line['pricing_basis']['box_price']);
        $this->assertSame('PK50', $line['breakdown']['conversion_unit_label']);
    }

    public function test_invalid_conversion_selections_remain_rejected(): void
    {
        $setting = $this->createSetting('RJ45-REJECT');
        [$cashier, $location] = $this->createCashierAndOpenSession($setting, 'CASHIER-REJECT');

        [$product] = $this->createRj45ProductWithTwoPacks($setting, $location, $cashier->id, true);
        $otherProduct = $this->createStockedProduct($setting, $location, 'OTHER-SKU', 'Other Product', 2000.0, $cashier->id);

        $unitDisabled = Unit::firstOrCreate(['name' => 'Disabled Pack', 'short_name' => 'DPK']);
        $disabledConv = ProductUnitConversion::create([
            'product_id' => $product->id,
            'unit_id' => $unitDisabled->id,
            'base_unit_id' => $product->base_unit_id,
            'conversion_factor' => 25,
            'barcode' => 'BC-DISABLED-25',
        ]);
        ProductUnitConversionPrice::create([
            'product_unit_conversion_id' => $disabledConv->id,
            'setting_id' => $setting->id,
            'price' => 25000.0,
            'sales_enabled' => false,
        ]);

        $foreignConv = ProductUnitConversion::create([
            'product_id' => $otherProduct->id,
            'unit_id' => $unitDisabled->id,
            'base_unit_id' => $otherProduct->base_unit_id,
            'conversion_factor' => 10,
            'barcode' => 'BC-FOREIGN-10',
        ]);

        $unitInvalid = Unit::firstOrCreate(['name' => 'Invalid Pack', 'short_name' => 'IPK']);
        $invalidFactorConv = ProductUnitConversion::create([
            'product_id' => $product->id,
            'unit_id' => $unitInvalid->id,
            'base_unit_id' => $product->base_unit_id,
            'conversion_factor' => 1,
            'barcode' => 'BC-INVALID-1',
        ]);

        foreach ([$disabledConv->id, $foreignConv->id, $invalidFactorConv->id] as $badConversionId) {
            $resp = $this->actingAs($cashier)
                ->withSession(['setting_id' => $setting->id])
                ->postJson(route('pos.sell.cart.lines.store'), [
                    'product_id' => $product->id,
                    'qty' => 1,
                    'conversion_id' => $badConversionId,
                ]);

            $resp->assertStatus(422);
        }
    }

    /**
     * @dataProvider addOrderProvider
     */
    public function test_different_packs_remain_separate_rows_in_either_add_order_and_repeated_pack_50_merges(
        bool $addPack50First
    ): void {
        $setting = $this->createSetting('RJ45-SEP-' . ($addPack50First ? '50FIRST' : '100FIRST'));
        [$cashier, $location] = $this->createCashierAndOpenSession($setting, 'CASHIER-SEP-' . ($addPack50First ? 'A' : 'B'));

        [$product, $pack50, $pack100] = $this->createRj45ProductWithTwoPacks($setting, $location, $cashier->id, true);

        $firstId = $addPack50First ? $pack50->id : $pack100->id;
        $secondId = $addPack50First ? $pack100->id : $pack50->id;

        $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.cart.lines.store'), [
                'product_id' => $product->id,
                'qty' => 1,
                'conversion_id' => $firstId,
            ])
            ->assertOk();

        $respBoth = $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.cart.lines.store'), [
                'product_id' => $product->id,
                'qty' => 1,
                'conversion_id' => $secondId,
            ]);

        $respBoth->assertOk();
        $snapshotBoth = $respBoth->json('cart_snapshot');
        $linesBoth = array_values($snapshotBoth['lines']);

        $this->assertCount(2, $linesBoth);
        $this->assertEquals(150000.0, (float) $snapshotBoth['totals']['grand_total']);

        $byConversion = [];
        foreach ($linesBoth as $line) {
            $byConversion[$line['conversion_id']] = $line;
        }

        $this->assertArrayHasKey($pack50->id, $byConversion);
        $this->assertArrayHasKey($pack100->id, $byConversion);
        $this->assertSame(50, $byConversion[$pack50->id]['qty']);
        $this->assertEquals(50000.0, (float) $byConversion[$pack50->id]['line_total']);
        $this->assertSame('PK50', $byConversion[$pack50->id]['breakdown']['conversion_unit_label']);
        $this->assertSame(100, $byConversion[$pack100->id]['qty']);
        $this->assertEquals(100000.0, (float) $byConversion[$pack100->id]['line_total']);
        $this->assertSame('PK100', $byConversion[$pack100->id]['breakdown']['conversion_unit_label']);

        // Repeated add of pack 50 merges into the pack-50 row (100 pcs = Rp100,000, 2 x PK50)
        // while leaving the pack-100 row untouched
        $respRepeat = $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.cart.lines.store'), [
                'product_id' => $product->id,
                'qty' => 1,
                'conversion_id' => $pack50->id,
            ]);

        $respRepeat->assertOk();
        $snapshotRepeat = $respRepeat->json('cart_snapshot');
        $linesRepeat = array_values($snapshotRepeat['lines']);

        $this->assertCount(2, $linesRepeat);
        $this->assertEquals(200000.0, (float) $snapshotRepeat['totals']['grand_total']);

        $byConversionAfter = [];
        foreach ($linesRepeat as $line) {
            $byConversionAfter[$line['conversion_id']] = $line;
        }

        $this->assertSame(100, $byConversionAfter[$pack50->id]['qty']);
        $this->assertEquals(100000.0, (float) $byConversionAfter[$pack50->id]['line_total']);
        $this->assertSame(2, $byConversionAfter[$pack50->id]['breakdown']['box_count']);
        $this->assertSame(0, $byConversionAfter[$pack50->id]['breakdown']['loose_count']);
        $this->assertSame(50, $byConversionAfter[$pack50->id]['breakdown']['factor']);
        $this->assertSame('PK50', $byConversionAfter[$pack50->id]['breakdown']['conversion_unit_label']);

        $this->assertSame(100, $byConversionAfter[$pack100->id]['qty']);
        $this->assertEquals(100000.0, (float) $byConversionAfter[$pack100->id]['line_total']);
        $this->assertSame(1, $byConversionAfter[$pack100->id]['breakdown']['box_count']);
        $this->assertSame(100, $byConversionAfter[$pack100->id]['breakdown']['factor']);
    }

    public function test_customer_tier_switch_and_return_preserves_distinct_pack_identities_without_pricing_queries(): void
    {
        $setting = $this->createSetting('RJ45-TIER-SWITCH');
        [$cashier, $location] = $this->createCashierAndOpenSession($setting, 'CASHIER-TIER');

        [$product, $pack50, $pack100] = $this->createRj45ProductWithTwoPacks(
            $setting,
            $location,
            $cashier->id,
            true,
            5000.0,
            50000.0,
            100000.0,
            4000.0,
            3500.0
        );

        $wholesaler = Customer::create([
            'customer_name' => 'Wholesaler Tier',
            'customer_email' => 'wholesaler-sel@example.com',
            'customer_phone' => '0812222222',
            'tier' => 'WHOLESALER',
        ]);

        // Add both packs
        $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.cart.lines.store'), [
                'product_id' => $product->id,
                'qty' => 1,
                'conversion_id' => $pack50->id,
            ])
            ->assertOk();

        $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.cart.lines.store'), [
                'product_id' => $product->id,
                'qty' => 1,
                'conversion_id' => $pack100->id,
            ])
            ->assertOk();

        // Switch to WHOLESALER tier -> bypasses box pricing, must keep 2 separate rows and issue no pricing lookups
        DB::enableQueryLog();
        DB::flushQueryLog();

        $tierResp = $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->patchJson(route('pos.sell.cart.customer.update'), [
                'customer_id' => $wholesaler->id,
            ]);

        $tierQueries = DB::getQueryLog();
        DB::flushQueryLog();

        $tierResp->assertOk();
        $tierLines = array_values($tierResp->json('cart_snapshot.lines'));
        $this->assertCount(2, $tierLines);
        $this->assertNoPricingLookupQueries($tierQueries);

        $tierByConv = [];
        foreach ($tierLines as $line) {
            $tierByConv[$line['conversion_id']] = $line;
        }
        $this->assertEquals(200000.0, (float) $tierByConv[$pack50->id]['line_total']); // 50 * 4000
        $this->assertEquals(400000.0, (float) $tierByConv[$pack100->id]['line_total']); // 100 * 4000

        // Return to non-tier (clear customer) -> must keep 2 separate rows and restore Rp50,000 + Rp100,000
        $nonTierResp = $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->patchJson(route('pos.sell.cart.customer.update'), [
                'customer_id' => null,
            ]);

        $nonTierQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $nonTierResp->assertOk();
        $nonTierLines = array_values($nonTierResp->json('cart_snapshot.lines'));
        $this->assertCount(2, $nonTierLines);
        $this->assertNoPricingLookupQueries($nonTierQueries);

        $nonTierByConv = [];
        foreach ($nonTierLines as $line) {
            $nonTierByConv[$line['conversion_id']] = $line;
        }
        $this->assertEquals(50000.0, (float) $nonTierByConv[$pack50->id]['line_total']);
        $this->assertSame('PK50', $nonTierByConv[$pack50->id]['breakdown']['conversion_unit_label']);
        $this->assertEquals(100000.0, (float) $nonTierByConv[$pack100->id]['line_total']);
        $this->assertSame('PK100', $nonTierByConv[$pack100->id]['breakdown']['conversion_unit_label']);
    }

    public function test_override_reset_preserves_selected_pack_basis_and_distinct_identity(): void
    {
        $setting = $this->createSetting('RJ45-OVERRIDE-RESET');
        [$cashier, $location, $session] = $this->createCashierAndOpenSession($setting, 'CASHIER-OVR');

        [$product, $pack50, $pack100] = $this->createRj45ProductWithTwoPacks($setting, $location, $cashier->id, true);

        $resp50 = $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.cart.lines.store'), [
                'product_id' => $product->id,
                'qty' => 1,
                'conversion_id' => $pack50->id,
            ])
            ->assertOk();

        $line50Id = array_values($resp50->json('cart_snapshot.lines'))[0]['line_id'];

        $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.cart.lines.store'), [
                'product_id' => $product->id,
                'qty' => 1,
                'conversion_id' => $pack100->id,
            ])
            ->assertOk();

        // Simulate an applied LINE_TOTAL_OVERRIDE on the pack-50 row
        $store = app(PosCartSessionStore::class);
        $cart = $store->getCart($setting->id, $session->id);
        $cart['lines'][$line50Id]['price_source'] = 'LINE_TOTAL_OVERRIDE';
        $cart['lines'][$line50Id]['unit_price'] = 900.0;
        $cart['lines'][$line50Id]['line_total'] = 4500000;
        $cart['lines'][$line50Id]['line_total_minor'] = 4500000;
        $cart['lines'][$line50Id]['line_net_minor'] = 4500000;
        $cart['lines'][$line50Id]['line_gross_minor'] = 4500000;
        $cart['lines'][$line50Id]['line_discount_minor'] = 0;
        $cart['lines'][$line50Id]['line_tax_minor'] = 0;
        $cart['lines'][$line50Id]['line_taxable_base_minor'] = 4500000;
        $store->putCart($setting->id, $session->id, $cart);

        // Clearing/updating customer resets overrides and restores standard packed pricing
        $resetResp = $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->patchJson(route('pos.sell.cart.customer.update'), [
                'customer_id' => null,
            ]);

        $resetResp->assertOk();
        $lines = array_values($resetResp->json('cart_snapshot.lines'));
        $this->assertCount(2, $lines);

        $byConv = [];
        foreach ($lines as $line) {
            $byConv[$line['conversion_id']] = $line;
        }

        $this->assertSame('PACKED', $byConv[$pack50->id]['price_source']);
        $this->assertEquals(50000.0, (float) $byConv[$pack50->id]['line_total']);
        $this->assertSame($pack50->id, $byConv[$pack50->id]['pricing_basis']['conversion_id']);
        $this->assertSame('PK50', $byConv[$pack50->id]['breakdown']['conversion_unit_label']);

        $this->assertSame('PACKED', $byConv[$pack100->id]['price_source']);
        $this->assertEquals(100000.0, (float) $byConv[$pack100->id]['line_total']);
        $this->assertSame($pack100->id, $byConv[$pack100->id]['pricing_basis']['conversion_id']);
        $this->assertSame('PK100', $byConv[$pack100->id]['breakdown']['conversion_unit_label']);
    }

    public function test_legacy_bases_without_conversion_identity_remain_safe_and_distinct_without_pricing_queries(): void
    {
        $setting = $this->createSetting('RJ45-LEGACY');
        [$cashier, $location, $session] = $this->createCashierAndOpenSession($setting, 'CASHIER-LEGACY');

        [$product, $pack50, $pack100] = $this->createRj45ProductWithTwoPacks($setting, $location, $cashier->id, true);

        // Seed two legacy PACKED rows whose pricing_basis predates conversion_id:
        // Row 1 has explicit line conversion_id = $pack50->id (frozen box_price = Rp48,000)
        // Row 2 has null conversion_id (legacy base-search packed row, frozen box_price = Rp95,000)
        $store = app(PosCartSessionStore::class);
        $cart = $store->getCart($setting->id, $session->id);
        $cart['next_line_id'] = 3;
        $cart['lines'] = [
            1 => [
                'line_id' => 1,
                'product_id' => $product->id,
                'product_name' => $product->product_name,
                'product_code' => $product->product_code,
                'barcode' => $product->barcode,
                'stock_managed' => true,
                'serial_number_required' => false,
                'assigned_serials' => [],
                'qty' => 50,
                'available_qty' => 1000,
                'unit_price' => 960.0,
                'line_discount_type' => 'fixed',
                'line_discount_value' => 0.0,
                'tax_id' => null,
                'tax_name' => null,
                'tax_rate' => 0.0,
                'merge_key' => "{$product->id}:PACKED:null:null:null",
                'price_source' => 'PACKED',
                'price_valid' => true,
                'price_error' => null,
                'conversion_id' => $pack50->id,
                'conversion_unit_name' => 'Pack 50',
                'bundle_id' => null,
                'bundle_name' => null,
                'bundle_price' => 0.0,
                'bundle_items' => [],
                'line_total' => 4800000,
                'pricing_basis' => [
                    'factor' => 50,
                    'box_price' => 4800000,
                    'base_price' => 500000,
                    'tier_1_price' => 0,
                    'tier_2_price' => 0,
                    'tax_id' => null,
                    'tax_name' => null,
                    'tax_rate' => 0.0,
                    'conversion_unit_label' => 'PK50',
                    'base_unit_label' => 'PCS',
                ],
            ],
            2 => [
                'line_id' => 2,
                'product_id' => $product->id,
                'product_name' => $product->product_name,
                'product_code' => $product->product_code,
                'barcode' => $product->barcode,
                'stock_managed' => true,
                'serial_number_required' => false,
                'assigned_serials' => [],
                'qty' => 100,
                'available_qty' => 1000,
                'unit_price' => 950.0,
                'line_discount_type' => 'fixed',
                'line_discount_value' => 0.0,
                'tax_id' => null,
                'tax_name' => null,
                'tax_rate' => 0.0,
                'merge_key' => "{$product->id}:PACKED:null:null:null",
                'price_source' => 'PACKED',
                'price_valid' => true,
                'price_error' => null,
                'conversion_id' => null,
                'conversion_unit_name' => null,
                'bundle_id' => null,
                'bundle_name' => null,
                'bundle_price' => 0.0,
                'bundle_items' => [],
                'line_total' => 9500000,
                'pricing_basis' => [
                    'factor' => 100,
                    'box_price' => 9500000,
                    'base_price' => 500000,
                    'tier_1_price' => 0,
                    'tier_2_price' => 0,
                    'tax_id' => null,
                    'tax_name' => null,
                    'tax_rate' => 0.0,
                    'conversion_unit_label' => 'PK100',
                    'base_unit_label' => 'PCS',
                ],
            ],
        ];
        $store->putCart($setting->id, $session->id, $cart);

        // Customer update triggers merge-key rebuild without pricing queries; both legacy rows remain separate and frozen
        DB::enableQueryLog();
        DB::flushQueryLog();

        $repriceResp = $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->patchJson(route('pos.sell.cart.customer.update'), [
                'customer_id' => null,
            ]);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $repriceResp->assertOk();
        $this->assertNoPricingLookupQueries($queries);

        $lines = array_values($repriceResp->json('cart_snapshot.lines'));
        $this->assertCount(2, $lines);
        $this->assertEquals(48000.0, (float) $lines[0]['line_total']);
        $this->assertEquals(95000.0, (float) $lines[1]['line_total']);

        // Adding a new pack-100 row must NOT merge ambiguously into legacy row 2
        $addPack100Resp = $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.cart.lines.store'), [
                'product_id' => $product->id,
                'qty' => 1,
                'conversion_id' => $pack100->id,
            ]);

        $addPack100Resp->assertOk();
        $linesAfterAdd = array_values($addPack100Resp->json('cart_snapshot.lines'));
        $this->assertCount(3, $linesAfterAdd);
    }

    public function test_base_search_and_explicit_pack_merge_when_effective_conversion_matches(): void
    {
        $setting = $this->createSetting('RJ45-BASE-MERGE');
        [$cashier, $location] = $this->createCashierAndOpenSession($setting, 'CASHIER-BMERGE');

        // Pack 100 created first -> unselected base search picks pack 100 as its effective conversion
        [$product, $pack50, $pack100] = $this->createRj45ProductWithTwoPacks($setting, $location, $cashier->id, true);

        // Add 10 base units via search (no conversion_id) -> effective basis is pack 100
        $respBase = $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.cart.lines.store'), [
                'product_id' => $product->id,
                'qty' => 10,
            ]);

        $respBase->assertOk();
        $this->assertCount(1, $respBase->json('cart_snapshot.lines'));

        // Add 1 x pack 100 explicitly -> same effective conversion ($pack100->id), so it merges into 110 pcs
        $respPack100 = $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.cart.lines.store'), [
                'product_id' => $product->id,
                'qty' => 1,
                'conversion_id' => $pack100->id,
            ]);

        $respPack100->assertOk();
        $linesAfter100 = array_values($respPack100->json('cart_snapshot.lines'));
        $this->assertCount(1, $linesAfter100);
        $this->assertSame(110, $linesAfter100[0]['qty']);
        // 1 x Rp100,000 + 10 x Rp5,000 = Rp150,000
        $this->assertEquals(150000.0, (float) $linesAfter100[0]['line_total']);

        // Add 1 x pack 50 explicitly -> different effective conversion ($pack50->id), stays separate
        $respPack50 = $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.cart.lines.store'), [
                'product_id' => $product->id,
                'qty' => 1,
                'conversion_id' => $pack50->id,
            ]);

        $respPack50->assertOk();
        $linesAfter50 = array_values($respPack50->json('cart_snapshot.lines'));
        $this->assertCount(2, $linesAfter50);
        $this->assertEquals(200000.0, (float) $respPack50->json('cart_snapshot.totals.grand_total'));
    }

    // --- Helpers ---

    /**
     * @param  array<int, array<string, mixed>>  $queries
     */
    private function assertNoPricingLookupQueries(array $queries): void
    {
        $forbiddenTables = [
            'products',
            'product_unit_conversions',
            'product_unit_conversion_prices',
            'product_prices',
            'taxes',
        ];

        $offending = [];
        foreach ($queries as $entry) {
            $sql = strtolower((string) ($entry['query'] ?? ''));
            // Snapshot rendering hydrates stock_managed/serial_number_required metadata,
            // which is unrelated to product/conversion/price/tax pricing lookups.
            if (preg_match('/^select "id", "stock_managed", "serial_number_required" from "products" where "id" in \(/', $sql) === 1) {
                continue;
            }
            foreach ($forbiddenTables as $table) {
                if (preg_match('/\b' . preg_quote($table, '/') . '\b/', $sql) === 1) {
                    $offending[] = $sql;
                    break;
                }
            }
        }

        $this->assertSame([], $offending, 'Expected no product/conversion/price/tax lookup queries during cached repricing.');
    }

    /**
     * @return array{0: Product, 1: ProductUnitConversion, 2: ProductUnitConversion}
     */
    private function createRj45ProductWithTwoPacks(
        Setting $setting,
        Location $location,
        int $createdBy,
        bool $createPack100First = true,
        float $basePrice = 5000.0,
        float $pack50Price = 50000.0,
        float $pack100Price = 100000.0,
        float $tier1Price = 0.0,
        float $tier2Price = 0.0
    ): array {
        $product = $this->createStockedProduct(
            $setting,
            $location,
            'RJ45-TEMBUS-' . $setting->id,
            'RJ45 TEMBUS',
            $basePrice,
            $createdBy,
            $tier1Price,
            $tier2Price
        );

        $unit50 = Unit::firstOrCreate(['name' => 'Pack 50', 'short_name' => 'PK50']);
        $unit100 = Unit::firstOrCreate(['name' => 'Pack 100', 'short_name' => 'PK100']);

        $createPack50 = function () use ($product, $unit50, $setting, $pack50Price): ProductUnitConversion {
            $conv = ProductUnitConversion::create([
                'product_id' => $product->id,
                'unit_id' => $unit50->id,
                'base_unit_id' => $product->base_unit_id,
                'conversion_factor' => 50,
                'barcode' => 'BC-RJ45-50-' . $product->id,
            ]);

            ProductUnitConversionPrice::create([
                'product_unit_conversion_id' => $conv->id,
                'setting_id' => $setting->id,
                'price' => $pack50Price,
                'sales_enabled' => true,
            ]);

            return $conv;
        };

        $createPack100 = function () use ($product, $unit100, $setting, $pack100Price): ProductUnitConversion {
            $conv = ProductUnitConversion::create([
                'product_id' => $product->id,
                'unit_id' => $unit100->id,
                'base_unit_id' => $product->base_unit_id,
                'conversion_factor' => 100,
                'barcode' => 'BC-RJ45-100-' . $product->id,
            ]);

            ProductUnitConversionPrice::create([
                'product_unit_conversion_id' => $conv->id,
                'setting_id' => $setting->id,
                'price' => $pack100Price,
                'sales_enabled' => true,
            ]);

            return $conv;
        };

        if ($createPack100First) {
            $pack100 = $createPack100();
            $pack50 = $createPack50();
        } else {
            $pack50 = $createPack50();
            $pack100 = $createPack100();
        }

        return [$product, $pack50, $pack100];
    }

    private function createSetting(string $name): Setting
    {
        return Setting::create([
            'company_name' => $name,
            'company_email' => strtolower(str_replace(' ', '.', $name)) . '@example.com',
            'company_phone' => '0800000000',
            'company_address' => 'Address',
            'default_currency_id' => Currency::query()->value('id'),
            'default_currency_position' => 'prefix',
            'notification_email' => 'notify@example.com',
            'footer_text' => 'Footer',
            'document_prefix' => 'DOC',
            'purchase_prefix_document' => 'PO',
            'sale_prefix_document' => 'SO',
            'pos_enabled' => true,
        ]);
    }

    private function createUserForSetting(Setting $setting, string $roleName, array $permissions): User
    {
        $role = Role::firstOrCreate(['name' => $roleName]);
        $role->syncPermissions($permissions);

        $user = User::factory()->create();
        $user->assignRole($role);
        $user->settings()->attach($setting->id, ['role_id' => $role->id]);

        return $user;
    }

    /**
     * @return array{0: User, 1: Location, 2: PosSession}
     */
    private function createCashierAndOpenSession(Setting $setting, string $roleSuffix): array
    {
        $cashier = $this->createUserForSetting(
            $setting,
            $roleSuffix . ' CASHIER',
            ['pos.access', 'pos.sell', 'pos.sessions.open']
        );

        $terminal = $this->createTerminalForSetting($setting);
        $location = SalesLocationResolver::resolve((int) $terminal->setting_id);

        $session = PosSession::create([
            'setting_id' => $setting->id,
            'terminal_id' => $terminal->id,
            'cashier_user_id' => $cashier->id,
            'status' => PosSession::STATUS_OPEN,
            'opened_at' => now(),
            'opened_by' => $cashier->id,
            'opening_float_total' => 100000,
            'expected_cash_total' => 100000,
            'active_marker' => 1,
        ]);

        return [$cashier, $location, $session];
    }

    private function createTerminalForSetting(Setting $setting): PosTerminal
    {
        $sequence = $this->terminalSequence++;

        $location = Location::create([
            'name' => 'SEL-CONV LOC ' . $sequence,
            'setting_id' => $setting->id,
        ]);

        SalesLocationResolver::forget($setting->id);

        $terminal = PosTerminal::create([
            'setting_id' => $setting->id,
            'code' => 'POS-SEL-' . str_pad((string) $sequence, 2, '0', STR_PAD_LEFT),
            'name' => 'POS Sel Terminal ' . $sequence,
            'is_active' => true,
        ]);

        PosTerminalPolicy::create([
            'terminal_id' => $terminal->id,
            'require_session_open' => true,
            'require_opening_float' => true,
            'allow_total_only_float_input' => true,
            'close_variance_approval_threshold' => 0,
            'require_pickup_supervisor_approval' => true,
            'cash_threshold' => 50000,
        ]);

        return $terminal;
    }

    private function createStockedProduct(
        Setting $setting,
        Location $location,
        string $code,
        string $name,
        float $salePrice,
        int $createdBy,
        float $tier1Price = 0.0,
        float $tier2Price = 0.0
    ): Product {
        $category = Category::firstOrCreate(
            ['category_code' => 'SEL-CONV-CAT-' . $setting->id],
            [
                'category_name' => 'Sel Conv Category ' . $setting->id,
                'created_by' => $createdBy,
                'setting_id' => $setting->id,
            ]
        );

        $unit = Unit::firstOrCreate([
            'name' => 'Piece',
            'short_name' => 'PCS',
        ]);

        $product = Product::create([
            'setting_id' => $setting->id,
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'base_unit_id' => $unit->id,
            'product_name' => $name,
            'product_code' => $code,
            'barcode' => $code . '-BC',
            'product_quantity' => 1000,
            'product_cost' => 0,
            'product_price' => $salePrice,
            'product_unit' => 'PCS',
            'product_stock_alert' => 1,
            'stock_managed' => true,
            'serial_number_required' => false,
        ]);

        ProductPrice::create([
            'product_id' => $product->id,
            'setting_id' => $setting->id,
            'sale_price' => $salePrice,
            'tier_1_price' => $tier1Price,
            'tier_2_price' => $tier2Price,
        ]);

        ProductStock::create([
            'product_id' => $product->id,
            'location_id' => $location->id,
            'quantity' => 1000,
            'quantity_non_tax' => 1000,
            'quantity_tax' => 0,
            'broken_quantity_non_tax' => 0,
            'broken_quantity_tax' => 0,
            'broken_quantity' => 0,
        ]);

        return $product;
    }
}
