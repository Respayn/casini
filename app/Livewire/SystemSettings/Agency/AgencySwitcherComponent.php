<?php

namespace App\Livewire\SystemSettings\Agency;

use App\Services\AgencySettingsService;
use App\Support\SystemSettingsSectionPermissions;
use App\Support\UserProfileAccess;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Spatie\Permission\Exceptions\UnauthorizedException;

class AgencySwitcherComponent extends Component
{
    public array $agencies = [];

    public $selectedAgencyId = null;

    public $isSuperAdmin = false;

    protected $listeners = ['agenciesUpdated' => 'refreshAgencies', 'agencyCreated' => 'refreshAgencies', 'createIfNotSelected' => 'createIfNotSelected'];

    public function mount(AgencySettingsService $agencySettingsService)
    {
        $this->refreshAgencies();

        [$this->selectedAgencyId, $this->agencies] = $agencySettingsService->getActualAgencyIdWithList();
    }

    public function refreshAgencies($newAgencyId = null)
    {
        $user = auth()->user();
        $this->agencies = $user->agencies()->get()->map(function ($agency) {
            return [
                'id' => $agency->id,
                'name' => $agency->name,
            ];
        })->toArray();
        $this->isSuperAdmin = UserProfileAccess::actorHasAdminRole($user);

        if ($newAgencyId) {
            $this->changeAgency($newAgencyId);
        } elseif (! $this->selectedAgencyId && isset($this->agencies[0]['id'])) {
            $this->selectedAgencyId = $this->agencies[0]['id'];
        }
    }

    public function createIfNotSelected()
    {
        if (empty($this->selectedAgencyId)) {
            return $this->dispatch('modal-show', name: 'agency-modal');
        }

        return redirect()->route('system-settings.agency');
    }

    public function updatedSelectedAgencyId($value)
    {
        $agencyId = is_numeric($value) ? (int) $value : null;

        if (! UserProfileAccess::actorCanManageAgency($agencyId, Auth::user())) {
            throw UnauthorizedException::forPermissions(
                SystemSettingsSectionPermissions::editPermissionNames(
                    SystemSettingsSectionPermissions::agency()
                )
            );
        }

        session(['current_agency_id' => $agencyId]);
        $this->dispatch('agenciesUpdated');

        return redirect(request()->header('referer'));
    }

    public function changeAgency($value)
    {
        $this->selectedAgencyId = $value;
        $this->updatedSelectedAgencyId($value);
    }

    /**
     * Get the view / contents that represent the component.
     */
    public function render(): View|Closure|string
    {
        return view('livewire.system-settings.agency.switcher');
    }
}
