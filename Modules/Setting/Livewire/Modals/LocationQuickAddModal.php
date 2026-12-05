<?php

namespace Modules\Setting\Livewire\Modals;

use Livewire\Attributes\Locked;
use Livewire\Component;
use Modules\Setting\Entities\Location;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;

class LocationQuickAddModal extends Component
{
    public $showModal = false;
    public $name = '';

    #[Locked]
    public ?int $selectedSettingId = null;

    protected $listeners = [
        'openLocationModal' => 'openModal'
    ];

    protected function rules()
    {
        $targetSettingId = $this->resolveAuthorizedTargetSettingId();

        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('locations', 'name')->where('setting_id', $targetSettingId),
            ],
        ];
    }

    protected function validationAttributes()
    {
        return [
            'name' => 'nama lokasi',
        ];
    }

    public function openModal()
    {
        $this->resetForm();
        $this->showModal = true;
    }

    public function closeModal()
    {
        $this->showModal = false;
        $this->resetForm();
    }

    public function save()
    {
        $targetSettingId = $this->resolveAuthorizedTargetSettingId();
        $this->validate();

        $location = \Illuminate\Support\Facades\DB::transaction(function () use ($targetSettingId) {
            return Location::create([
                'name' => $this->name,
                'setting_id' => $targetSettingId,
            ]);
        });

        $this->dispatch('locationCreated', [
            'id' => $location->id,
            'name' => $location->name
        ]);

        session()->flash('success', 'Lokasi berhasil ditambahkan.');

        $this->closeModal();
    }

    private function resolveAuthorizedTargetSettingId(): int
    {
        if (is_null($this->selectedSettingId)) {
            return (int) (session('setting_id') ?? 1);
        }

        $user = auth()->user();
        if (! $user || ! app(\App\Support\Documents\DocumentBusinessAuthority::class)->canAccessBusiness($user, $this->selectedSettingId)) {
            abort(403, 'Anda tidak memiliki akses untuk menambah lokasi pada bisnis ini.');
        }

        return $this->selectedSettingId;
    }

    private function resetForm()
    {
        $this->name = '';
        $this->resetValidation();
    }

    public function render()
    {
        return view('livewire.modals.location-quick-add-modal');
    }
}
