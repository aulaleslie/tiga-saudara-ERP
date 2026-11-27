<?php

namespace Modules\Setting\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Currency\Entities\Currency;
use Modules\Setting\Entities\Location;
use Modules\Setting\Entities\Setting;
use Modules\Setting\Livewire\LocationSearchDropdown;
use Tests\TestCase;

class LocationSearchDropdownErrorStateTest extends TestCase
{
    use RefreshDatabase;

    protected Setting $setting;
    protected Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        $currency = Currency::create([
            'currency_name' => 'Rupiah',
            'code' => 'IDR',
            'symbol' => 'Rp',
            'thousand_separator' => '.',
            'decimal_separator' => ',',
            'exchange_rate' => 1,
        ]);

        $this->setting = Setting::create([
            'company_name' => 'Test Company',
            'company_email' => 'company@example.com',
            'company_phone' => '0800000000',
            'default_currency_id' => $currency->id,
            'default_currency_position' => 'left',
            'notification_email' => 'notify@example.com',
            'footer_text' => 'Footer',
            'company_address' => 'Street 1',
        ]);

        $this->location = Location::create([
            'setting_id' => $this->setting->id,
            'name' => 'Main Warehouse',
            'is_consignment' => false,
        ]);

        $user = User::factory()->create();
        $this->actingAs($user);
        session(['setting_id' => $this->setting->id]);
    }

    public function test_set_client_error_displays_invalid_state_and_select_clears_it(): void
    {
        Livewire::test(LocationSearchDropdown::class, [
            'name' => 'location_id',
            'consignmentFilter' => 'standard',
        ])
            ->assertDontSee('is-invalid')
            ->assertDontSee('Lokasi wajib dipilih.')
            ->call('setClientError', 'Lokasi wajib dipilih.')
            ->assertSet('localError', 'Lokasi wajib dipilih.')
            ->assertSee('is-invalid')
            ->assertSee('Lokasi wajib dipilih.')
            ->call('select', $this->location->id)
            ->assertSet('selected', $this->location->id)
            ->assertSet('localError', null)
            ->assertDontSee('is-invalid')
            ->assertDontSee('Lokasi wajib dipilih.');
    }

    public function test_select_clears_mount_time_server_error_display(): void
    {
        Livewire::test(LocationSearchDropdown::class, [
            'name' => 'location_id',
            'consignmentFilter' => 'standard',
            'error' => 'Lokasi wajib dipilih.',
        ])
            ->assertSee('is-invalid')
            ->assertSee('Lokasi wajib dipilih.')
            ->call('select', $this->location->id)
            ->assertSet('selected', $this->location->id)
            ->assertSet('serverErrorDismissed', true)
            ->assertDontSee('is-invalid')
            ->assertDontSee('Lokasi wajib dipilih.');
    }

    public function test_default_caller_without_error_remains_unchanged(): void
    {
        Livewire::test(LocationSearchDropdown::class, [
            'name' => 'location_id',
        ])
            ->assertSet('localError', null)
            ->assertSet('serverErrorDismissed', false)
            ->assertDontSee('is-invalid')
            ->call('select', $this->location->id)
            ->assertSet('selected', $this->location->id)
            ->assertDontSee('is-invalid');
    }
}
