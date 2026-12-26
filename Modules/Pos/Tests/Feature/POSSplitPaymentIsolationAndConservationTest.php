<?php

namespace Modules\Pos\Tests\Feature;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Currency\Entities\Currency;
use Modules\People\Entities\Customer;
use Modules\Pos\Entities\PosCheckout;
use Modules\Pos\Entities\PosCheckoutPayment;
use Modules\Pos\Entities\PosCheckoutPaymentAllocation;
use Modules\Pos\Entities\PosTerminal;
use Modules\Pos\Entities\PosTerminalPolicy;
use Modules\Pos\Entities\PosTransaction;
use Modules\Pos\Services\Adapters\InlinePosCheckoutPostingAdapter;
use Modules\Pos\Services\Adapters\SplitPosCheckoutPostingAdapter;
use Modules\Pos\Services\Exceptions\PosCheckoutPostingException;
use Modules\Pos\Services\PosCheckoutGroupCustomerResolverService;
use Modules\Pos\Services\PosCheckoutOwnershipPriorityAllocationService;
use Modules\Pos\Services\PosCheckoutPaymentSplitService;
use Modules\Pos\Services\PosCheckoutSplitPlannerService;
use Modules\Pos\Services\PosSessionLifecycleService;
use Modules\Pos\Services\PosSettlementProjectionService;
use Modules\Product\Entities\Category;
use Modules\Product\Entities\Product;
use Modules\Product\Entities\ProductBundle;
use Modules\Product\Entities\ProductBundleItem;
use Modules\Product\Entities\ProductPrice;
use Modules\Product\Entities\ProductStock;
use Modules\Purchase\Entities\PaymentTerm;
use Modules\Sale\Entities\Dispatch;
use Modules\Sale\Entities\Sale;
use Modules\Sale\Entities\SalePayment;
use Modules\Setting\Entities\Location;
use Modules\Setting\Entities\PaymentMethod;
use Modules\Setting\Entities\Setting;
use Modules\Setting\Entities\SettingSaleLocation;
use Modules\Setting\Entities\Tax;
use Modules\Setting\Entities\Unit;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class POSSplitPaymentIsolationAndConservationTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        config(['pos.checkout.split_posting.enabled' => true]);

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
            'pos.checkout.payment',
            'pos.checkout.debt',
            'pos.checkout.debt.request',
            'pos.supervisor.approval',
        ] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
    }

    public function test_full_payment_multi_method_split_with_free_owner_and_cash_change_conserves_applied_allocations(): void
    {
        $ctx = $this->createTwoOwnerContext();

        // Owner A item: Rp100,000; Owner B free accessory: Rp0
        $pA = $this->createOwnerProduct($ctx, 100000, true, 1, 0);
        $pB = $this->createOwnerProduct($ctx, 0, false, 0, 1);

        $this->addCartLine($ctx['cashier'], $ctx['settingA'], $pA->id, 1);
        $this->addCartLine($ctx['cashier'], $ctx['settingA'], $pB->id, 1);
        $this->selectCustomer($ctx['cashier'], $ctx['settingA'], $ctx['customer']);

        // Mixed payment: QRIS Rp40,000 + Cash Rp80,000 = Rp120,000 tender, Rp20,000 change -> Rp100,000 applied
        $response = $this->finalize($ctx['cashier'], $ctx['settingA'], [
            'idempotency_key' => 'SPLIT-CHANGE-001',
            'payments' => [
                [
                    'payment_method_id' => $ctx['methods']['qris']->id,
                    'amount_paid' => 40000,
                    'reference' => 'QR-REF-1',
                ],
                [
                    'payment_method_id' => $ctx['methods']['cash']->id,
                    'amount_paid' => 80000,
                ],
            ],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('paid_total', 120000.0)
            ->assertJsonPath('change_total', 20000.0);

        $checkout = PosCheckout::query()->findOrFail((int) $response->json('pos_checkout_id'));
        $splitGroups = $response->json('split_groups');
        $this->assertCount(2, $splitGroups);

        $saleA = Sale::query()->with('salePayments')->where('setting_id', $ctx['settingA']->id)->firstOrFail();
        $saleB = Sale::query()->with('salePayments')->where('setting_id', $ctx['settingB']->id)->firstOrFail();

        // Owner A receives QRIS 40k + Cash 60k (tender 80k - change 20k) = 100k
        $this->assertCount(2, $saleA->salePayments);
        $this->assertEquals(100000.0, round((float) $saleA->salePayments->sum('amount'), 2));
        $this->assertSame('PAID', strtoupper((string) $saleA->payment_status));

        // Owner B (zero total) receives NO SalePayment and is PAID
        $this->assertCount(0, $saleB->salePayments);
        $this->assertEquals(0.0, (float) $saleB->paid_amount);
        $this->assertEquals(0.0, (float) $saleB->due_amount);
        $this->assertSame('PAID', strtoupper((string) $saleB->payment_status));

        // Authoritative PosCheckoutPaymentAllocation rows sum to applied Rp100,000 (10,000,000 minor units)
        $allocations = PosCheckoutPaymentAllocation::query()->where('pos_checkout_id', $checkout->id)->get();
        $this->assertSame(10000000, (int) $allocations->sum('allocated_amount_minor_units'));

        // Original tender preserved separately on PosCheckoutPayment
        $checkoutPayments = PosCheckoutPayment::query()->where('pos_checkout_id', $checkout->id)->get();
        $this->assertSame(12000000, (int) $checkoutPayments->sum('amount_minor_units'));

        // Idempotent replay creates no additional payments or allocations
        $replay = $this->finalize($ctx['cashier'], $ctx['settingA'], [
            'idempotency_key' => 'SPLIT-CHANGE-001',
            'payments' => [
                [
                    'payment_method_id' => $ctx['methods']['qris']->id,
                    'amount_paid' => 40000,
                    'reference' => 'QR-REF-1',
                ],
                [
                    'payment_method_id' => $ctx['methods']['cash']->id,
                    'amount_paid' => 80000,
                ],
            ],
        ]);
        $replay->assertStatus(200)->assertJsonPath('idempotent_replay', true);
        $this->assertSame(2, SalePayment::query()->count());
        $this->assertSame($allocations->count(), PosCheckoutPaymentAllocation::query()->where('pos_checkout_id', $checkout->id)->count());
    }

    public function test_positive_total_owner_receiving_zero_allocation_remains_unpaid_with_no_payments(): void
    {
        $ctx = $this->createTwoOwnerContext();

        // Owner A: Rp1,000,000; Owner B: Rp100 (positive total, but Rp1 DP allocates 100% to Owner A by rounding)
        $pA = $this->createOwnerProduct($ctx, 1000000, true, 1, 0);
        $pB = $this->createOwnerProduct($ctx, 100, false, 0, 1);

        $this->addCartLine($ctx['cashier'], $ctx['settingA'], $pA->id, 1);
        $this->addCartLine($ctx['cashier'], $ctx['settingA'], $pB->id, 1);
        $this->selectCustomer($ctx['cashier'], $ctx['settingA'], $ctx['customer']);

        $term = PaymentTerm::query()->create(['name' => 'Net 30 Zero Alloc Pos', 'longevity' => 30]);

        $response = $this->finalize($ctx['cashier'], $ctx['settingA'], [
            'idempotency_key' => 'SPLIT-POS-ZERO-ALLOC-001',
            'is_debt' => true,
            'payment_term_id' => $term->id,
            'payments' => [
                [
                    'payment_method_id' => $ctx['methods']['cash']->id,
                    'amount_paid' => 10,
                ],
            ],
        ]);

        $response->assertStatus(201);

        $saleA = Sale::query()->with('salePayments')->where('setting_id', $ctx['settingA']->id)->firstOrFail();
        $saleB = Sale::query()->with('salePayments')->where('setting_id', $ctx['settingB']->id)->firstOrFail();

        $this->assertCount(1, $saleA->salePayments);
        $this->assertEquals(10.0, round((float) $saleA->paid_amount, 2));
        $this->assertSame('PARTIAL', strtoupper((string) $saleA->payment_status));

        // Positive-total Owner B received Rp0 allocation: 0 payments, UNPAID, full due
        $this->assertCount(0, $saleB->salePayments);
        $this->assertEquals(100.0, round((float) $saleB->total_amount, 2));
        $this->assertEquals(0.0, round((float) $saleB->paid_amount, 2));
        $this->assertEquals(100.0, round((float) $saleB->due_amount, 2));
        $this->assertSame('UNPAID', strtoupper((string) $saleB->payment_status));
    }

    public function test_legacy_single_payment_debt_with_free_accessory_and_zero_dp_behaves_correctly(): void
    {
        $ctx = $this->createTwoOwnerContext();
        $pA = $this->createOwnerProduct($ctx, 500000, true, 2, 0);
        $pB = $this->createOwnerProduct($ctx, 0, false, 0, 2);
        $term = PaymentTerm::query()->create(['name' => 'Net 30 Legacy', 'longevity' => 30]);

        // Case 1: Legacy single-payment partial DP
        $this->addCartLine($ctx['cashier'], $ctx['settingA'], $pA->id, 1);
        $this->addCartLine($ctx['cashier'], $ctx['settingA'], $pB->id, 1);
        $this->selectCustomer($ctx['cashier'], $ctx['settingA'], $ctx['customer']);

        $res1 = $this->finalize($ctx['cashier'], $ctx['settingA'], [
            'idempotency_key' => 'SPLIT-LEGACY-DP-001',
            'is_debt' => true,
            'payment_term_id' => $term->id,
            'payment' => [
                'payment_method_id' => $ctx['methods']['cash']->id,
                'amount_paid' => 100000,
            ],
        ]);
        $res1->assertStatus(201);

        $saleIds1 = array_column($res1->json('split_groups'), 'sale_id');
        $sales1 = Sale::query()->with('salePayments')->whereIn('id', $saleIds1)->get();
        $freeSale1 = $sales1->first(fn (Sale $s): bool => (float) $s->total_amount === 0.0);
        $mainSale1 = $sales1->first(fn (Sale $s): bool => (float) $s->total_amount === 500000.0);

        $this->assertCount(0, $freeSale1->salePayments);
        $this->assertSame('PAID', strtoupper((string) $freeSale1->payment_status));
        $this->assertCount(1, $mainSale1->salePayments);
        $this->assertEquals(100000.0, round((float) $mainSale1->paid_amount, 2));
        $this->assertSame('PARTIAL', strtoupper((string) $mainSale1->payment_status));

        // Case 2: Zero DP with free accessory
        $this->addCartLine($ctx['cashier'], $ctx['settingA'], $pA->id, 1);
        $this->addCartLine($ctx['cashier'], $ctx['settingA'], $pB->id, 1);
        $this->selectCustomer($ctx['cashier'], $ctx['settingA'], $ctx['customer']);

        $res2 = $this->finalize($ctx['cashier'], $ctx['settingA'], [
            'idempotency_key' => 'SPLIT-LEGACY-DP-002',
            'is_debt' => true,
            'payment_term_id' => $term->id,
            'payment' => [
                'payment_method_id' => $ctx['methods']['cash']->id,
                'amount_paid' => 0,
            ],
        ]);
        $res2->assertStatus(201);

        $saleIds2 = array_column($res2->json('split_groups'), 'sale_id');
        $sales2 = Sale::query()->with('salePayments')->whereIn('id', $saleIds2)->get();
        $freeSale2 = $sales2->first(fn (Sale $s): bool => (float) $s->total_amount === 0.0);
        $mainSale2 = $sales2->first(fn (Sale $s): bool => (float) $s->total_amount === 500000.0);

        $this->assertCount(0, $freeSale2->salePayments);
        $this->assertSame('PAID', strtoupper((string) $freeSale2->payment_status));
        $this->assertCount(0, $mainSale2->salePayments);
        $this->assertSame('UNPAID', strtoupper((string) $mainSale2->payment_status));
    }

    public function test_payment_conservation_mismatch_rolls_back_all_sale_payment_dispatch_and_stock_changes(): void
    {
        $ctx = $this->createTwoOwnerContext();
        $pA = $this->createOwnerProduct($ctx, 200000, true, 5, 0);
        $pB = $this->createOwnerProduct($ctx, 0, false, 0, 5);

        // Bind a corrupted inline adapter that creates an extra spurious SalePayment on the second group
        $realInline = app(InlinePosCheckoutPostingAdapter::class);
        $corruptInline = new class($realInline) extends InlinePosCheckoutPostingAdapter {
            public function __construct(private readonly InlinePosCheckoutPostingAdapter $inner) {}

            public function post(array $context): array
            {
                $result = $this->inner->post($context);
                if ((float) ($context['cart_snapshot']['totals']['grand_total'] ?? 0) === 0.0) {
                    // Simulate leaked inherited payment creation on zero-total Sale
                    SalePayment::query()->create([
                        'sale_id' => $result['sale_id'],
                        'amount' => 50000,
                        'date' => now()->toDateString(),
                        'reference' => 'CORRUPT',
                        'payment_method' => 'CASH',
                    ]);
                }

                return $result;
            }
        };

        $this->app->bind(SplitPosCheckoutPostingAdapter::class, fn ($app) => new SplitPosCheckoutPostingAdapter(
            $corruptInline,
            $app->make(PosCheckoutSplitPlannerService::class),
            $app->make(PosCheckoutPaymentSplitService::class),
            $app->make(PosCheckoutGroupCustomerResolverService::class),
            $app->make(PosCheckoutOwnershipPriorityAllocationService::class),
        ));
        $this->app->bind(
            \Modules\Pos\Services\Contracts\PosCheckoutPostingAdapter::class,
            SplitPosCheckoutPostingAdapter::class
        );

        $this->addCartLine($ctx['cashier'], $ctx['settingA'], $pA->id, 1);
        $this->addCartLine($ctx['cashier'], $ctx['settingA'], $pB->id, 1);
        $this->selectCustomer($ctx['cashier'], $ctx['settingA'], $ctx['customer']);

        $stockABefore = (int) ProductStock::query()->where('product_id', $pA->id)->where('location_id', $ctx['locA']->id)->value('quantity');
        $stockBBefore = (int) ProductStock::query()->where('product_id', $pB->id)->where('location_id', $ctx['locB']->id)->value('quantity');

        $response = $this->finalize($ctx['cashier'], $ctx['settingA'], [
            'idempotency_key' => 'SPLIT-ROLLBACK-001',
            'payments' => [
                [
                    'payment_method_id' => $ctx['methods']['cash']->id,
                    'amount_paid' => 200000,
                ],
            ],
        ]);

        // Conservation mismatch must fail and roll back everything atomically
        $response->assertStatus(500);
        $this->assertSame(0, Sale::query()->count());
        $this->assertSame(0, SalePayment::query()->count());
        $this->assertSame(0, Dispatch::query()->count());
        $this->assertSame(0, PosCheckoutPaymentAllocation::query()->count());
        $this->assertSame($stockABefore, (int) ProductStock::query()->where('product_id', $pA->id)->where('location_id', $ctx['locA']->id)->value('quantity'));
        $this->assertSame($stockBBefore, (int) ProductStock::query()->where('product_id', $pB->id)->where('location_id', $ctx['locB']->id)->value('quantity'));

        $failedCheckout = PosCheckout::query()->where('idempotency_key', strtolower('SPLIT-ROLLBACK-001'))->first();
        $this->assertNotNull($failedCheckout);
        $this->assertSame(PosCheckout::STATUS_FAILED, $failedCheckout->status);
        $this->assertSame('POSTING_RECONCILIATION_MISMATCH', $failedCheckout->failure_code);
    }

    public function test_bundle_with_zero_allocation_component_owner_creates_no_payment_for_zero_group(): void
    {
        $ctx = $this->createTwoOwnerContext();

        $parent = $this->createOwnerProduct($ctx, 100000, true, 5, 0);
        $compB = $this->createOwnerProduct($ctx, 0, false, 0, 5);

        $bundle = ProductBundle::query()->create([
            'parent_product_id' => $parent->id,
            'setting_id' => $ctx['settingA']->id,
            'name' => 'Promo Bundle Zero Comp',
            'bundle_sale_price' => 100000,
            'price' => 0,
        ]);
        ProductBundleItem::query()->create([
            'bundle_id' => $bundle->id,
            'product_id' => $compB->id,
            'quantity' => 1,
            'informational_item_price' => 0,
        ]);

        $this->addCartLine($ctx['cashier'], $ctx['settingA'], $parent->id, 1, $bundle->id);
        $this->selectCustomer($ctx['cashier'], $ctx['settingA'], $ctx['customer']);

        $response = $this->finalize($ctx['cashier'], $ctx['settingA'], [
            'idempotency_key' => 'SPLIT-BUNDLE-ZERO-001',
            'payments' => [
                [
                    'payment_method_id' => $ctx['methods']['cash']->id,
                    'amount_paid' => 100000,
                ],
            ],
        ]);

        $response->assertStatus(201);
        $sales = Sale::query()->with('salePayments')->get();
        $this->assertCount(2, $sales);

        $saleA = $sales->firstWhere('setting_id', $ctx['settingA']->id);
        $saleB = $sales->firstWhere('setting_id', $ctx['settingB']->id);

        $this->assertEquals(100000.0, round((float) $saleA->total_amount, 2));
        $this->assertCount(1, $saleA->salePayments);
        $this->assertEquals(100000.0, round((float) $saleA->salePayments->first()->amount, 2));

        $this->assertEquals(0.0, round((float) $saleB->total_amount, 2));
        $this->assertCount(0, $saleB->salePayments);
        $this->assertSame('PAID', strtoupper((string) $saleB->payment_status));
    }

    private function createTwoOwnerContext(): array
    {
        $seq = $this->sequence++;
        $settingA = Setting::query()->create([
            'company_name' => "Owner A {$seq}",
            'company_email' => "ownera{$seq}@example.com",
            'company_phone' => '0811111111',
            'default_currency_id' => 1,
            'default_currency_position' => 'prefix',
            'notification_email' => "ownera{$seq}@example.com",
            'company_address' => 'Address A',
            'footer_text' => 'Footer A',
            'document_prefix' => 'OWA',
            'sale_prefix_document' => 'SL',
            'pos_enabled' => true,
            'is_pkp' => false,
        ]);
        $settingB = Setting::query()->create([
            'company_name' => "Owner B {$seq}",
            'company_email' => "ownerb{$seq}@example.com",
            'company_phone' => '0822222222',
            'default_currency_id' => 1,
            'default_currency_position' => 'prefix',
            'notification_email' => "ownerb{$seq}@example.com",
            'company_address' => 'Address B',
            'footer_text' => 'Footer B',
            'document_prefix' => 'OWB',
            'sale_prefix_document' => 'SL',
            'pos_enabled' => true,
            'is_pkp' => false,
        ]);

        $locA = Location::query()->create([
            'name' => "Loc A {$seq}",
            'setting_id' => $settingA->id,
        ]);
        $locB = Location::query()->create([
            'name' => "Loc B {$seq}",
            'setting_id' => $settingB->id,
        ]);

        SettingSaleLocation::query()->create([
            'setting_id' => $settingA->id,
            'location_id' => $locA->id,
            'is_enabled' => true,
            'position' => 1,
        ]);
        SettingSaleLocation::query()->create([
            'setting_id' => $settingA->id,
            'location_id' => $locB->id,
            'is_enabled' => true,
            'position' => 2,
        ]);

        $customer = Customer::query()->create([
            'customer_name' => "Customer {$seq}",
            'customer_email' => "cust{$seq}@example.com",
            'customer_phone' => '0899999999',
            'city' => 'Jakarta',
            'country' => 'ID',
            'address' => 'Jl Test',
            'is_active' => true,
            'setting_id' => $settingA->id,
        ]);
        $settingA->update(['pos_walk_in_customer_id' => $customer->id]);
        $settingB->update(['pos_walk_in_customer_id' => $customer->id]);

        $role = Role::findOrCreate("pos-split-cashier-{$seq}", 'web');
        $role->syncPermissions([
            'pos.access',
            'pos.sell',
            'pos.sessions.open',
            'pos.checkout.payment',
            'pos.checkout.debt',
        ]);
        $cashier = User::factory()->create([
            'name' => "Cashier {$seq}",
            'email' => "cashier{$seq}@example.com",
            'is_active' => 1,
        ]);
        $cashier->assignRole($role);
        $cashier->settings()->attach([
            $settingA->id => ['role_id' => $role->id],
            $settingB->id => ['role_id' => $role->id],
        ]);

        $terminal = PosTerminal::query()->create([
            'setting_id' => $settingA->id,
            'name' => "Term {$seq}",
            'code' => "TRM{$seq}",
            'is_active' => true,
        ]);
        PosTerminalPolicy::query()->create([
            'terminal_id' => $terminal->id,
            'require_session_open' => true,
            'require_opening_float' => false,
            'allow_total_only_float_input' => true,
            'close_variance_approval_threshold' => 0,
        ]);

        $cashCoaId = \Illuminate\Support\Facades\DB::table('chart_of_accounts')->insertGetId([
            'name' => "COA CASH {$seq}",
            'account_number' => "COA-CASH-{$seq}",
            'category' => 'Kas & Bank',
            'setting_id' => $settingA->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $qrisCoaId = \Illuminate\Support\Facades\DB::table('chart_of_accounts')->insertGetId([
            'name' => "COA QRIS {$seq}",
            'account_number' => "COA-QRIS-{$seq}",
            'category' => 'Kas & Bank',
            'setting_id' => $settingA->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $cash = PaymentMethod::query()->create([
            'name' => "CASH {$seq}",
            'coa_id' => $cashCoaId,
            'is_cash' => true,
            'requires_reference' => false,
        ]);
        $qris = PaymentMethod::query()->create([
            'name' => "QRIS {$seq}",
            'coa_id' => $qrisCoaId,
            'is_cash' => false,
            'requires_reference' => true,
        ]);

        foreach ([$cash, $qris] as $pm) {
            \Illuminate\Support\Facades\DB::table('setting_pos_payment_methods')->updateOrInsert(
                ['setting_id' => $settingA->id, 'payment_method_id' => $pm->id],
                ['is_enabled' => true, 'created_at' => now(), 'updated_at' => now()]
            );
        }

        $session = app(PosSessionLifecycleService::class)->openSession(
            settingId: $settingA->id,
            terminalId: $terminal->id,
            cashierUserId: $cashier->id,
            openingFloatTotal: 100000,
            openingDenominations: ['100000' => 1]
        );

        $category = Category::query()->create([
            'category_code' => "CAT{$seq}",
            'category_name' => "Cat {$seq}",
            'created_by' => $cashier->id,
            'setting_id' => $settingA->id,
        ]);
        $unit = Unit::query()->create([
            'name' => "Pcs {$seq}",
            'short_name' => "pcs{$seq}",
            'operator' => '*',
            'operation_value' => 1,
        ]);

        return [
            'settingA' => $settingA,
            'settingB' => $settingB,
            'locA' => $locA,
            'locB' => $locB,
            'customer' => $customer,
            'cashier' => $cashier,
            'terminal' => $terminal,
            'session' => $session,
            'methods' => ['cash' => $cash, 'qris' => $qris],
            'category' => $category,
            'unit' => $unit,
        ];
    }

    private function createOwnerProduct(array $ctx, float $price, bool $ownerA, int $qtyA, int $qtyB): Product
    {
        $seq = $this->sequence++;
        $product = Product::query()->create([
            'setting_id' => $ctx['settingA']->id,
            'category_id' => $ctx['category']->id,
            'unit_id' => $ctx['unit']->id,
            'base_unit_id' => $ctx['unit']->id,
            'product_name' => "Prod {$seq}",
            'product_code' => "PRD-{$seq}",
            'barcode' => "BAR-{$seq}",
            'product_quantity' => $qtyA + $qtyB,
            'product_cost' => 1000,
            'product_price' => $price,
            'product_unit' => $ctx['unit']->short_name,
            'product_stock_alert' => 0,
            'is_active' => true,
            'stock_managed' => true,
        ]);
        ProductPrice::query()->updateOrCreate(
            ['product_id' => $product->id, 'setting_id' => $ctx['settingA']->id],
            ['sale_price' => $price, 'last_purchase_price' => 1000, 'average_purchase_price' => 1000]
        );
        if ($qtyA > 0) {
            ProductStock::query()->create([
                'product_id' => $product->id,
                'location_id' => $ctx['locA']->id,
                'quantity' => $qtyA,
                'quantity_tax' => 0,
                'quantity_non_tax' => $qtyA,
                'broken_quantity' => 0,
                'broken_quantity_tax' => 0,
                'broken_quantity_non_tax' => 0,
            ]);
        }
        if ($qtyB > 0) {
            ProductStock::query()->create([
                'product_id' => $product->id,
                'location_id' => $ctx['locB']->id,
                'quantity' => $qtyB,
                'quantity_tax' => 0,
                'quantity_non_tax' => $qtyB,
                'broken_quantity' => 0,
                'broken_quantity_tax' => 0,
                'broken_quantity_non_tax' => 0,
            ]);
        }

        return $product;
    }

    private function addCartLine(User $cashier, Setting $setting, int $productId, int $qty, ?int $bundleId = null): void
    {
        $payload = [
            'product_id' => $productId,
            'qty' => $qty,
        ];
        if ($bundleId !== null) {
            $payload['bundle_id'] = $bundleId;
        }

        $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.cart.lines.store'), $payload)
            ->assertOk();
    }

    private function selectCustomer(User $cashier, Setting $setting, Customer $customer): void
    {
        $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->patchJson(route('pos.sell.cart.customer.update'), [
                'customer_id' => $customer->id,
            ])
            ->assertOk();
    }

    private function finalize(User $cashier, Setting $setting, array $payload)
    {
        return $this->actingAs($cashier)
            ->withSession(['setting_id' => $setting->id])
            ->postJson(route('pos.sell.checkout.finalize'), $payload);
    }
}
