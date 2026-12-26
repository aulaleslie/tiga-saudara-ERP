<?php

namespace Modules\Pos\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Modules\Pos\Entities\PosTransaction;
use Modules\Pos\Tests\Feature\Support\PosTransactionFeatureTestCase;

class POSTransactionListTest extends PosTransactionFeatureTestCase
{
    public function test_transaction_list_data_returns_only_current_setting_transactions(): void
    {
        $settingA = $this->createSetting('BIZ POS TXN LIST A');
        $settingB = $this->createSetting('BIZ POS TXN LIST B');

        [$terminalA, $locationA] = $this->createTerminalWithLocation($settingA);
        [$terminalB, $locationB] = $this->createTerminalWithLocation($settingB);

        $user = $this->createUserForSetting($settingA, 'POS TXN LIST USER A', [
            'pos.access',
            'pos.sell',
            'pos.sessions.open',
            'pos.transactions.save',
            'pos.transactions.view',
        ]);
        $user->settings()->attach($settingB->id, ['role_id' => $user->roles()->firstOrFail()->id]);

        $this->openSession($settingA, $terminalA, $user);
        $this->actingAsInSetting($user, $settingA);
        $productA = $this->createStockedProduct($settingA, $locationA, ['product_code' => 'SKU-TXN-LS-001']);
        $this->postJson(route('pos.sell.cart.lines.store'), ['product_id' => $productA->id, 'qty' => 1])
            ->assertOk();
        $txnA = (int) $this->postJson(route('pos.sell.transactions.save-and-new'))
            ->json('transaction.id');

        $this->openSession($settingB, $terminalB, $user);
        $this->actingAsInSetting($user, $settingB);
        $productB = $this->createStockedProduct($settingB, $locationB, ['product_code' => 'SKU-TXN-LS-002']);
        $this->postJson(route('pos.sell.cart.lines.store'), ['product_id' => $productB->id, 'qty' => 1])
            ->assertOk();
        $txnB = (int) $this->postJson(route('pos.sell.transactions.save-and-new'))
            ->json('transaction.id');

        $this->actingAsInSetting($user, $settingA);
        $response = $this->getJson(route('pos.transactions.data'));

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->map(fn ($id) => (int) $id)->all();

        $this->assertContains($txnA, $ids);
        $this->assertNotContains($txnB, $ids);
    }


    public function test_transaction_list_data_returns_note_and_excerpt(): void
    {
        $setting = $this->createSetting('BIZ POS TXN LIST NOTE');
        [$terminal, $location] = $this->createTerminalWithLocation($setting);
        $user = $this->createUserForSetting($setting, 'POS TXN LIST NOTE USER', [
            'pos.access',
            'pos.sell',
            'pos.sessions.open',
            'pos.transactions.save',
            'pos.transactions.view',
        ]);
        $this->openSession($setting, $terminal, $user);
        $this->actingAsInSetting($user, $setting);

        $product = $this->createStockedProduct($setting, $location, ['product_code' => 'SKU-TXN-LS-NOTE']);
        $this->postJson(route('pos.sell.cart.lines.store'), ['product_id' => $product->id, 'qty' => 1])
            ->assertOk();
        $transactionId = (int) $this->postJson(route('pos.sell.transactions.save-and-new'))
            ->json('transaction.id');

        $note = 'Kirim pagi <b>tanpa plastik</b> dan konfirmasi ulang sebelum barang keluar gudang utama.';
        PosTransaction::whereKey($transactionId)->update(['note' => "  Kirim pagi\n<b>tanpa plastik</b> dan konfirmasi ulang sebelum barang keluar gudang utama.  "]);

        $response = $this->getJson(route('pos.transactions.data'));

        $response->assertOk();
        $row = collect($response->json('data'))->firstWhere('id', $transactionId);

        $this->assertSame($note, $row['note']);
        $this->assertSame(Str::limit($note, 80), $row['note_excerpt']);
    }

