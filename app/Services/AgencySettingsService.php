<?php

namespace App\Services;

use App\Data\AgencyData;
use App\Livewire\Forms\SystemSettings\Agency\AgencySettingsForm;
use App\Repositories\Interfaces\AgencyRepositoryInterface;
use App\Support\UserProfileAccess;
use Illuminate\Support\Facades\Auth;

class AgencySettingsService
{
    public function __construct(
        protected AgencyRepositoryInterface $repository
    ) {}

    public function getAgency(int $id): AgencyData
    {
        return $this->repository->getAgency($id);
    }

    public function saveAgency(AgencySettingsForm|AgencyData $data): void
    {
        $this->repository->saveAgency($data);
    }

    public function createAgency(AgencySettingsForm|AgencyData $form): AgencyData
    {
        return $this->repository->createAgency($form);
    }

    public function getActualAgencyId()
    {
        [$selectedAgencyId] = $this->getActualAgencyIdWithList();

        return $selectedAgencyId;
    }

    public function getActualAgencyIdWithList(): array
    {
        $user = Auth::user();

        $agencies = $user->agencies()->get()->map(function ($agency) {
            return [
                'id' => $agency->id,
                'name' => $agency->name,
            ];
        })->toArray();

        $sessionAgencyId = session('current_agency_id');
        $candidateAgencyId = is_numeric($sessionAgencyId) ? (int) $sessionAgencyId : null;

        if ($candidateAgencyId !== null && UserProfileAccess::actorCanManageAgency($candidateAgencyId, $user)) {
            $selectedAgencyId = $candidateAgencyId;
        } else {
            $selectedAgencyId = isset($agencies[0]['id']) ? (int) $agencies[0]['id'] : null;
        }

        session(['current_agency_id' => $selectedAgencyId]);

        return [$selectedAgencyId, array_slice($agencies, 0, 1)];
    }
}
