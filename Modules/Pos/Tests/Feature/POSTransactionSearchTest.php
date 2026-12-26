<?php

namespace Modules\Pos\Tests\Feature;

use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\People\Entities\Customer;
use Modules\Pos\Entities\PosCheckout;
use Modules\Pos\Entities\PosSession;
use Modules\Pos\Entities\PosTerminal;
use Modules\Pos\Entities\PosTransaction;
use Modules\Pos\Entities\PosTransactionLine;
use Modules\Pos\Entities\PosTransactionLineSerial;
use Modules\Pos\Tests\Feature\Support\PosTransactionFeatureTestCase;
use Modules\Product\Entities\Category;
use Modules\Product\Entities\Product;
use Modules\Product\Entities\ProductSerialNumber;
use Modules\Product\Entities\ProductUnitConversion;
use Modules\Setting\Entities\Location;
use Modules\Setting\Entities\Setting;
use Modules\Setting\Entities\Unit;

class POSTransactionSearchTest extends PosTransactionFeatureTestCase
{
    private int $customerSeq = 1;

    public function test_receipt_keyword_search_supports_each_historical_checkout_link_independently(): void
    {
        $setting = $this->createSetting('BIZ POS RECEIPT LINKS');
        [$terminal] = $this->createTerminalWithLocation($setting);
        $user = $this->createUserForSetting($setting, 'POS RECEIPT LINKS USER', ['pos.access', 'pos.transactions.view']);
        $session = $this->openSession($setting, $terminal, $user);

        $headerLinked = $this->createTransaction($setting, $session, $user->id);
        $headerCheckout = $this->attachCheckoutReceipt($setting, $session, $terminal, $user->id, $headerLinked, 'LEGACY-RECEIPT-HEADER');
        $headerCheckout->update(['pos_transaction_id' => null]);

        $reverseLinked = $this->createTransaction($setting, $session, $user->id);
        $this->attachCheckoutReceipt($setting, $session, $terminal, $user->id, $reverseLinked, 'LEGACY-RECEIPT-REVERSE');
        $reverseLinked->update(['completed_checkout_id' => null]);

        $this->actingAsInSetting($user, $setting);
        $response = $this->getJson(route('pos.transactions.data', ['q' => 'LEGACY-RECEIPT', 'date_mode' => 'all']));
        $response->assertOk()->assertJsonPath('pagination.total', 2);
        $this->assertEqualsCanonicalizing(
            [$headerLinked->id, $reverseLinked->id],
            collect($response->json('data'))->pluck('id')->all()
        );
    }

    public function test_mysql_bundle_product_search_materializes_catalog_matches_before_json_membership(): void
    {
        // Compile the production dialect without opening a development database connection.
        $connection = new MySqlConnection(null, 'pos_query_regression', '', ['driver' => 'mysql']);
        $query = $connection->query()->from('pos_transaction_lines');
        app(\Modules\Pos\Services\PosTransactionJsonPredicateHelper::class)->orWhereBundleComponentProductMatches(
            $query,
            'pos_transaction_lines.line_meta',
            "LOWER(bp.product_name) LIKE ? ESCAPE '!' OR LOWER(bp.product_code) LIKE ? ESCAPE '!'",
            ['%samsung%', '%samsung%']
        );

        $sql = preg_replace('/\s+/', ' ', $query->toSql());
        $this->assertStringContainsString("JSON_LENGTH(JSON_EXTRACT(pos_transaction_lines.line_meta, '$.bundle_items')) > 0", $sql);
        $this->assertStringContainsString('FROM ( SELECT bp.id FROM products AS bp WHERE (', $sql);
        $this->assertStringContainsString('LIMIT 18446744073709551615 ) AS matching_bundle_products', $sql);
        $this->assertStringContainsString('CAST(matching_bundle_products.id AS CHAR)', $sql);
        $this->assertSame(['%samsung%', '%samsung%'], $query->getBindings());
    }

    private function createCustomer(Setting $setting, string $name, ?string $contact = null): Customer
    {
        $seq = $this->customerSeq++;

        return Customer::create([
            'setting_id' => $setting->id,
            'customer_name' => $name,
            'contact_name' => $contact ?? $name,
            'customer_phone' => '0812' . str_pad((string) $seq, 7, '0', STR_PAD_LEFT),
            'customer_email' => 'cust' . $seq . '@example.com',
            'address' => 'Jl. Test',
        ]);
    }

    private function createCategory(Setting $setting, int $userId, string $code, string $name, ?int $parentId = null): Category
    {
        return Category::create([
            'setting_id' => $setting->id,
            'category_code' => $code,
            'category_name' => $name,
            'parent_id' => $parentId,
            'created_by' => $userId,
        ]);
    }

    private function createProductInCategory(
        Setting $setting,
        Location $location,
        Category $category,
        array $overrides = []
    ): Product {
        $product = $this->createStockedProduct($setting, $location, $overrides);
        $product->update([
            'category_id' => $category->id,
            'barcode' => $overrides['barcode'] ?? $product->barcode,
        ]);

        return $product->fresh();
    }

    private function createTransaction(
        Setting $setting,
        PosSession $session,
        int $userId,
        array $attributes = []
    ): PosTransaction {
        return PosTransaction::create(array_merge([
            'setting_id' => $setting->id,
            'code' => 'DOC-TXN-' . strtoupper(substr(md5((string) microtime(true) . random_int(1, 9999)), 0, 8)),
            'status' => PosTransaction::STATUS_COMPLETED,
            'created_by' => $userId,
            'owner_user_id' => $userId,
            'last_saved_by' => $userId,
            'source_pos_session_id' => $session->id,
            'snapshot_totals' => ['grand_total' => 100000],
        ], $attributes));
    }

    private function addLine(PosTransaction $txn, ?Product $product, array $overrides = []): PosTransactionLine
    {
        return PosTransactionLine::create(array_merge([
            'pos_transaction_id' => $txn->id,
            'line_no' => $txn->lines()->count() + 1,
            'product_id' => $product?->id,
            'product_name_snapshot' => $product?->product_name ?? 'Legacy Item',
            'product_code_snapshot' => $product?->product_code ?? 'LEG-01',
            'qty' => 1,
            'unit_price' => 10000,
            'line_discount_type' => 'fixed',
            'line_discount_value' => 0,
            'line_meta' => null,
        ], $overrides));
    }

    private function attachCheckoutReceipt(
        Setting $setting,
        PosSession $session,
        PosTerminal $terminal,
        int $userId,
        PosTransaction $txn,
        string $receiptNumber
    ): PosCheckout {
        $checkout = PosCheckout::create([
            'setting_id' => $setting->id,
            'pos_transaction_id' => $txn->id,
            'pos_session_id' => $session->id,
            'terminal_id' => $terminal->id,
            'cashier_user_id' => $userId,
            'customer_id' => $txn->customer_id,
            'status' => PosCheckout::STATUS_POSTED,
            'idempotency_key' => 'idem-' . $txn->id . '-' . uniqid(),
            'payload_hash' => hash('sha256', 'payload-' . $txn->id),
            'receipt_number' => $receiptNumber,
            'subtotal' => 100000,
            'grand_total' => 100000,
            'paid_total' => 100000,
        ]);
        $txn->update(['completed_checkout_id' => $checkout->id]);

        return $checkout;
    }