    public function test_transaction_list_data_returns_null_note_fields_for_empty_note(): void
    {
        $setting = $this->createSetting('BIZ POS TXN LIST EMPTY NOTE');
        [$terminal, $location] = $this->createTerminalWithLocation($setting);
        $user = $this->createUserForSetting($setting, 'POS TXN LIST EMPTY NOTE USER', [
            'pos.access',
            'pos.sell',
            'pos.sessions.open',
            'pos.transactions.save',
            'pos.transactions.view',
        ]);
        $this->openSession($setting, $terminal, $user);
        $this->actingAsInSetting($user, $setting);

        $product = $this->createStockedProduct($setting, $location, ['product_code' => 'SKU-TXN-LS-NONOTE']);
        $this->postJson(route('pos.sell.cart.lines.store'), ['product_id' => $product->id, 'qty' => 1])
            ->assertOk();
        $transactionId = (int) $this->postJson(route('pos.sell.transactions.save-and-new'))
            ->json('transaction.id');

        $response = $this->getJson(route('pos.transactions.data'));

        $response->assertOk();
        $row = collect($response->json('data'))->firstWhere('id', $transactionId);

        $this->assertNull($row['note']);
        $this->assertNull($row['note_excerpt']);
    }

    public function test_transaction_list_data_requires_pos_transactions_view_permission(): void
    {
        $setting = $this->createSetting('BIZ POS TXN LIST PERM');
        $user = $this->createUserForSetting($setting, 'POS TXN LIST NO VIEW', [
            'pos.access',
        ]);

        $this->actingAsInSetting($user, $setting);
        $this->getJson(route('pos.transactions.data'))
            ->assertForbidden();
    }

    public function test_transaction_list_data_is_blocked_when_transactions_feature_is_disabled(): void
    {
        $setting = $this->createSetting('BIZ POS TXN LIST FLAG OFF');
        $setting->update(['pos_transactions_enabled' => false]);
        $user = $this->createUserForSetting($setting, 'POS TXN LIST FLAG OFF USER', [
            'pos.access',
            'pos.transactions.view',
        ]);

        $this->actingAsInSetting($user, $setting);
        $this->getJson(route('pos.transactions.data'))
            ->assertStatus(403)
            ->assertJsonPath('code', 'POS_TRANSACTIONS_DISABLED');
    }

    public function test_transaction_list_data_can_filter_by_status(): void
    {
        $setting = $this->createSetting('BIZ POS TXN LIST STATUS');
        [$terminal, $location] = $this->createTerminalWithLocation($setting);
        $user = $this->createUserForSetting($setting, 'POS TXN LIST STATUS USER', [
            'pos.access',
            'pos.sell',
            'pos.sessions.open',
            'pos.transactions.save',
            'pos.transactions.view',
        ]);
        $this->openSession($setting, $terminal, $user);
        $this->actingAsInSetting($user, $setting);

        $product = $this->createStockedProduct($setting, $location, ['product_code' => 'SKU-TXN-LS-003']);

        $this->postJson(route('pos.sell.cart.lines.store'), ['product_id' => $product->id, 'qty' => 1])
            ->assertOk();
        $draftId = (int) $this->postJson(route('pos.sell.transactions.save-and-new'))
            ->json('transaction.id');

        $this->postJson(route('pos.sell.cart.lines.store'), ['product_id' => $product->id, 'qty' => 1])
            ->assertOk();
        $cancelledId = (int) $this->postJson(route('pos.sell.transactions.save-and-new'))
            ->json('transaction.id');

        PosTransaction::whereKey($cancelledId)->update(['status' => PosTransaction::STATUS_CANCELLED]);

        $response = $this->getJson(route('pos.transactions.data', ['status' => ['DRAFT']]));

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->map(fn ($id) => (int) $id)->all();

        $this->assertContains($draftId, $ids);
        $this->assertNotContains($cancelledId, $ids);
    }

    public function test_transaction_list_page_renders_for_authorized_user(): void
    {
        $setting = $this->createSetting('BIZ POS TXN LIST PAGE');
        $user = $this->createUserForSetting($setting, 'POS TXN LIST PAGE USER', [
            'pos.access',
            'pos.transactions.view',
        ]);

        $this->actingAsInSetting($user, $setting);
        $this->get(route('pos.transactions.index'))
            ->assertOk()
            ->assertViewIs('pos::transactions.index')
            ->assertSee('Transaksi POS')
            ->assertSee('Catatan');
    }

