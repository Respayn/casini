<?php

namespace App\Repositories;

use App\Data\ClientData;
use App\Models\Client;
use App\Models\Payment;
use App\Models\Project;
use App\Models\Report;
use App\Repositories\Interfaces\RepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ClientRepository extends EloquentRepository implements RepositoryInterface
{
    public function model()
    {
        return Client::class;
    }

    public function all(array $with = ['manager.roles'])
    {
        $clients = Client::with($with)->get();

        return ClientData::collect($clients);
    }

    public function find(int $id): ?ClientData
    {
        $client = Client::with('manager.roles')->find($id);

        if ($client) {
            return ClientData::from($client);
        }

        return null;
    }

    public function findBy(string $column, mixed $value)
    {
        return ClientData::from($this->model->where($column, $value)->get());

    }

    public function findModel(int $clientId): ?Client
    {
        return Client::query()->find($clientId);
    }

    /**
     * @return Collection<int, Project>
     */
    public function getClientProjects(int $clientId): Collection
    {
        return Project::query()
            ->where('client_id', $clientId)
            ->orderBy('name')
            ->get();
    }

    public function findClientProjectWithIntegration(int $clientId, string $integrationCode): ?Project
    {
        return Project::query()
            ->where('client_id', $clientId)
            ->where('is_active', true)
            ->whereHas('integrations', fn (Builder $query) => $query
                ->where('code', $integrationCode)
                ->where('integration_project.is_enabled', true))
            ->orderBy('id')
            ->first();
    }

    /**
     * Активные клиенто-проекты с включенной интеграцией: один запрос на пачку клиентов.
     *
     * @param  list<int>  $clientIds
     * @return Collection<int, Project> keyed by client_id
     */
    public function getActiveProjectsWithIntegrationForClients(array $clientIds, string $integrationCode): Collection
    {
        if ($clientIds === []) {
            return collect();
        }

        return Project::query()
            ->whereIn('client_id', $clientIds)
            ->where('is_active', true)
            ->whereHas('integrations', fn (Builder $query) => $query
                ->where('code', $integrationCode)
                ->where('integration_project.is_enabled', true))
            ->orderBy('id')
            ->get()
            ->groupBy('client_id')
            ->map(fn (Collection $projects) => $projects->first());
    }

    /**
     * @param  int|null  $visibleForUserId  null - все клиенты агентства
     * @return Collection<int, Client>
     */
    public function getVisibleClients(?int $visibleForUserId): Collection
    {
        return Client::query()
            ->when($visibleForUserId !== null, fn (Builder $query) => $this->applyVisibleFor($query, $visibleForUserId))
            ->orderBy('name')
            ->get();
    }

    public function isClientVisibleFor(int $clientId, ?int $visibleForUserId): bool
    {
        return Client::query()
            ->whereKey($clientId)
            ->when($visibleForUserId !== null, fn (Builder $query) => $this->applyVisibleFor($query, $visibleForUserId))
            ->exists();
    }

    /**
     * Свои клиенты: менеджер клиента или специалист его проекта. Клиент без менеджера (неузнанный ИНН) виден всем.
     */
    public function applyVisibleFor(Builder $client, int $userId): void
    {
        $client->where(fn (Builder $query) => $query
            ->whereNull('manager_id')
            ->orWhere('manager_id', $userId)
            ->orWhereHas('projects', fn (Builder $project) => $project->where('specialist_id', $userId)));
    }

    public function hasProjects(int $clientId): bool
    {
        return Project::query()->where('client_id', $clientId)->exists();
    }

    public function hasPayments(int $clientId): bool
    {
        return Payment::withTrashed()->where('client_id', $clientId)->exists();
    }

    public function hasReports(int $clientId): bool
    {
        return Report::query()->where('client_id', $clientId)->exists();
    }

    public function deleteById(int $clientId): void
    {
        Client::query()->findOrFail($clientId)->delete();
    }
}