    public function test_keyword_search_supports_cross_field_tokens_partial_identifiers_renamed_products_and_literal_wildcards(): void
    {
        $setting = $this->createSetting('BIZ POS SEARCH KW');
        [$terminal, $location] = $this->createTerminalWithLocation($setting);
        $user = $this->createUserForSetting($setting, 'POS SEARCH KW USER', ['pos.access', 'pos.transactions.view']);
        $session = $this->openSession($setting, $terminal, $user);

        $budi = $this->createCustomer($setting, 'Budi Santoso');
        $siti = $this->createCustomer($setting, 'Siti Rahma');

        $drill = $this->createStockedProduct($setting, $location, [
            'product_code' => 'PRD-DRILL-1',
            'product_name' => 'Cordless Drill Pro',
            'barcode' => 'BC-ONLY-999111',
        ]);
        $paint = $this->createStockedProduct($setting, $location, [
            'product_code' => 'PRD-PAINT-1',
            'product_name' => 'Wall Paint 50%_Eco',
        ]);

        // Txn 1: Budi + Drill + Paint + receipt number
        $txnBudi = $this->createTransaction($setting, $session, $user->id, [
            'code' => 'DOC-TXN-2026-01-0042',
            'customer_id' => $budi->id,
            'note' => 'Catatan khusus rahasia',
        ]);
        $this->attachCheckoutReceipt($setting, $session, $terminal, $user->id, $txnBudi, 'RCP-2026-8899');
        $drillLine = $this->addLine($txnBudi, $drill, [
            'product_name_snapshot' => 'Old Hammer Drill',
            'product_code_snapshot' => 'OLD-DRL-01',
            'line_meta' => ['barcode' => 'CAPTURED-BC-777'],
        ]);
        PosTransactionLineSerial::create([
            'pos_transaction_line_id' => $drillLine->id,
            'serial_number' => 'SN-SECRET-888',
        ]);
        $this->addLine($txnBudi, $paint);

        // Rename drill after transaction was saved
        $drill->update([
            'product_name' => 'Brushless Drill Max',
            'product_code' => 'NEW-DRL-99',
        ]);

        // Txn 2: Siti + Drill only (missing Paint and Budi)
        $txnSiti = $this->createTransaction($setting, $session, $user->id, [
            'code' => 'DOC-TXN-2026-01-0099',
            'customer_id' => $siti->id,
        ]);
        $this->addLine($txnSiti, $drill);

        $this->actingAsInSetting($user, $setting);

        // Cross-field, cross-item, out-of-order, case-insensitive tokens
        $res = $this->getJson(route('pos.transactions.data', ['q' => 'PAINT  budi   drill', 'date_mode' => 'all']));
        $res->assertOk();
        $this->assertSame([$txnBudi->id], collect($res->json('data'))->pluck('id')->all());

        // Partial transaction code & partial receipt number
        $resCode = $this->getJson(route('pos.transactions.data', ['q' => '01-0042', 'date_mode' => 'all']));
        $this->assertSame([$txnBudi->id], collect($resCode->json('data'))->pluck('id')->all());

        $resReceipt = $this->getJson(route('pos.transactions.data', ['q' => '2026-8899', 'date_mode' => 'all']));
        $this->assertSame([$txnBudi->id], collect($resReceipt->json('data'))->pluck('id')->all());

        // Saved (old) name/code AND current (renamed) name/code both match
        $this->assertSame(
            [$txnBudi->id],
            collect($this->getJson(route('pos.transactions.data', ['q' => 'old-drl-01', 'date_mode' => 'all']))->json('data'))->pluck('id')->all()
        );
        $this->assertSame(
            [$txnBudi->id],
            collect($this->getJson(route('pos.transactions.data', ['q' => 'budi Brushless NEW-DRL-99', 'date_mode' => 'all']))->json('data'))->pluck('id')->all()
        );

        // Literal % and _ wildcards match only literal substring
        $resLiteral = $this->getJson(route('pos.transactions.data', ['q' => '50%_eco', 'date_mode' => 'all']));
        $this->assertSame([$txnBudi->id], collect($resLiteral->json('data'))->pluck('id')->all());

        $resWildcardMiss = $this->getJson(route('pos.transactions.data', ['q' => '50%Xeco', 'date_mode' => 'all']));
        $this->assertSame([], collect($resWildcardMiss->json('data'))->pluck('id')->all());

        // Missing token rejects
        $resMiss = $this->getJson(route('pos.transactions.data', ['q' => 'budi drill nonexistent', 'date_mode' => 'all']));
        $this->assertSame([], collect($resMiss->json('data'))->pluck('id')->all());

        // Keyword MUST NOT match barcode or serial, and MUST match transaction note
        $this->assertSame([], collect($this->getJson(route('pos.transactions.data', ['q' => 'BC-ONLY-999111', 'date_mode' => 'all']))->json('data'))->pluck('id')->all());
        $this->assertSame([], collect($this->getJson(route('pos.transactions.data', ['q' => 'CAPTURED-BC-777', 'date_mode' => 'all']))->json('data'))->pluck('id')->all());
        $this->assertSame([], collect($this->getJson(route('pos.transactions.data', ['q' => 'SN-SECRET-888', 'date_mode' => 'all']))->json('data'))->pluck('id')->all());
        $this->assertSame([$txnBudi->id], collect($this->getJson(route('pos.transactions.data', ['q' => 'rahasia', 'date_mode' => 'all']))->json('data'))->pluck('id')->all());
    }

