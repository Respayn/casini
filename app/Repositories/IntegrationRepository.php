<?php

namespace App\Repositories;

use App\Data\Integrations\IntegrationData;
use App\Data\ProjectForm\ProjectIntegrationData;
use App\Models\Integration;
use App\Models\IntegrationProject;
use App\Repositories\Interfaces\IntegrationRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class IntegrationRepository extends EloquentRepository implements IntegrationRepositoryInterface
{
    public function model()
    {
        return Integration::class;
    }

    public function all(array $with = [])
    {
        $query = $this->queryWith($with);

        return IntegrationData::collect($query->get());
    }

    public function find(int $id)
    {
        return IntegrationData::from($this->model->find($id));
    }

    public function findBy(string $column, mixed $value)
    {
        return IntegrationData::collect($this->model->where($column, $value)->get());
    }

    /**
     * @return Collection<ProjectIntegrationData>
     */
    public function getAllIntegrationsSettingsForProject(int $projectId): Collection
    {
        $integrationSettings = IntegrationProject::where('project_id', $projectId)
            ->with('integration')
            ->get()
            ->map(function ($setting) {
                $integrationData = new ProjectIntegrationData;
                $integrationData->integration = IntegrationData::from($setting->integration);
                $integrationData->settings = $this->normalizeSettings($setting->settings);
                $integrationData->isEnabled = $setting->is_enabled;

                return $integrationData;
            });

        return collect($integrationSettings);
    }

    public function saveIntegrationSettings(array $attributes)
    {
        IntegrationProject::updateOrCreate(
            [
                'integration_id' => $attributes['integration_id'],
                'project_id' => $attributes['project_id'],
            ],
            [
                'is_enabled' => $attributes['is_enabled'],
                'settings' => collect($attributes['settings'])->toArray(),
            ]
        );
    }

    public function removeIntegrationSettingsForProject(int $projectId)
    {
        IntegrationProject::where('project_id', $projectId)->delete();
    }

    public function getActiveCallibriIntegration(int $projectId): IntegrationProject
    {
        $integration = Integration::where('code', 'callibri')->first();

        $projectIntegration = IntegrationProject::where([
            'project_id' => $projectId,
            'integration_id' => $integration->id,
            'is_enabled' => true,
        ])->first();

        if (! $projectIntegration) {
            throw new \RuntimeException(
                "Callibri integration not configured for project $projectId"
            );
        }

        return $projectIntegration;
    }

    /**
     * Summary of getActiveIntegrationsMappedByProjects
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, \Illuminate\Database\Eloquent\Collection<int, IntegrationProject>>
     */
    public function getActiveIntegrationsMappedByProjects(array|Collection $projectIds): Collection
    {
        if (is_array($projectIds)) {
            $projectIds = collect($projectIds);
        }

        $activeIntegrations = IntegrationProject::with('integration')
            ->where('is_enabled', true)
            ->whereIn('project_id', $projectIds)
            ->get();

        return $activeIntegrations->mapToGroups(function (IntegrationProject $item) {
            $projectIntegrationData = new ProjectIntegrationData;
            $projectIntegrationData->integration = IntegrationData::from($item->integration);
            $projectIntegrationData->settings = $this->normalizeSettings($item->settings);
            $projectIntegrationData->isEnabled = $item->is_enabled;

            return [$item->project_id => $projectIntegrationData];
        });
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, IntegrationProject>
     */
    public function getEnabledProjectIntegrationsByCode(string $code): Collection
    {
        return $this->enabledProjectIntegrationsQuery($code)->get();
    }

    public function findEnabledProjectIntegration(int $projectId, string $code, bool $forUpdate = false): ?IntegrationProject
    {
        return $this->enabledProjectIntegrationsQuery($code)
            ->where('project_id', $projectId)
            ->when($forUpdate, fn (Builder $query) => $query->lockForUpdate())
            ->first();
    }

    public function findProjectIntegrationByCode(int $projectId, string $code): ?IntegrationProject
    {
        return IntegrationProject::query()
            ->where('project_id', $projectId)
            ->whereHas('integration', fn (Builder $query) => $query->where('code', $code))
            ->first();
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutator
     */
    public function mutateProjectIntegrationSettings(int $projectId, string $code, callable $mutator): void
    {
        $row = $this->findProjectIntegrationByCode($projectId, $code);

        if ($row === null) {
            return;
        }

        $settings = is_array($row->settings) ? $row->settings : [];
        $row->settings = $mutator($settings);
        $row->save();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function projectIntegrationSettingsByIntegrationId(int $projectId): array
    {
        return IntegrationProject::query()
            ->where('project_id', $projectId)
            ->get()
            ->mapWithKeys(function (IntegrationProject $row): array {
                $settings = is_array($row->settings) ? $row->settings : [];

                return [(int) $row->integration_id => $settings];
            })
            ->all();
    }

    private function enabledProjectIntegrationsQuery(string $code): Builder
    {
        return IntegrationProject::query()
            ->with(['integration', 'project.specialist.agencies'])
            ->where('is_enabled', true)
            ->whereHas('integration', fn (Builder $query) => $query->where('code', $code));
    }

    /**
     * @return array<string, mixed>
     */
    public function normalizeSettings(mixed $settings): array
    {
        if (is_array($settings)) {
            return $settings;
        }

        if (! is_string($settings) || $settings === '') {
            return [];
        }

        $decoded = json_decode($settings, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return [];
        }

        if (is_string($decoded)) {
            $decoded = json_decode($decoded, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                return [];
            }
        }

        return is_array($decoded) ? $decoded : [];
    }
}
