<?php

namespace Tests\Unit\Services\Notification;

use App\Models\Notification;
use App\Models\User;
use App\Services\Notification\StockNotificationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Currency\Entities\Currency;
use Modules\Product\Entities\Category;
use Modules\Product\Entities\Product;
use Modules\Product\Entities\ProductStock;
use Modules\Setting\Entities\Location;
use Modules\Setting\Entities\Setting;
use Modules\Setting\Entities\Unit;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class StockNotificationServiceLazyLoadTest extends TestCase
{
    use RefreshDatabase;

    private bool $originalPreventsLazyLoading;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalPreventsLazyLoading = Model::preventsLazyLoading();
        Model::preventLazyLoading(true);
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading($this->originalPreventsLazyLoading);
        parent::tearDown();
    }

    public function test_check_location_stock_handles_multi_row_collection_for_create_and_resolve_without_lazy_loading(): void
    {
        $currency = Currency::firstOrCreate(
            ['code' => 'IDR'],
            [
                'currency_name' => 'Rupiah',
                'symbol' => 'Rp',
                'thousand_separator' => '.',
                'decimal_separator' => ',',
                'exchange_rate' => 1,
            ]
        );

        $setting = Setting::create([
            'company_name' => 'Stock Notif Test Co',
            'company_email' => 'notif@test.com',
            'company_phone' => '08123456789',
            'company_address' => 'Street 1',
            'default_currency_id' => $currency->id,
            'default_currency_position' => 'prefix',
            'notification_email' => 'notif@test.com',
            'footer_text' => 'Footer',
        ]);

        $user = User::factory()->create(['is_active' => 1]);
        $role = \Spatie\Permission\Models\Role::findOrCreate('Super Admin', 'web');
        Permission::findOrCreate('notifications.lowStock', 'web');
        $role->givePermissionTo('notifications.lowStock');
        $user->assignRole($role);
        $this->actingAs($user);
        session(['setting_id' => $setting->id]);

        $location = Location::create([
            'name' => 'Main Warehouse',
            'setting_id' => $setting->id,
        ]);

        $unit = Unit::create([
            'name' => 'PCS',
            'short_name' => 'PCS',
            'operator' => '*',
            'operation_value' => 1,
        ]);

        $category = Category::create([
            'category_code' => 'CAT-SN',
            'category_name' => 'Category SN',
            'setting_id' => $setting->id,
            'created_by' => $user->id,
        ]);

        $productA = Product::create([
            'setting_id' => $setting->id,
            'category_id' => $category->id,
            'product_name' => 'Product A',
            'product_code' => 'PRD-SN-A',
            'product_quantity' => 5,
            'product_cost' => 1000,
            'product_price' => 2000,
            'product_unit' => 'PCS',
            'product_stock_alert' => 5,
            'unit_id' => $unit->id,
            'base_unit_id' => $unit->id,
            'stock_managed' => true,
        ]);

        $productB = Product::create([
            'setting_id' => $setting->id,
            'category_id' => $category->id,
            'product_name' => 'Product B',
            'product_code' => 'PRD-SN-B',
            'product_quantity' => 10,
            'product_cost' => 1000,
            'product_price' => 2000,
            'product_unit' => 'PCS',
            'product_stock_alert' => 5,
            'unit_id' => $unit->id,
            'base_unit_id' => $unit->id,
            'stock_managed' => true,
        ]);

        $stockA = ProductStock::create([
            'product_id' => $productA->id,
            'location_id' => $location->id,
            'quantity' => 5,
            'quantity_tax' => 0,
            'quantity_non_tax' => 5,
            'broken_quantity' => 0,
            'broken_quantity_tax' => 0,
            'broken_quantity_non_tax' => 0,
        ]);

        $stockB = ProductStock::create([
            'product_id' => $productB->id,
            'location_id' => $location->id,
            'quantity' => 10,
            'quantity_tax' => 0,
            'quantity_non_tax' => 10,
            'broken_quantity' => 0,
            'broken_quantity_tax' => 0,
            'broken_quantity_non_tax' => 0,
        ]);

        // Fetch as a 2-row collection with NO eager loads so Laravel enables lazy-load prevention
        $collection = ProductStock::whereIn('id', [$stockA->id, $stockB->id])->get()->keyBy('id');
        $service = app(StockNotificationService::class);

        // 1. Create path: drops from 6 (above alert 5) to 5 (at alert)
        $service->checkLocationStock($collection->get($stockA->id), 6.0, 5.0);

        $this->assertDatabaseHas('notifications', [
            'category' => 'stock',
            'type' => 'location_low_stock',
            'source_type' => ProductStock::class,
            'source_id' => $stockA->id,
            'resolved_at' => null,
        ]);

        // 2. Resolve path (fresh 2-row collection without eager loads): rises from 5 to 10
        $freshCollection = ProductStock::whereIn('id', [$stockA->id, $stockB->id])->get()->keyBy('id');
        $service->checkLocationStock($freshCollection->get($stockA->id), 5.0, 10.0);

        $this->assertSame(
            0,
            Notification::where('source_type', ProductStock::class)
                ->where('source_id', $stockA->id)
                ->whereNull('resolved_at')
                ->count()
        );
    }
}