    public function test_exact_identity_search_covers_barcodes_serials_collisions_and_combines_with_keyword(): void
    {
        $setting = $this->createSetting('BIZ POS SEARCH ID');
        [$terminal, $location] = $this->createTerminalWithLocation($setting);
        $user = $this->createUserForSetting($setting, 'POS SEARCH ID USER', ['pos.access', 'pos.transactions.view']);
        $session = $this->openSession($setting, $terminal, $user);

        $unitBox = Unit::firstOrCreate(['name' => 'Box', 'short_name' => 'BOX']);

        $budi = $this->createCustomer($setting, 'Budi Identitas');
        $prodA = $this->createStockedProduct($setting, $location, [
            'product_code' => 'SKU-ID-A',
            'product_name' => 'Scanner Alpha',
            'serial_number_required' => true,
        ]);
        $prodA->update(['barcode' => '001-ALPHA 99']);

        ProductUnitConversion::create([
            'product_id' => $prodA->id,
            'unit_id' => $unitBox->id,
            'base_unit_id' => $prodA->base_unit_id,
            'conversion_factor' => 12,
            'barcode' => 'CONV-BOX-007',
            'is_default' => false,
        ]);

        // Historical serial marked SOLD in inventory (no longer saleable)
        $soldSerial = $this->createSerialNumber($prodA, $location, 'SN-001234');
        $soldSerial->update(['status' => ProductSerialNumber::STATUS_SOLD]);

        // Collision value: barcode on prodB, serial on txnA
        $collisionCode = 'COL-555-XYZ';
        $prodB = $this->createStockedProduct($setting, $location, [
            'product_code' => 'SKU-ID-B',
            'product_name' => 'Printer Beta',
        ]);
        $prodB->update(['barcode' => $collisionCode]);

        $txnA = $this->createTransaction($setting, $session, $user->id, [
            'code' => 'DOC-TXN-ID-A',
            'customer_id' => $budi->id,
        ]);
        $lineA = $this->addLine($txnA, $prodA, [
            'line_meta' => ['barcode' => 'CAP-0099-OLD'],
        ]);
        PosTransactionLineSerial::create(['pos_transaction_line_id' => $lineA->id, 'serial_number' => 'SN-001234']);
        PosTransactionLineSerial::create(['pos_transaction_line_id' => $lineA->id, 'serial_number' => $collisionCode]);

        $txnB = $this->createTransaction($setting, $session, $user->id, [
            'code' => 'DOC-TXN-ID-B',
        ]);
        $this->addLine($txnB, $prodB);

        $this->actingAsInSetting($user, $setting);

        // Full serial succeeds (case-insensitive & trimmed); fragment fails
        $this->assertSame(
            [$txnA->id],
            collect($this->getJson(route('pos.transactions.data', ['identity' => '  sn-001234  ', 'date_mode' => 'all']))->json('data'))->pluck('id')->all()
        );
        $this->assertSame(
            [],
            collect($this->getJson(route('pos.transactions.data', ['identity' => '1234', 'date_mode' => 'all']))->json('data'))->pluck('id')->all()
        );

        // Primary barcode with leading zeros, punctuation, internal spaces; fragment fails
        $this->assertSame(
            [$txnA->id],
            collect($this->getJson(route('pos.transactions.data', ['identity' => '001-alpha 99', 'date_mode' => 'all']))->json('data'))->pluck('id')->all()
        );
        $this->assertSame(
            [],
            collect($this->getJson(route('pos.transactions.data', ['identity' => '001-alpha', 'date_mode' => 'all']))->json('data'))->pluck('id')->all()
        );

        // Unit conversion barcode & captured barcode
        $this->assertSame(
            [$txnA->id],
            collect($this->getJson(route('pos.transactions.data', ['identity' => 'conv-box-007', 'date_mode' => 'all']))->json('data'))->pluck('id')->all()
        );
        $this->assertSame(
            [$txnA->id],
            collect($this->getJson(route('pos.transactions.data', ['identity' => 'cap-0099-old', 'date_mode' => 'all']))->json('data'))->pluck('id')->all()
        );

        // Collision: both barcode hit (txnB) and serial hit (txnA) returned
        $collisionIds = collect($this->getJson(route('pos.transactions.data', ['identity' => $collisionCode, 'date_mode' => 'all']))->json('data'))
            ->pluck('id')
            ->sort()
            ->values()
            ->all();
        $expectedCollision = [$txnA->id, $txnB->id];
        sort($expectedCollision);
        $this->assertSame($expectedCollision, $collisionIds);

        // Keyword + exact identity combine with AND
        $this->assertSame(
            [$txnA->id],
            collect($this->getJson(route('pos.transactions.data', ['q' => 'budi', 'identity' => $collisionCode, 'date_mode' => 'all']))->json('data'))->pluck('id')->all()
        );
        $this->assertSame(
            [],
            collect($this->getJson(route('pos.transactions.data', ['q' => 'printer', 'identity' => 'SN-001234', 'date_mode' => 'all']))->json('data'))->pluck('id')->all()
        );

        // 255-char valid POS serial succeeds; 256-char identity is rejected with 422
        $longSerial255 = 'SN-' . str_repeat('9', 252);
        PosTransactionLineSerial::create(['pos_transaction_line_id' => $lineA->id, 'serial_number' => $longSerial255]);

        $this->assertSame(
            [$txnA->id],
            collect($this->getJson(route('pos.transactions.data', ['identity' => $longSerial255, 'date_mode' => 'all']))->json('data'))->pluck('id')->all()
        );
        $this->getJson(route('pos.transactions.data', ['identity' => $longSerial255 . 'X', 'date_mode' => 'all']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['identity']);
    }

    public function test_bundle_metadata_search_component_serials_barcodes_and_absent_relations(): void
    {
        $setting = $this->createSetting('BIZ POS SEARCH BUNDLE');
        [$terminal, $location] = $this->createTerminalWithLocation($setting);
        $user = $this->createUserForSetting($setting, 'POS SEARCH BUNDLE USER', ['pos.access', 'pos.transactions.view']);
        $session = $this->openSession($setting, $terminal, $user);

        $unitPack = Unit::firstOrCreate(['name' => 'Pack', 'short_name' => 'PCK']);

        $bundleParent = $this->createStockedProduct($setting, $location, [
            'product_code' => 'BND-PARENT',
            'product_name' => 'Paket Hemat Starter',
        ]);
        $compCurrent = $this->createStockedProduct($setting, $location, [
            'product_code' => 'CMP-CUR-01',
            'product_name' => 'Komponen Baterai Lithium',
        ]);
        $compCurrent->update(['barcode' => 'CMP-BC-700']);
        ProductUnitConversion::create([
            'product_id' => $compCurrent->id,
            'unit_id' => $unitPack->id,
            'base_unit_id' => $compCurrent->base_unit_id,
            'conversion_factor' => 4,
            'barcode' => 'CMP-CONV-BC-701',
            'is_default' => false,
        ]);

        $txnBundle = $this->createTransaction($setting, $session, $user->id, [
            'code' => 'DOC-TXN-BUNDLE-1',
            'snapshot_totals' => ['grand_total' => 250000],
        ]);
        // Two matching lines on same transaction to verify deduplication & accurate total
        $this->addLine($txnBundle, $bundleParent, [
            'line_meta' => [
                'price_source' => 'PACKED',
                'bundle_id' => 999,
                'bundle_name' => 'Promo Paket Tukang',
                'bundle_items' => [
                    [
                        'bundle_item_id' => 11,
                        'product_id' => $compCurrent->id,
                        'product_name' => 'Saved Component Battery',
                        'product_code' => 'OLD-CMP-CODE',
                        'assigned_serials' => ['SN-COMP-ASSIGNED-1'],
                    ],
                    [
                        'bundle_item_id' => 12,
                        'product_id' => 999999, // deleted/missing product relation
                        'product_name' => 'Orphan Cable Snapshot',
                    ],
                ],
                'bundle_item_serials' => [
                    '11' => ['SN-COMP-MAP-2'],
                ],
            ],
        ]);
        $this->addLine($txnBundle, $bundleParent, [
            'line_meta' => [
                'bundle_name' => 'Promo Paket Tukang',
            ],
        ]);

        // Legacy transaction with null line_meta, null product_code_snapshot, and no customer
        $txnLegacy = $this->createTransaction($setting, $session, $user->id, [
            'code' => 'DOC-TXN-LEGACY-1',
            'customer_id' => null,
        ]);
        $this->addLine($txnLegacy, $bundleParent, [
            'product_name_snapshot' => 'Legacy Manual Item',
            'product_code_snapshot' => null,
            'line_meta' => null,
        ]);
        // Ordinary POS snapshots carry an empty array, which must not trigger a catalog scan
        // or match an unrelated current component product.
        $this->addLine($txnLegacy, $bundleParent, [
            'product_name_snapshot' => 'Ordinary Empty Bundle Array',
            'line_meta' => ['bundle_items' => []],
        ]);

        $this->actingAsInSetting($user, $setting);

        // Bundle name, saved component name/code, current component name/code, orphan component snapshot
        foreach (['Promo Paket Tukang', 'Saved Component Battery', 'OLD-CMP-CODE', 'Komponen Baterai Lithium', 'CMP-CUR-01', 'Orphan Cable Snapshot'] as $kw) {
            $res = $this->getJson(route('pos.transactions.data', ['q' => $kw, 'date_mode' => 'all']));
            $res->assertOk();
            $this->assertSame([$txnBundle->id], collect($res->json('data'))->pluck('id')->all(), "Expected bundle txn for keyword: {$kw}");
            $this->assertSame(1, (int) $res->json('pagination.total'));
            $this->assertEquals(250000, $res->json('data.0.snapshot_totals.grand_total'));
        }

        // Unrelated JSON keys or values MUST NOT match keyword
        foreach (['bundle_items', 'PACKED', 'price_source', '999999'] as $nonMatch) {
            $res = $this->getJson(route('pos.transactions.data', ['q' => $nonMatch, 'date_mode' => 'all']));
            $res->assertOk();
            $this->assertSame([], collect($res->json('data'))->pluck('id')->all(), "Unexpected match for JSON key/meta: {$nonMatch}");
        }

        // Component barcodes (primary & conversion) and component serials (assigned_serials & bundle_item_serials)
        foreach (['CMP-BC-700', 'CMP-CONV-BC-701', 'sn-comp-assigned-1', 'sn-comp-map-2'] as $idVal) {
            $res = $this->getJson(route('pos.transactions.data', ['identity' => $idVal, 'date_mode' => 'all']));
            $res->assertOk();
            $this->assertSame([$txnBundle->id], collect($res->json('data'))->pluck('id')->all(), "Expected bundle txn for identity: {$idVal}");
        }

        // Legacy transaction with absent relations remains safely searchable
        $resLegacy = $this->getJson(route('pos.transactions.data', ['q' => 'Legacy Manual Item', 'date_mode' => 'all']));
        $resLegacy->assertOk();
        $this->assertSame([$txnLegacy->id], collect($resLegacy->json('data'))->pluck('id')->all());

        $resEmptyBundle = $this->getJson(route('pos.transactions.data', ['q' => 'Ordinary Empty', 'date_mode' => 'all']));
        $resEmptyBundle->assertOk();
        $this->assertSame([$txnLegacy->id], collect($resEmptyBundle->json('data'))->pluck('id')->all());
    }

    public function test_combined_customer_product_and_category_filters_evaluate_independently_and_cover_descendants_and_bundles(): void
    {
        $settingA = $this->createSetting('BIZ POS FILTER A');
        $settingB = $this->createSetting('BIZ POS FILTER B');
        [$terminalA, $locationA] = $this->createTerminalWithLocation($settingA);
        [$terminalB, $locationB] = $this->createTerminalWithLocation($settingB);

        $userA = $this->createUserForSetting($settingA, 'POS FILTER USER A', ['pos.access', 'pos.transactions.view']);
        $sessionA = $this->openSession($settingA, $terminalA, $userA);
        $sessionB = $this->openSession($settingB, $terminalB, $userA);

        $catHardware = $this->createCategory($settingA, $userA->id, 'CAT-HW', 'Hardware');
        $catTools = $this->createCategory($settingA, $userA->id, 'CAT-TLS', 'Tools', $catHardware->id);
        $catPaint = $this->createCategory($settingA, $userA->id, 'CAT-PNT', 'Paint');
        $catDecor = $this->createCategory($settingA, $userA->id, 'CAT-DCR', 'Decor');

        $budi = $this->createCustomer($settingA, 'Budi Filter');
        $andi = $this->createCustomer($settingA, 'Andi Filter');

        $drill = $this->createProductInCategory($settingA, $locationA, $catTools, ['product_code' => 'FLT-DRILL', 'product_name' => 'Drill']);
        $paint = $this->createProductInCategory($settingA, $locationA, $catPaint, ['product_code' => 'FLT-PAINT', 'product_name' => 'Paint']);
        $bundleHost = $this->createProductInCategory($settingA, $locationA, $catDecor, ['product_code' => 'FLT-BND', 'product_name' => 'Bundle Host']);

        // Txn 1: Budi with Drill (Tools) and Paint (Paint) as separate lines
        $txnBudiBoth = $this->createTransaction($settingA, $sessionA, $userA->id, [
            'code' => 'DOC-FLT-1',
            'customer_id' => $budi->id,
        ]);
        $this->addLine($txnBudiBoth, $drill);
        $this->addLine($txnBudiBoth, $paint);

        // Txn 2: Andi with Drill only
        $txnAndiDrill = $this->createTransaction($settingA, $sessionA, $userA->id, [
            'code' => 'DOC-FLT-2',
            'customer_id' => $andi->id,
        ]);
        $this->addLine($txnAndiDrill, $drill);

        // Txn 3: Budi with Bundle containing Drill as component
        $txnBudiBundle = $this->createTransaction($settingA, $sessionA, $userA->id, [
            'code' => 'DOC-FLT-3',
            'customer_id' => $budi->id,
        ]);
        $this->addLine($txnBudiBundle, $bundleHost, [
            'line_meta' => [
                'bundle_items' => [
                    ['bundle_item_id' => 1, 'product_id' => $drill->id, 'product_name' => 'Drill'],
                ],
            ],
        ]);

        // Cross-business lookalike in Setting B
        $txnOtherBiz = $this->createTransaction($settingB, $sessionB, $userA->id, [
            'code' => 'DOC-FLT-OTHER',
            'customer_id' => $budi->id,
        ]);
        $this->addLine($txnOtherBiz, $drill);
        $this->addLine($txnOtherBiz, $paint);

        $this->actingAsInSetting($userA, $settingA);

        // Different items satisfy different groups: product Drill + category Paint
        $resCrossItem = $this->getJson(route('pos.transactions.data', [
            'product_ids' => [$drill->id],
            'category_ids' => [$catPaint->id],
            'date_mode' => 'all',
        ]));
        $resCrossItem->assertOk();
        $this->assertSame([$txnBudiBoth->id], collect($resCrossItem->json('data'))->pluck('id')->all());

        // Customer Budi + products [Drill, Paint] excludes Andi and other business
        $resCustProd = $this->getJson(route('pos.transactions.data', [
            'customer_ids' => [$budi->id],
            'product_ids' => [$drill->id, $paint->id],
            'date_mode' => 'all',
        ]));
        $resCustProd->assertOk();
        $ids = collect($resCustProd->json('data'))->pluck('id')->sort()->values()->all();
        $expected = [$txnBudiBoth->id, $txnBudiBundle->id];
        sort($expected);
        $this->assertSame($expected, $ids);

        // Parent category Hardware includes descendant Tools, including bundle component
        $resParentCat = $this->getJson(route('pos.transactions.data', [
            'category_ids' => [$catHardware->id],
            'date_mode' => 'all',
        ]));
        $resParentCat->assertOk();
        $catIds = collect($resParentCat->json('data'))->pluck('id')->sort()->values()->all();
        $expectedCat = [$txnBudiBoth->id, $txnAndiDrill->id, $txnBudiBundle->id];
        sort($expectedCat);
        $this->assertSame($expectedCat, $catIds);
        $this->assertNotContains($txnOtherBiz->id, $catIds);

        // Moving Drill to Decor updates category filter immediately (current category)
        $drill->update(['category_id' => $catDecor->id]);
        $resAfterMove = $this->getJson(route('pos.transactions.data', [
            'category_ids' => [$catHardware->id],
            'date_mode' => 'all',
        ]));
        $this->assertSame([], collect($resAfterMove->json('data'))->pluck('id')->all());
    }

    public function test_filter_options_endpoint_enforces_security_history_ancestors_cap_and_label_restoration(): void
    {
        $settingA = $this->createSetting('BIZ POS OPT A');
        $settingB = $this->createSetting('BIZ POS OPT B');
        [$terminalA, $locationA] = $this->createTerminalWithLocation($settingA);
        [$terminalB, $locationB] = $this->createTerminalWithLocation($settingB);

        $userAllowed = $this->createUserForSetting($settingA, 'POS OPT USER A', ['pos.access', 'pos.transactions.view']);
        $userNoView = $this->createUserForSetting($settingA, 'POS OPT NO VIEW', ['pos.access']);
        $sessionA = $this->openSession($settingA, $terminalA, $userAllowed);
        $sessionB = $this->openSession($settingB, $terminalB, $userAllowed);

        $catRoot = $this->createCategory($settingA, $userAllowed->id, 'OPT-ROOT', 'Elektronik');
        $catLeaf = $this->createCategory($settingA, $userAllowed->id, 'OPT-LEAF', 'Audio', $catRoot->id);

        $custA = $this->createCustomer($settingA, 'Pelanggan Historis Alpha');
        $custB = $this->createCustomer($settingB, 'Pelanggan Bisnis Lain Alpha');

        // Historical out-of-stock product and bundle component
        $outOfStockProd = $this->createProductInCategory($settingA, $locationA, $catLeaf, [
            'product_code' => 'OPT-OOS',
            'product_name' => 'Speaker Antik OOS',
            'stock_qty' => 0,
        ]);
        $compProd = $this->createProductInCategory($settingA, $locationA, $catLeaf, [
            'product_code' => 'OPT-CMP',
            'product_name' => 'Kabel Komponen Historis',
            'stock_qty' => 0,
        ]);
        $otherBizProd = $this->createStockedProduct($settingB, $locationB, [
            'product_code' => 'OPT-OTHER',
            'product_name' => 'Speaker Bisnis Lain',
        ]);

        // Historical transaction from 30 days ago
        $txnA = $this->createTransaction($settingA, $sessionA, $userAllowed->id, [
            'code' => 'DOC-OPT-A',
            'customer_id' => $custA->id,
        ]);
        PosTransaction::whereKey($txnA->id)->update(['created_at' => Carbon::now()->subDays(30)]);
        $this->addLine($txnA, $outOfStockProd, [
            'line_meta' => [
                'bundle_items' => [
                    ['bundle_item_id' => 1, 'product_id' => $compProd->id, 'product_name' => 'Kabel Komponen Historis'],
                ],
            ],
        ]);

        $txnB = $this->createTransaction($settingB, $sessionB, $userAllowed->id, [
            'code' => 'DOC-OPT-B',
            'customer_id' => $custB->id,
        ]);
        $this->addLine($txnB, $otherBizProd);

        // Unauthorized user blocked
        $this->actingAsInSetting($userNoView, $settingA);
        $this->getJson(route('pos.transactions.filter-options', ['type' => 'customer', 'q' => 'Alpha']))
            ->assertForbidden();

        // Authorized user
        $this->actingAsInSetting($userAllowed, $settingA);

        // Min 2 chars enforced
        $this->getJson(route('pos.transactions.filter-options', ['type' => 'customer', 'q' => 'A']))
            ->assertOk()
            ->assertExactJson([
                'type' => 'customer',
                'options' => [],
                'has_more' => false,
                'selected' => [],
            ]);

        // Customer lookup isolated to settingA
        $custRes = $this->getJson(route('pos.transactions.filter-options', [
            'type' => 'customer',
            'q' => 'Alpha',
            'selected_ids' => [$custA->id, 999999],
        ]));
        $custRes->assertOk();
        $this->assertSame([$custA->id], collect($custRes->json('options'))->pluck('id')->all());
        $this->assertSame($custA->customer_name, $custRes->json('selected.0.label'));
        $this->assertFalse($custRes->json('selected.0.missing'));
        $this->assertTrue($custRes->json('selected.1.missing'));

        // Product lookup returns out-of-stock and bundle component, excludes other business
        $prodRes = $this->getJson(route('pos.transactions.filter-options', ['type' => 'product', 'q' => 'Speaker']));
        $prodRes->assertOk();
        $this->assertSame([$outOfStockProd->id], collect($prodRes->json('options'))->pluck('id')->all());

        $compRes = $this->getJson(route('pos.transactions.filter-options', ['type' => 'product', 'q' => 'Komponen']));
        $compRes->assertOk();
        $this->assertSame([$compProd->id], collect($compRes->json('options'))->pluck('id')->all());

        // Category lookup includes ancestor & path labels
        $catRes = $this->getJson(route('pos.transactions.filter-options', ['type' => 'category', 'q' => 'Elektronik']));
        $catRes->assertOk();
        $catLabels = collect($catRes->json('options'))->pluck('label')->all();
        $this->assertContains($catRoot->category_name, $catLabels);
        $this->assertContains("{$catRoot->category_name} > {$catLeaf->category_name}", $catLabels);

        // 25-option cap and has_more=true
        for ($i = 1; $i <= 28; $i++) {
            $c = $this->createCustomer($settingA, sprintf('Cap Customer %02d', $i));
            $this->createTransaction($settingA, $sessionA, $userAllowed->id, [
                'code' => 'DOC-CAP-' . $i,
                'customer_id' => $c->id,
            ]);
        }

        $capRes = $this->getJson(route('pos.transactions.filter-options', ['type' => 'customer', 'q' => 'Cap Customer']));
        $capRes->assertOk()
            ->assertJsonCount(25, 'options')
            ->assertJsonPath('has_more', true);

        // Feature gate off blocks endpoint
        $settingA->update(['pos_transactions_enabled' => false]);
        $this->getJson(route('pos.transactions.filter-options', ['type' => 'customer', 'q' => 'Alpha']))
            ->assertStatus(403);
    }

    public function test_filter_options_finds_renamed_and_deleted_bundle_components_and_restores_labels_with_repeated_rows(): void
    {
        $setting = $this->createSetting('BIZ POS OPT BUNDLE COMP');
        [$terminal, $location] = $this->createTerminalWithLocation($setting);
        $user = $this->createUserForSetting($setting, 'POS OPT BUNDLE USER', ['pos.access', 'pos.transactions.view']);
        $session = $this->openSession($setting, $terminal, $user);

        $bundleHost = $this->createStockedProduct($setting, $location, [
            'product_code' => 'BND-OPT-HOST',
            'product_name' => 'Paket Komponen Uji',
        ]);
        $renamedComp = $this->createStockedProduct($setting, $location, [
            'product_code' => 'CMP-REN-NEW',
            'product_name' => 'Adaptor Baru V2',
        ]);

        // Repeated rows for deleted component A (id 777001) so row count exceeds selected count * 2,
        // plus one row for deleted component B (id 777002) and renamed bundle-only component.
        for ($i = 1; $i <= 6; $i++) {
            $txn = $this->createTransaction($setting, $session, $user->id, [
                'code' => 'DOC-OPT-BND-A-' . $i,
            ]);
            $this->addLine($txn, $bundleHost, [
                'line_meta' => [
                    'bundle_items' => [
                        [
                            'bundle_item_id' => 1,
                            'product_id' => 777001,
                            'product_name' => 'Komponen Terhapus Alpha',
                            'product_code' => 'DEL-ALPHA-1',
                        ],
                    ],
                ],
            ]);
        }

        $txnB = $this->createTransaction($setting, $session, $user->id, [
            'code' => 'DOC-OPT-BND-B',
        ]);
        $this->addLine($txnB, $bundleHost, [
            'line_meta' => [
                'bundle_items' => [
                    [
                        'bundle_item_id' => 2,
                        'product_id' => 777002,
                        'product_name' => 'Komponen Terhapus Beta',
                        'product_code' => 'DEL-BETA-2',
                    ],
                    [
                        'bundle_item_id' => 3,
                        'product_id' => $renamedComp->id,
                        'product_name' => 'Adaptor Lama V1',
                        'product_code' => 'CMP-REN-OLD',
                    ],
                ],
            ],
        ]);

        $this->actingAsInSetting($user, $setting);

        // 1. Renamed bundle-only component is discoverable by its saved snapshot name/code
        $renamedRes = $this->getJson(route('pos.transactions.filter-options', [
            'type' => 'product',
            'q' => 'Adaptor Lama V1',
        ]));
        $renamedRes->assertOk();
        $this->assertSame([$renamedComp->id], collect($renamedRes->json('options'))->pluck('id')->all());

        // 2. Deleted bundle-only component is discoverable by its saved snapshot name
        $deletedRes = $this->getJson(route('pos.transactions.filter-options', [
            'type' => 'product',
            'q' => 'Komponen Terhapus Beta',
        ]));
        $deletedRes->assertOk();
        $this->assertSame([777002], collect($deletedRes->json('options'))->pluck('id')->all());
        $this->assertSame('Komponen Terhapus Beta', $deletedRes->json('options.0.label'));

        // 3. Selected-label restoration resolves BOTH component A and component B even when A has many repeated rows
        $restoreRes = $this->getJson(route('pos.transactions.filter-options', [
            'type' => 'product',
            'selected_ids' => [777001, 777002],
        ]));
        $restoreRes->assertOk();
        $selectedById = collect($restoreRes->json('selected'))->keyBy('id');
        $this->assertSame('Komponen Terhapus Alpha', $selectedById[777001]['label']);
        $this->assertFalse($selectedById[777001]['missing']);
        $this->assertSame('Komponen Terhapus Beta', $selectedById[777002]['label']);
        $this->assertFalse($selectedById[777002]['missing']);
    }

    public function test_chunked_mysql_bundle_component_lookup_finds_older_distinct_components_past_100_repeated_lines(): void
    {
        $setting = $this->createSetting('BIZ POS OPT CHUNKED');
        [$terminal, $location] = $this->createTerminalWithLocation($setting);
        $user = $this->createUserForSetting($setting, 'POS OPT CHUNKED USER', ['pos.access', 'pos.transactions.view']);
        $session = $this->openSession($setting, $terminal, $user);

        $bundleHost = $this->createStockedProduct($setting, $location, [
            'product_code' => 'BND-CHK-HOST',
            'product_name' => 'Paket Chunk Uji',
        ]);

        // Insert 26 older distinct components (888101..888126) BEFORE 110 newer repeated lines of component A (888001)
        $olderTxn = $this->createTransaction($setting, $session, $user->id, ['code' => 'DOC-CHK-OLD']);
        for ($i = 1; $i <= 26; $i++) {
            $this->addLine($olderTxn, $bundleHost, [
                'line_meta' => [
                    'bundle_items' => [[
                        'bundle_item_id' => $i,
                        'product_id' => 888100 + $i,
                        'product_name' => sprintf('Komponen Chunk %02d', $i),
                        'product_code' => sprintf('CHK-%02d', $i),
                    ]],
                ],
            ]);
        }

        // Insert 110 newer repeated lines for component A (888001) so the first 100-row chunk contains only A
        $newerTxn = $this->createTransaction($setting, $session, $user->id, ['code' => 'DOC-CHK-NEW']);
        $now = now();
        $bulkLines = [];
        for ($i = 1; $i <= 110; $i++) {
            $bulkLines[] = [
                'pos_transaction_id' => $newerTxn->id,
                'line_no' => $i,
                'product_id' => $bundleHost->id,
                'product_name_snapshot' => $bundleHost->product_name,
                'product_code_snapshot' => $bundleHost->product_code,
                'qty' => 1,
                'unit_price' => 10000,
                'line_discount_type' => 'fixed',
                'line_discount_value' => 0,
                'line_meta' => json_encode([
                    'bundle_items' => [[
                        'bundle_item_id' => 999,
                        'product_id' => 888001,
                        'product_name' => 'Komponen Chunk Berulang',
                        'product_code' => 'CHK-REP',
                    ]],
                ]),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('pos_transaction_lines')->insert($bulkLines);

        $service = app(\Modules\Pos\Services\PosTransactionFilterOptionService::class);
        $candidates = $service->collectBundleComponentSnapshotCandidatesChunked(
            $setting->id,
            ['Komponen', 'Chunk'],
            [],
            \Modules\Pos\Services\PosTransactionFilterOptionService::OPTION_LIMIT + 1,
            \Modules\Pos\Services\PosTransactionFilterOptionService::BUNDLE_SNAPSHOT_CHUNK_SIZE
        );

        // Must cross past all 110 repeated rows of 888001 and find older distinct components up to OPTION_LIMIT + 1 (26)
        $this->assertCount(26, $candidates);
        $this->assertArrayHasKey(888001, $candidates);
        $this->assertArrayHasKey(888126, $candidates);
    }

    public function test_status_filter_searches_all_dates_unless_explicit_range_and_combines_with_filters_and_business_isolation(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 3, 12, 10, 0, 0));

        try {
            $settingA = $this->createSetting('BIZ POS STATUS SCOPE A');
            $settingB = $this->createSetting('BIZ POS STATUS SCOPE B');
            [$terminalA, $locationA] = $this->createTerminalWithLocation($settingA);
            [$terminalB, $locationB] = $this->createTerminalWithLocation($settingB);

            $userA = $this->createUserForSetting($settingA, 'POS STATUS SCOPE USER A', ['pos.access', 'pos.transactions.view']);
            $sessionA = $this->openSession($settingA, $terminalA, $userA);
            $sessionB = $this->openSession($settingB, $terminalB, $userA);

            $catTools = $this->createCategory($settingA, $userA->id, 'CAT-ST-TOOLS', 'Tools Status');
            $budi = $this->createCustomer($settingA, 'Budi Draft Historis');
            $drill = $this->createProductInCategory($settingA, $locationA, $catTools, [
                'product_code' => 'ST-DRILL-1',
                'product_name' => 'Drill Status',
            ]);
            $otherProd = $this->createStockedProduct($settingB, $locationB, [
                'product_code' => 'ST-OTHER-1',
                'product_name' => 'Drill Bisnis Lain',
            ]);

            // Older DRAFT in setting A (created 5 days ago)
            $olderDraftA = $this->createTransaction($settingA, $sessionA, $userA->id, [
                'code' => 'DOC-ST-OLD-DRAFT-A',
                'status' => PosTransaction::STATUS_DRAFT,
                'customer_id' => $budi->id,
            ]);
            PosTransaction::whereKey($olderDraftA->id)->update([
                'created_at' => Carbon::create(2026, 3, 7, 14, 0, 0),
                'updated_at' => Carbon::create(2026, 3, 7, 14, 0, 0),
            ]);
            $this->addLine($olderDraftA, $drill);

            // Older LOADED in setting A (created 4 days ago)
            $olderLoadedA = $this->createTransaction($settingA, $sessionA, $userA->id, [
                'code' => 'DOC-ST-OLD-LOADED-A',
                'status' => PosTransaction::STATUS_LOADED,
            ]);
            PosTransaction::whereKey($olderLoadedA->id)->update([
                'created_at' => Carbon::create(2026, 3, 8, 11, 0, 0),
                'updated_at' => Carbon::create(2026, 3, 8, 11, 0, 0),
            ]);
            $this->addLine($olderLoadedA, $drill);

            // Today's COMPLETED in setting A
            $todayCompletedA = $this->createTransaction($settingA, $sessionA, $userA->id, [
                'code' => 'DOC-ST-TODAY-DONE-A',
                'status' => PosTransaction::STATUS_COMPLETED,
                'customer_id' => $budi->id,
            ]);
            PosTransaction::whereKey($todayCompletedA->id)->update([
                'created_at' => Carbon::create(2026, 3, 12, 9, 0, 0),
                'updated_at' => Carbon::create(2026, 3, 12, 9, 0, 0),
            ]);
            $this->addLine($todayCompletedA, $drill);

            // Older DRAFT in setting B (must remain hidden from setting A)
            $olderDraftB = $this->createTransaction($settingB, $sessionB, $userA->id, [
                'code' => 'DOC-ST-OLD-DRAFT-B',
                'status' => PosTransaction::STATUS_DRAFT,
                'customer_id' => $budi->id,
            ]);
            PosTransaction::whereKey($olderDraftB->id)->update([
                'created_at' => Carbon::create(2026, 3, 7, 14, 0, 0),
                'updated_at' => Carbon::create(2026, 3, 7, 14, 0, 0),
            ]);
            $this->addLine($olderDraftB, $otherProd);

            $this->actingAsInSetting($userA, $settingA);

            // 1. Page bootstrap with status[]=DRAFT (and no keyword) resolves to all-date scope
            $this->get(route('pos.transactions.index', ['status' => ['DRAFT']]))
                ->assertOk()
                ->assertViewHas('listBootstrap', function (array $b) {
                    return $b['criteria']['date_mode'] === 'all'
                        && $b['criteria']['date_range_enabled'] === false
                        && $b['criteria']['status'] === ['DRAFT'];
                });

            // 2. Data request with status[]=DRAFT & date_mode=all returns older draft, excludes today's completed & other business
            $draftAllRes = $this->getJson(route('pos.transactions.data', [
                'status' => ['DRAFT'],
                'date_mode' => 'all',
            ]));
            $draftAllRes->assertOk()->assertJsonPath('meta.date_mode', 'all');
            $draftAllIds = collect($draftAllRes->json('data'))->pluck('id')->all();
            $this->assertSame([$olderDraftA->id], $draftAllIds);
            $this->assertNotContains($todayCompletedA->id, $draftAllIds);
            $this->assertNotContains($olderDraftB->id, $draftAllIds);

            // 3. Explicit today range with status[]=DRAFT excludes older draft
            $explicitTodayRes = $this->getJson(route('pos.transactions.data', [
                'status' => ['DRAFT'],
                'date_mode' => 'range',
                'date_from' => '2026-03-12',
                'date_to' => '2026-03-12',
            ]));
            $explicitTodayRes->assertOk()->assertJsonPath('meta.date_mode', 'range');
            $this->assertSame([], collect($explicitTodayRes->json('data'))->pluck('id')->all());

            // 4. Multiple statuses use OR (DRAFT + LOADED returns both older transactions in setting A)
            $multiStatusRes = $this->getJson(route('pos.transactions.data', [
                'status' => ['DRAFT', 'LOADED'],
                'date_mode' => 'all',
            ]));
            $multiStatusRes->assertOk();
            $multiIds = collect($multiStatusRes->json('data'))->pluck('id')->sort()->values()->all();
            $expectedMulti = [$olderDraftA->id, $olderLoadedA->id];
            sort($expectedMulti);
            $this->assertSame($expectedMulti, $multiIds);

            // 5. Status combines with keyword, customer, product, and category using AND
            $combinedRes = $this->getJson(route('pos.transactions.data', [
                'status' => ['DRAFT', 'LOADED'],
                'q' => 'budi',
                'customer_ids' => [$budi->id],
                'product_ids' => [$drill->id],
                'category_ids' => [$catTools->id],
                'date_mode' => 'all',
            ]));
            $combinedRes->assertOk();
            $this->assertSame([$olderDraftA->id], collect($combinedRes->json('data'))->pluck('id')->all());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_note_keyword_search_supports_partial_case_insensitive_cross_field_literal_wildcards_and_empty_notes(): void
    {
        $setting = $this->createSetting('BIZ POS NOTE SEARCH');
        [$terminal, $location] = $this->createTerminalWithLocation($setting);
        $user = $this->createUserForSetting($setting, 'POS NOTE SEARCH USER', ['pos.access', 'pos.transactions.view']);
        $session = $this->openSession($setting, $terminal, $user);

        $budi = $this->createCustomer($setting, 'Budi Pengiriman');
        $siti = $this->createCustomer($setting, 'Siti Regular');

        $product = $this->createStockedProduct($setting, $location, [
            'product_code' => 'SKU-NOTE-01',
            'product_name' => 'Kabel Roll Standar',
        ]);

        // Txn 1: Budi + delivery note with literal %, _, !
        $txnNoteMatch = $this->createTransaction($setting, $session, $user->id, [
            'code' => 'DOC-NOTE-001',
            'customer_id' => $budi->id,
            'note' => 'Prioritas Delivery Gudang Utara 50%_promo!khusus',
        ]);
        $this->addLine($txnNoteMatch, $product);

        // Txn 2: Siti + delivery note (no Budi)
        $txnNoteOnlySiti = $this->createTransaction($setting, $session, $user->id, [
            'code' => 'DOC-NOTE-002',
            'customer_id' => $siti->id,
            'note' => 'Delivery reguler tanpa diskon 50Xpromo',
        ]);
        $this->addLine($txnNoteOnlySiti, $product);

        // Txn 3: Budi + null note
        $txnNullNote = $this->createTransaction($setting, $session, $user->id, [
            'code' => 'DOC-NOTE-003',
            'customer_id' => $budi->id,
            'note' => null,
        ]);
        $this->addLine($txnNullNote, $product);

        // Txn 4: Siti + empty string note
        $txnEmptyNote = $this->createTransaction($setting, $session, $user->id, [
            'code' => 'DOC-NOTE-004',
            'customer_id' => $siti->id,
            'note' => '',
        ]);
        $this->addLine($txnEmptyNote, $product);

        $this->actingAsInSetting($user, $setting);

        // 1. Note-only partial and case-insensitive match
        $resPartial = $this->getJson(route('pos.transactions.data', ['q' => 'gUdAnG uTaRa', 'date_mode' => 'all']));
        $resPartial->assertOk();
        $this->assertSame([$txnNoteMatch->id], collect($resPartial->json('data'))->pluck('id')->all());

        // 2. Cross-field tokens (customer + note), order- and case-insensitive
        $resCross = $this->getJson(route('pos.transactions.data', ['q' => 'DELIVERY budi', 'date_mode' => 'all']));
        $resCross->assertOk();
        $this->assertSame([$txnNoteMatch->id], collect($resCross->json('data'))->pluck('id')->all());

        // 3. Missing token rejects even when other tokens match customer and note
        $resMissing = $this->getJson(route('pos.transactions.data', ['q' => 'budi delivery tidakada', 'date_mode' => 'all']));
        $resMissing->assertOk();
        $this->assertSame([], collect($resMissing->json('data'))->pluck('id')->all());

        // 4. Literal %, _, ! in notes do not act as SQL wildcards or escape noise
        $resLiteral = $this->getJson(route('pos.transactions.data', ['q' => '50%_PROMO!KHUSUS', 'date_mode' => 'all']));
        $resLiteral->assertOk();
        $this->assertSame([$txnNoteMatch->id], collect($resLiteral->json('data'))->pluck('id')->all());

        $resNoWildcardExpand = $this->getJson(route('pos.transactions.data', ['q' => '50%Xpromo!khusus', 'date_mode' => 'all']));
        $resNoWildcardExpand->assertOk();
        $this->assertSame([], collect($resNoWildcardExpand->json('data'))->pluck('id')->all());

        $resUnderscoreLiteral = $this->getJson(route('pos.transactions.data', ['q' => '50_promo', 'date_mode' => 'all']));
        $resUnderscoreLiteral->assertOk();
        $this->assertSame([], collect($resUnderscoreLiteral->json('data'))->pluck('id')->all());

        // 5. Null and empty notes remain searchable by other fields without errors or invented note matches
        $resBudiAll = $this->getJson(route('pos.transactions.data', ['q' => 'Budi Pengiriman', 'date_mode' => 'all']));
        $resBudiAll->assertOk();
        $this->assertEqualsCanonicalizing(
            [$txnNoteMatch->id, $txnNullNote->id],
            collect($resBudiAll->json('data'))->pluck('id')->all()
        );

        $resEmptyCode = $this->getJson(route('pos.transactions.data', ['q' => 'DOC-NOTE-004', 'date_mode' => 'all']));
        $resEmptyCode->assertOk();
        $this->assertSame([$txnEmptyNote->id], collect($resEmptyCode->json('data'))->pluck('id')->all());
    }

    public function test_note_keyword_search_preserves_date_scope_business_isolation_combined_filters_and_pagination(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 3, 12, 10, 0, 0));

        try {
            $settingA = $this->createSetting('BIZ POS NOTE SCOPE A');
            $settingB = $this->createSetting('BIZ POS NOTE SCOPE B');
            [$terminalA, $locationA] = $this->createTerminalWithLocation($settingA);
            [$terminalB, $locationB] = $this->createTerminalWithLocation($settingB);

            $userA = $this->createUserForSetting($settingA, 'POS NOTE SCOPE USER A', ['pos.access', 'pos.transactions.view']);
            $sessionA = $this->openSession($settingA, $terminalA, $userA);
            $sessionB = $this->openSession($settingB, $terminalB, $userA);

            $custA1 = $this->createCustomer($settingA, 'Pelanggan Nota A1');
            $custA2 = $this->createCustomer($settingA, 'Pelanggan Nota A2');
            $prodA1 = $this->createStockedProduct($settingA, $locationA, [
                'product_code' => 'NS-PROD-1',
                'product_name' => 'Bor Nota Satu',
            ]);
            $prodA2 = $this->createStockedProduct($settingA, $locationA, [
                'product_code' => 'NS-PROD-2',
                'product_name' => 'Cat Nota Dua',
            ]);
            $prodB = $this->createStockedProduct($settingB, $locationB, [
                'product_code' => 'NS-PROD-B',
                'product_name' => 'Bor Bisnis B',
            ]);

            // 11 older matching transactions in setting A (created 10 days ago) to test all-date search & pagination
            $olderMatchingIds = [];
            for ($i = 1; $i <= 11; $i++) {
                $isFirst = ($i === 1);
                $txn = $this->createTransaction($settingA, $sessionA, $userA->id, [
                    'code' => sprintf('DOC-NS-OLD-%02d', $i),
                    'status' => $isFirst ? PosTransaction::STATUS_DRAFT : PosTransaction::STATUS_COMPLETED,
                    'customer_id' => $isFirst ? $custA1->id : $custA2->id,
                    'note' => sprintf('Instruksi kirim_proyek_khusus batch %02d', $i),
                ]);
                PosTransaction::whereKey($txn->id)->update([
                    'created_at' => Carbon::create(2026, 3, 2, 9, $i, 0),
                    'updated_at' => Carbon::create(2026, 3, 2, 9, $i, 0),
                ]);
                // Add two lines to verify no duplicate transactions in result or pagination totals
                $this->addLine($txn, $isFirst ? $prodA1 : $prodA2);
                $this->addLine($txn, $prodA2);
                $olderMatchingIds[] = $txn->id;
            }
            $targetDraftId = $olderMatchingIds[0];

            // Today's matching transaction in setting A
            $todayMatchingA = $this->createTransaction($settingA, $sessionA, $userA->id, [
                'code' => 'DOC-NS-TODAY-A',
                'status' => PosTransaction::STATUS_COMPLETED,
                'customer_id' => $custA2->id,
                'note' => 'Instruksi kirim_proyek_khusus hari ini',
            ]);
            PosTransaction::whereKey($todayMatchingA->id)->update([
                'created_at' => Carbon::create(2026, 3, 12, 8, 30, 0),
                'updated_at' => Carbon::create(2026, 3, 12, 8, 30, 0),
            ]);
            $this->addLine($todayMatchingA, $prodA2);

            // Cross-business lookalike in setting B with identical note (must remain hidden)
            $otherBizTxn = $this->createTransaction($settingB, $sessionB, $userA->id, [
                'code' => 'DOC-NS-OTHER-B',
                'status' => PosTransaction::STATUS_DRAFT,
                'customer_id' => $custA1->id,
                'note' => 'Instruksi kirim_proyek_khusus bisnis lain',
            ]);
            PosTransaction::whereKey($otherBizTxn->id)->update([
                'created_at' => Carbon::create(2026, 3, 2, 10, 0, 0),
                'updated_at' => Carbon::create(2026, 3, 2, 10, 0, 0),
            ]);
            $this->addLine($otherBizTxn, $prodB);

            $this->actingAsInSetting($userA, $settingA);

            // 1. Without explicit dates, note search finds older + today transactions in setting A only, with accurate pagination totals & no duplicates
            $page1 = $this->getJson(route('pos.transactions.data', [
                'q' => 'kirim_proyek_khusus',
                'per_page' => 10,
                'page' => 1,
            ]));
            $page1->assertOk()
                ->assertJsonPath('meta.date_mode', 'all')
                ->assertJsonPath('pagination.total', 12)
                ->assertJsonPath('pagination.last_page', 2)
                ->assertJsonCount(10, 'data');

            $page2 = $this->getJson(route('pos.transactions.data', [
                'q' => 'kirim_proyek_khusus',
                'per_page' => 10,
                'page' => 2,
            ]));
            $page2->assertOk()
                ->assertJsonPath('pagination.total', 12)
                ->assertJsonCount(2, 'data');

            $allReturnedIds = array_merge(
                collect($page1->json('data'))->pluck('id')->all(),
                collect($page2->json('data'))->pluck('id')->all()
            );
            $this->assertCount(12, array_unique($allReturnedIds));
            $this->assertNotContains($otherBizTxn->id, $allReturnedIds);
            $this->assertContains($todayMatchingA->id, $allReturnedIds);
            $this->assertContains($targetDraftId, $allReturnedIds);

            // 2. Explicit date restriction limits note matches to the requested range
            $todayRangeRes = $this->getJson(route('pos.transactions.data', [
                'q' => 'kirim_proyek_khusus',
                'date_mode' => 'range',
                'date_from' => '2026-03-12',
                'date_to' => '2026-03-12',
            ]));
            $todayRangeRes->assertOk()
                ->assertJsonPath('meta.date_mode', 'range')
                ->assertJsonPath('pagination.total', 1);
            $this->assertSame([$todayMatchingA->id], collect($todayRangeRes->json('data'))->pluck('id')->all());

            // 3. Combined status + customer + product + note keyword filters enforce AND and business isolation
            $combinedRes = $this->getJson(route('pos.transactions.data', [
                'q' => 'kirim_proyek_khusus',
                'status' => [PosTransaction::STATUS_DRAFT],
                'customer_ids' => [$custA1->id],
                'product_ids' => [$prodA1->id],
                'date_mode' => 'all',
            ]));
            $combinedRes->assertOk()
                ->assertJsonPath('pagination.total', 1);
            $this->assertSame([$targetDraftId], collect($combinedRes->json('data'))->pluck('id')->all());
        } finally {
            Carbon::setTestNow();
        }
    }
}