    public function test_transaction_list_page_includes_client_bootstrap_script(): void
    {
        $setting = $this->createSetting('BIZ POS TXN LIST SCRIPT');
        $user = $this->createUserForSetting($setting, 'POS TXN LIST SCRIPT USER', [
            'pos.access',
            'pos.transactions.view',
        ]);

        $response = $this->actingAs($user)
            ->withSession(['setting_id' => $setting->id])
            ->get(route('pos.transactions.index'));

        $response->assertOk()
            ->assertSee('const dataEndpoint =', false)
            ->assertSee('loadRows();', false);
    }

    public function test_transaction_list_page_defaults_date_filters_to_today(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 3, 12, 10, 0, 0));

        try {
            $setting = $this->createSetting('BIZ POS TXN LIST DEFAULT DATE');
            $user = $this->createUserForSetting($setting, 'POS TXN LIST DEFAULT DATE USER', [
                'pos.access',
                'pos.transactions.view',
            ]);

            $response = $this->actingAs($user)
                ->withSession(['setting_id' => $setting->id])
                ->get(route('pos.transactions.index'));

            $response->assertOk()
                ->assertSee('id="pos-transaction-date-from" type="date" class="form-control" value="2026-03-12"', false)
                ->assertSee('id="pos-transaction-date-to" type="date" class="form-control" value="2026-03-12"', false);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_transaction_list_page_preserves_date_filters_from_query(): void
    {
        $setting = $this->createSetting('BIZ POS TXN LIST QUERY DATE');
        $user = $this->createUserForSetting($setting, 'POS TXN LIST QUERY DATE USER', [
            'pos.access',
            'pos.transactions.view',
        ]);

        $response = $this->actingAs($user)
            ->withSession(['setting_id' => $setting->id])
            ->get(route('pos.transactions.index', [
                'date_from' => '2026-03-01',
                'date_to' => '2026-03-15',
            ]));

        $response->assertOk()
            ->assertSee('id="pos-transaction-date-from" type="date" class="form-control" value="2026-03-01"', false)
            ->assertSee('id="pos-transaction-date-to" type="date" class="form-control" value="2026-03-15"', false);
    }

    public function test_transaction_list_data_can_filter_by_date_range(): void
    {
        $setting = $this->createSetting('BIZ POS TXN LIST DATE RANGE');
        [$terminal, $location] = $this->createTerminalWithLocation($setting);
        $user = $this->createUserForSetting($setting, 'POS TXN LIST DATE RANGE USER', [
            'pos.access',
            'pos.sell',
            'pos.sessions.open',
            'pos.transactions.save',
            'pos.transactions.view',
        ]);
        $this->openSession($setting, $terminal, $user);
        $this->actingAsInSetting($user, $setting);

        $product = $this->createStockedProduct($setting, $location, ['product_code' => 'SKU-TXN-LS-005']);

        $this->postJson(route('pos.sell.cart.lines.store'), ['product_id' => $product->id, 'qty' => 1])
            ->assertOk();
        $olderTransactionId = (int) $this->postJson(route('pos.sell.transactions.save-and-new'))
            ->json('transaction.id');

        $this->postJson(route('pos.sell.cart.lines.store'), ['product_id' => $product->id, 'qty' => 1])
            ->assertOk();
        $newerTransactionId = (int) $this->postJson(route('pos.sell.transactions.save-and-new'))
            ->json('transaction.id');

        $oldDate = Carbon::now()->subDays(5);
        $newDate = Carbon::now()->subDays(1);

        PosTransaction::whereKey($olderTransactionId)->update([
            'created_at' => $oldDate,
            'updated_at' => $oldDate,
        ]);
        PosTransaction::whereKey($newerTransactionId)->update([
            'created_at' => $newDate,
            'updated_at' => $newDate,
        ]);

        $response = $this->getJson(route('pos.transactions.data', [
            'date_from' => Carbon::now()->subDays(2)->format('Y-m-d'),
            'date_to' => Carbon::now()->format('Y-m-d'),
        ]));

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->map(fn ($id) => (int) $id)->all();

        $this->assertContains($newerTransactionId, $ids);
        $this->assertNotContains($olderTransactionId, $ids);
    }

    public function test_transaction_list_data_returns_invalid_date_range_error(): void
    {
        $setting = $this->createSetting('BIZ POS TXN LIST DATE INVALID');
        $user = $this->createUserForSetting($setting, 'POS TXN LIST DATE INVALID USER', [
            'pos.access',
            'pos.transactions.view',
        ]);

        $this->actingAsInSetting($user, $setting);
        $this->getJson(route('pos.transactions.data', [
            'date_from' => '2026-03-12',
            'date_to' => '2026-03-11',
        ]))
            ->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_DATE_RANGE');
    }

    public function test_transaction_detail_page_renders_for_authorized_user(): void
    {
        $setting = $this->createSetting('BIZ POS TXN DETAIL PAGE');
        [$terminal, $location] = $this->createTerminalWithLocation($setting);
        $user = $this->createUserForSetting($setting, 'POS TXN DETAIL USER', [
            'pos.access',
            'pos.sell',
            'pos.sessions.open',
            'pos.transactions.save',
            'pos.transactions.view',
        ]);
        $this->openSession($setting, $terminal, $user);
        $this->actingAsInSetting($user, $setting);

        $product = $this->createStockedProduct($setting, $location, ['product_code' => 'SKU-TXN-LS-004']);
        $this->postJson(route('pos.sell.cart.lines.store'), ['product_id' => $product->id, 'qty' => 1])
            ->assertOk();

        $transactionId = (int) $this->postJson(route('pos.sell.transactions.save-and-new'))
            ->json('transaction.id');

        $this->get(route('pos.transactions.show', ['transaction' => $transactionId]))
            ->assertOk()
            ->assertViewIs('pos::transactions.show');

        // Safe same-origin return_to is preserved; external URLs fall back to index route
        $safeReturn = '/pos/transactions?q=drill&date_mode=all&page=2';
        $this->get(route('pos.transactions.show', ['transaction' => $transactionId, 'return_to' => $safeReturn]))
            ->assertOk()
            ->assertViewHas('backUrl', $safeReturn);

        $this->get(route('pos.transactions.show', ['transaction' => $transactionId, 'return_to' => 'https://evil.example/pos/transactions']))
            ->assertOk()
            ->assertViewHas('backUrl', route('pos.transactions.index'));

        $this->get(route('pos.transactions.show', ['transaction' => $transactionId, 'return_to' => '//evil.example/pos/transactions']))
            ->assertOk()
            ->assertViewHas('backUrl', route('pos.transactions.index'));
    }

    public function test_transaction_list_page_renders_search_controls_drawer_and_operator_guidance(): void
    {
        $setting = $this->createSetting('BIZ POS TXN LIST UI');
        $user = $this->createUserForSetting($setting, 'POS TXN LIST UI USER', [
            'pos.access',
            'pos.transactions.view',
        ]);

        $this->actingAsInSetting($user, $setting);
        $this->get(route('pos.transactions.index'))
            ->assertOk()
            ->assertSee('Kata Kunci')
            ->assertSee('placeholder="Kode transaksi, no. struk, pelanggan, catatan, produk, paket..."', false)
            ->assertSee('Barcode / Nomor Seri')
            ->assertSee('Batasi tanggal')
            ->assertSee('Dibuat')
            ->assertSee('Semua tanggal')
            ->assertSee('id="pos-transaction-per-page"', false)
            ->assertSee('id="pos-transaction-page-numbers"', false)
            ->assertSee('id="pos-transaction-page-jump-input"', false)
            ->assertSee('id="pos-transaction-page-jump-btn"', false)
            ->assertSee('pos-btn-primary', false)
            ->assertSee('pos-btn-secondary', false)
            ->assertSee('pos-btn-danger', false)
            ->assertDontSee('line_meta')
            ->assertDontSee('JSON_EXTRACT');
    }

    public function test_transaction_list_data_rejects_invalid_filter_shapes_modes_and_ids(): void
    {
        $setting = $this->createSetting('BIZ POS TXN LIST VALIDATION');
        $user = $this->createUserForSetting($setting, 'POS TXN LIST VALIDATION USER', [
            'pos.access',
            'pos.transactions.view',
        ]);

        $this->actingAsInSetting($user, $setting);

        $this->getJson(route('pos.transactions.data', ['date_mode' => 'weekly']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date_mode']);

        $this->getJson(route('pos.transactions.data', ['customer_ids' => '123']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer_ids']);

        $this->getJson(route('pos.transactions.data', ['product_ids' => [0]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['product_ids.0']);

        $this->getJson(route('pos.transactions.data', ['category_ids' => ['abc']]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['category_ids.0']);

        $this->getJson(route('pos.transactions.data', ['status' => ['UNKNOWN']]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status.0']);

        $this->getJson(route('pos.transactions.data', ['date_mode' => 'range']))
            ->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_DATE_RANGE');
    }

    public function test_transaction_list_data_date_modes_respect_created_at_and_ignore_stale_bounds(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 3, 12, 14, 0, 0));

        try {
            $setting = $this->createSetting('BIZ POS TXN LIST DATE MODES');
            [$terminal] = $this->createTerminalWithLocation($setting);
            $user = $this->createUserForSetting($setting, 'POS TXN LIST DATE MODES USER', [
                'pos.access',
                'pos.transactions.view',
            ]);
            $session = $this->openSession($setting, $terminal, $user);

            $yesterdayCreated = PosTransaction::create([
                'setting_id' => $setting->id,
                'code' => 'DOC-TXN-YESTERDAY',
                'status' => PosTransaction::STATUS_COMPLETED,
                'created_by' => $user->id,
                'owner_user_id' => $user->id,
                'last_saved_by' => $user->id,
                'source_pos_session_id' => $session->id,
                'snapshot_totals' => ['grand_total' => 50000],
            ]);
            PosTransaction::whereKey($yesterdayCreated->id)->update([
                'created_at' => Carbon::create(2026, 3, 11, 16, 30, 0),
                'updated_at' => Carbon::create(2026, 3, 12, 9, 15, 0),
            ]);

            $todayCreated = PosTransaction::create([
                'setting_id' => $setting->id,
                'code' => 'DOC-TXN-TODAY',
                'status' => PosTransaction::STATUS_DRAFT,
                'created_by' => $user->id,
                'owner_user_id' => $user->id,
                'last_saved_by' => $user->id,
                'source_pos_session_id' => $session->id,
                'snapshot_totals' => ['grand_total' => 25000],
            ]);
            PosTransaction::whereKey($todayCreated->id)->update([
                'created_at' => Carbon::create(2026, 3, 12, 8, 0, 0),
                'updated_at' => Carbon::create(2026, 3, 12, 8, 5, 0),
            ]);

            $this->actingAsInSetting($user, $setting);

            // date_mode=today excludes yesterday-created (even though updated today) and ignores stale bounds
            $todayRes = $this->getJson(route('pos.transactions.data', [
                'date_mode' => 'today',
                'date_from' => '2026-03-01',
                'date_to' => '2026-03-10',
            ]));
            $todayRes->assertOk()
                ->assertJsonPath('meta.date_mode', 'today');
            $todayIds = collect($todayRes->json('data'))->pluck('id')->all();
            $this->assertContains($todayCreated->id, $todayIds);
            $this->assertNotContains($yesterdayCreated->id, $todayIds);

            // date_mode=all ignores stale bounds and exposes accurate created_at + updated_at
            $allRes = $this->getJson(route('pos.transactions.data', [
                'date_mode' => 'all',
                'date_from' => '2026-03-12',
                'date_to' => '2026-03-12',
            ]));
            $allRes->assertOk()
                ->assertJsonPath('meta.date_mode', 'all');
            $allRows = collect($allRes->json('data'));
            $this->assertContains($todayCreated->id, $allRows->pluck('id')->all());
            $this->assertContains($yesterdayCreated->id, $allRows->pluck('id')->all());

            $yesterdayRow = $allRows->firstWhere('id', $yesterdayCreated->id);
            $this->assertSame(
                Carbon::create(2026, 3, 11, 16, 30, 0)->toIso8601String(),
                $yesterdayRow['created_at']
            );
            $this->assertSame(
                Carbon::create(2026, 3, 12, 9, 15, 0)->toIso8601String(),
                $yesterdayRow['updated_at']
            );

            // Explicit today range preserves range mode
            $explicitTodayRes = $this->getJson(route('pos.transactions.data', [
                'date_mode' => 'range',
                'date_from' => '2026-03-12',
                'date_to' => '2026-03-12',
            ]));
            $explicitTodayRes->assertOk()
                ->assertJsonPath('meta.date_mode', 'range');
            $explicitIds = collect($explicitTodayRes->json('data'))->pluck('id')->all();
            $this->assertContains($todayCreated->id, $explicitIds);
            $this->assertNotContains($yesterdayCreated->id, $explicitIds);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_transaction_list_page_bootstrap_distinguishes_today_all_and_explicit_range(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 3, 12, 10, 0, 0));

        try {
            $setting = $this->createSetting('BIZ POS TXN LIST BOOTSTRAP');
            $user = $this->createUserForSetting($setting, 'POS TXN LIST BOOTSTRAP USER', [
                'pos.access',
                'pos.transactions.view',
            ]);
            $this->actingAsInSetting($user, $setting);

            // Bare visit => today, range disabled
            $this->get(route('pos.transactions.index'))
                ->assertOk()
                ->assertViewHas('listBootstrap', function (array $bootstrap) {
                    return $bootstrap['criteria']['date_mode'] === 'today'
                        && $bootstrap['criteria']['date_range_enabled'] === false;
                });

            // Whitespace-only keyword (including Unicode NBSP / ideographic space) => still today
            foreach (['   ', "\u{00A0}", "\u{00A0}\u{3000} "] as $ws) {
                $this->get(route('pos.transactions.index', ['q' => $ws]))
                    ->assertOk()
                    ->assertViewHas('listBootstrap', function (array $bootstrap) {
                        return $bootstrap['criteria']['date_mode'] === 'today'
                            && $bootstrap['criteria']['q'] === ''
                            && $bootstrap['criteria']['date_range_enabled'] === false;
                    });
            }

            // Status filter without explicit range => all dates
            $this->get(route('pos.transactions.index', ['status' => ['DRAFT']]))
                ->assertOk()
                ->assertViewHas('listBootstrap', function (array $bootstrap) {
                    return $bootstrap['criteria']['date_mode'] === 'all'
                        && $bootstrap['criteria']['status'] === ['DRAFT']
                        && $bootstrap['criteria']['date_range_enabled'] === false;
                });

            // Status filter with explicit today range => range remains restrictive
            $this->get(route('pos.transactions.index', [
                'status' => ['DRAFT'],
                'date_mode' => 'range',
                'date_from' => '2026-03-12',
                'date_to' => '2026-03-12',
            ]))
                ->assertOk()
                ->assertViewHas('listBootstrap', function (array $bootstrap) {
                    return $bootstrap['criteria']['date_mode'] === 'range'
                        && $bootstrap['criteria']['status'] === ['DRAFT']
                        && $bootstrap['criteria']['date_range_enabled'] === true
                        && $bootstrap['criteria']['date_from'] === '2026-03-12'
                        && $bootstrap['criteria']['date_to'] === '2026-03-12';
                });

            // Historical search without explicit range => all
            $this->get(route('pos.transactions.index', ['q' => 'drill']))
                ->assertOk()
                ->assertViewHas('listBootstrap', function (array $bootstrap) {
                    return $bootstrap['criteria']['date_mode'] === 'all'
                        && $bootstrap['criteria']['q'] === 'drill'
                        && $bootstrap['criteria']['date_range_enabled'] === false;
                });

            // Explicit today range => range enabled
            $this->get(route('pos.transactions.index', [
                'date_mode' => 'range',
                'date_from' => '2026-03-12',
                'date_to' => '2026-03-12',
            ]))
                ->assertOk()
                ->assertViewHas('listBootstrap', function (array $bootstrap) {
                    return $bootstrap['criteria']['date_mode'] === 'range'
                        && $bootstrap['criteria']['date_range_enabled'] === true
                        && $bootstrap['criteria']['date_from'] === '2026-03-12'
                        && $bootstrap['criteria']['date_to'] === '2026-03-12'
                        && $bootstrap['bootstrap_error'] === null;
                });

            // Open-ended end-only range preserves empty start bound
            $this->get(route('pos.transactions.index', [
                'date_mode' => 'range',
                'date_to' => '2026-03-01',
            ]))
                ->assertOk()
                ->assertViewHas('listBootstrap', function (array $bootstrap) {
                    return $bootstrap['criteria']['date_mode'] === 'range'
                        && $bootstrap['criteria']['date_range_enabled'] === true
                        && $bootstrap['criteria']['date_from'] === null
                        && $bootstrap['criteria']['date_to'] === '2026-03-01'
                        && $bootstrap['default_date_from'] === ''
                        && $bootstrap['default_date_to'] === '2026-03-01'
                        && $bootstrap['bootstrap_error'] === null;
                });
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_transaction_list_page_bootstrap_rejects_malformed_url_criteria_and_enforces_255_char_identity_limit(): void
    {
        $setting = $this->createSetting('BIZ POS TXN LIST URL VALID');
        $user = $this->createUserForSetting($setting, 'POS TXN LIST URL VALID USER', [
            'pos.access',
            'pos.transactions.view',
        ]);
        $this->actingAsInSetting($user, $setting);

        // Scalar product_ids=7 must report bootstrap_error instead of silently dropping product filter
        $this->get(route('pos.transactions.index', ['product_ids' => '7']))
            ->assertOk()
            ->assertViewHas('listBootstrap', fn (array $b) => $b['bootstrap_error'] !== null);

        // Float product_ids[]=42.9 must report bootstrap_error instead of coercing to 42
        $this->get(route('pos.transactions.index', ['product_ids' => ['42.9']]))
            ->assertOk()
            ->assertViewHas('listBootstrap', fn (array $b) => $b['bootstrap_error'] !== null);

        // Invalid status enum must report bootstrap_error
        $this->get(route('pos.transactions.index', ['status' => ['INVALID_STATUS']]))
            ->assertOk()
            ->assertViewHas('listBootstrap', fn (array $b) => $b['bootstrap_error'] !== null);

        // 255-char valid serial is preserved without truncation
        $serial255 = 'SN-' . str_repeat('A', 252);
        $this->get(route('pos.transactions.index', ['identity' => $serial255]))
            ->assertOk()
            ->assertViewHas('listBootstrap', function (array $b) use ($serial255) {
                return $b['bootstrap_error'] === null
                    && $b['criteria']['identity'] === $serial255
                    && $b['criteria']['date_mode'] === 'all';
            });

        // 256-char identity reports bootstrap_error instead of truncating
        $serial256 = 'SN-' . str_repeat('A', 253);
        $this->get(route('pos.transactions.index', ['identity' => $serial256]))
            ->assertOk()
            ->assertViewHas('listBootstrap', fn (array $b) => $b['bootstrap_error'] !== null);

        // Invalid per_page values are rejected on both page bootstrap and data endpoint
        foreach (['0', '15', '200', 'abc'] as $invalidPerPage) {
            $this->get(route('pos.transactions.index', ['per_page' => $invalidPerPage]))
                ->assertOk()
                ->assertViewHas('listBootstrap', fn (array $b) => $b['bootstrap_error'] !== null);

            $this->getJson(route('pos.transactions.data', ['per_page' => $invalidPerPage]))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['per_page']);
        }
    }

    public function test_transaction_list_pagination_supports_per_page_navigation_out_of_range_and_url_restoration(): void
    {
        $setting = $this->createSetting('BIZ POS TXN PAGINATION');
        [$terminal] = $this->createTerminalWithLocation($setting);
        $user = $this->createUserForSetting($setting, 'POS TXN PAGINATION USER', [
            'pos.access',
            'pos.transactions.view',
        ]);
        $session = $this->openSession($setting, $terminal, $user);

        for ($i = 1; $i <= 25; $i++) {
            PosTransaction::create([
                'setting_id' => $setting->id,
                'code' => sprintf('DOC-PAG-%03d', $i),
                'status' => PosTransaction::STATUS_COMPLETED,
                'created_by' => $user->id,
                'owner_user_id' => $user->id,
                'last_saved_by' => $user->id,
                'source_pos_session_id' => $session->id,
                'snapshot_totals' => ['grand_total' => 10000 * $i],
            ]);
        }

        $this->actingAsInSetting($user, $setting);

        // Default per_page is 20
        $defaultRes = $this->getJson(route('pos.transactions.data', ['date_mode' => 'all']));
        $defaultRes->assertOk()
            ->assertJsonPath('pagination.per_page', 20)
            ->assertJsonPath('pagination.current_page', 1)
            ->assertJsonPath('pagination.last_page', 2)
            ->assertJsonPath('pagination.total', 25)
            ->assertJsonCount(20, 'data');

        // per_page=10 across pages 1, 2, 3
        $page2Res = $this->getJson(route('pos.transactions.data', ['date_mode' => 'all', 'per_page' => 10, 'page' => 2]));
        $page2Res->assertOk()
            ->assertJsonPath('pagination.per_page', 10)
            ->assertJsonPath('pagination.current_page', 2)
            ->assertJsonPath('pagination.last_page', 3)
            ->assertJsonPath('pagination.total', 25)
            ->assertJsonCount(10, 'data');

        $page3Res = $this->getJson(route('pos.transactions.data', ['date_mode' => 'all', 'per_page' => 10, 'page' => 3]));
        $page3Res->assertOk()
            ->assertJsonPath('pagination.current_page', 3)
            ->assertJsonCount(5, 'data');

        // Out-of-range page returns empty data with accurate last_page and total
        $outOfRangeRes = $this->getJson(route('pos.transactions.data', ['date_mode' => 'all', 'per_page' => 10, 'page' => 9]));
        $outOfRangeRes->assertOk()
            ->assertJsonPath('pagination.current_page', 9)
            ->assertJsonPath('pagination.last_page', 3)
            ->assertJsonPath('pagination.total', 25)
            ->assertJsonCount(0, 'data');

        // per_page=50 and per_page=100 are accepted
        $this->getJson(route('pos.transactions.data', ['date_mode' => 'all', 'per_page' => 50]))
            ->assertOk()
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('pagination.last_page', 1)
            ->assertJsonCount(25, 'data');

        $this->getJson(route('pos.transactions.data', ['date_mode' => 'all', 'per_page' => 100]))
            ->assertOk()
            ->assertJsonPath('pagination.per_page', 100);

        // URL bootstrap restores page and per_page together with criteria
        $this->get(route('pos.transactions.index', [
            'q' => 'DOC-PAG',
            'date_mode' => 'all',
            'page' => 2,
            'per_page' => 10,
        ]))
            ->assertOk()
            ->assertViewHas('listBootstrap', function (array $b) {
                return $b['bootstrap_error'] === null
                    && $b['page'] === 2
                    && $b['per_page'] === 10
                    && $b['criteria']['q'] === 'DOC-PAG'
                    && $b['criteria']['date_mode'] === 'all';
            });

        // Detail return preserves page and per_page in safe return_to
        $txn = PosTransaction::query()->where('setting_id', $setting->id)->firstOrFail();
        $returnUrl = '/pos/transactions?q=DOC-PAG&date_mode=all&page=2&per_page=10';
        $this->get(route('pos.transactions.show', ['transaction' => $txn->id, 'return_to' => $returnUrl]))
            ->assertOk()
            ->assertViewHas('backUrl', $returnUrl);
    }
}
