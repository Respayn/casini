<?php

namespace App\Livewire\Statistics;

use App\Data\Statistics\StatisticsReportQueryData;
use App\Data\TableReportColumnData;
use App\Data\TableReportData;
use App\Enums\ChannelReportGrouping;
use App\Enums\PermissionGroup;
use App\Livewire\Concerns\WithReportDataRefresh;
use App\Livewire\Concerns\WithSidebarProjectFilter;
use App\Services\AgencyReportViewSettingsService;
use App\Services\Statistics\StatisticsService;
use App\Support\ClientsAndProjectsPermissions;
use App\Support\ReportSettingsDeviationCount;
use App\Support\SharedProductFilters;
use App\Support\SystemSettingsSectionPermissions;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Title;
use Livewire\Component;

new
#[Title('Статистика')]
class extends Component
{
    use WithReportDataRefresh;
    use WithSidebarProjectFilter;

    public StatisticsReportQueryData $queryData;

    /**
     * Сохраненные настройки для отмены изменений в модальных окнах
     */
    public ?StatisticsReportQueryData $originalQueryData = null;

    public ?string $actionMessage = null;

    public string $actionMessageType = 'success';

    public ?int $agencyId = null;

    public string $roundKopecks = 'Y';

    public ?string $originalRoundKopecks = null;

    private StatisticsService $statisticsService;

    private AgencyReportViewSettingsService $agencyReportViewSettings;

    public function boot(
        StatisticsService $statisticsService,
        AgencyReportViewSettingsService $agencyReportViewSettings,
    ) {
        $this->statisticsService = $statisticsService;
        $this->agencyReportViewSettings = $agencyReportViewSettings;
    }

    public function mount()
    {
        $this->queryData = $this->statisticsService->getUserSettings(
            Auth::user()->id,
            session('current_agency_id') ? (int) session('current_agency_id') : null,
        );
        $this->queryData->normalizeSelectedMonth();
        $this->agencyId = $this->agencyReportViewSettings->currentAgencyId();
        $this->agencyReportViewSettings->syncSessionFromAgency($this->agencyId);
        $this->applySharedProductFilters();
        $this->roundKopecks = SharedProductFilters::resolveRoundKopecks(true, $this->agencyId) ? 'Y' : 'N';
    }

    public function updatedQueryDataShowInactive(): void
    {
        SharedProductFilters::rememberShowInactive($this->queryData->showInactive);
        unset($this->reportData);
    }

    public function updatedQueryDataIncludeVat(): void
    {
        if ($this->restoreLockedRefreshSliceFilters()) {
            return;
        }

        SharedProductFilters::rememberIncludeVat($this->queryData->includeVat);
        unset($this->reportData);
    }

    private function applySharedProductFilters(): void
    {
        $this->queryData->showInactive = SharedProductFilters::resolveShowInactive($this->queryData->showInactive);
        $this->queryData->includeVat = SharedProductFilters::resolveIncludeVat($this->queryData->includeVat);
        $this->queryData->grouping = ChannelReportGrouping::from(
            SharedProductFilters::resolveGrouping(ChannelReportGrouping::NONE->value, $this->agencyId),
        );
    }

    public function pinnedGroupingColumnField(): ?string
    {
        return SharedProductFilters::pinnedColumnField($this->queryData->grouping->value);
    }

    #[Computed]
    public function reportSettingsDeviationCount(): int
    {
        return ReportSettingsDeviationCount::forStatistics(
            $this->queryData->grouping->value,
            SharedProductFilters::roundKopecks(),
            $this->queryData->detailLevel->value,
            $this->queryData->accumulateData,
            $this->queryData->highlightUnmetKpi,
            $this->queryData->treatMissingPlanAsUnmet,
        );
    }

    #[Computed]
    public function canEditClientsAndProjects(): bool
    {
        return ClientsAndProjectsPermissions::userCanEdit(Auth::user());
    }

    #[Computed]
    public function canEditReportSettings(): bool
    {
        return SystemSettingsSectionPermissions::userCanEdit(PermissionGroup::STATISTICS, Auth::user());
    }

    protected function afterSidebarProjectFilterChanged(): void
    {
        unset($this->reportData);
    }

    /**
     * Сохраняет текущие настройки для возможности отмены
     */
    #[Renderless]
    public function saveSettingsSnapshot()
    {
        $this->originalQueryData = clone $this->queryData;
        $this->originalRoundKopecks = $this->roundKopecks;
    }

    /**
     * Отменяет изменения в настройках столбцов
     */
    public function dropSettingsSnapshot()
    {
        if ($this->originalQueryData) {
            $this->queryData = clone $this->originalQueryData;
            $this->originalQueryData = null;
        }

        if ($this->originalRoundKopecks !== null) {
            $this->roundKopecks = $this->originalRoundKopecks;
            $this->originalRoundKopecks = null;
        }
    }

    public function updatedQueryDataDateFrom(): void
    {
        if ($this->restoreLockedRefreshSliceFilters()) {
            return;
        }

        $this->rebuildQueryDataForPeriod();
    }

    public function updatedQueryDataDateTo(): void
    {
        if ($this->restoreLockedRefreshSliceFilters()) {
            return;
        }

        $this->rebuildQueryDataForPeriod();
    }

    /**
     * «Настроить столбцы» → только этому пользователю (как в Каналах).
     */
    public function applySettingsSnapshot(): void
    {
        $this->originalQueryData = null;
        $this->originalRoundKopecks = null;
        unset($this->reportData, $this->visibleColumns);
    }

    /**
     * «Настроить отчет» → «Применить изменения для всех» на агентство.
     */
    public function applyReportSettingsForAgency(): void
    {
        SystemSettingsSectionPermissions::ensureUserCanEdit(PermissionGroup::STATISTICS, Auth::user());

        if (! $this->agencyReportViewSettings->matchesCurrentAgency($this->agencyId)) {
            $this->setActionMessage('Контекст агентства изменился в другой вкладке. Обновите страницу, чтобы применить настройки.', 'error');

            return;
        }

        $renderedDetailLevel = $this->originalQueryData?->detailLevel ?? $this->queryData->detailLevel;

        $normalizedGrouping = SharedProductFilters::normalizeGrouping($this->queryData->grouping->value);
        $normalizedRound = $this->roundKopecks === 'N' ? 'N' : 'Y';
        $round = $normalizedRound !== 'N';

        $groupingChanged = $this->originalQueryData === null || $normalizedGrouping !== $this->originalQueryData->grouping->value;
        $roundChanged = $this->originalRoundKopecks === null || $normalizedRound !== $this->originalRoundKopecks;

        $this->agencyReportViewSettings->save(
            grouping: $groupingChanged ? $normalizedGrouping : null,
            roundKopecks: $roundChanged ? $round : null,
            agencyId: $this->agencyId,
        );
        $this->agencyReportViewSettings->syncSessionFromAgency($this->agencyId);

        $this->statisticsService->saveAgencyModalSettings($this->queryData, $this->agencyId, $this->originalQueryData);

        if ($this->queryData->detailLevel !== $renderedDetailLevel) {
            $this->rebuildQueryDataForPeriod();
        }

        $this->queryData->grouping = ChannelReportGrouping::from(
            SharedProductFilters::resolveGrouping(ChannelReportGrouping::NONE->value, $this->agencyId),
        );
        $this->roundKopecks = SharedProductFilters::resolveRoundKopecks(true, $this->agencyId) ? 'Y' : 'N';

        $this->originalQueryData = null;
        $this->originalRoundKopecks = null;
        unset($this->reportData, $this->visibleColumns);
    }

    #[Renderless]
    public function sortColumn($item, $position)
    {
        $pinnedField = $this->pinnedGroupingColumnField();
        if ($pinnedField !== null && $item === $pinnedField) {
            return;
        }

        if ($pinnedField === null) {
            $column = $this->queryData->columns->first(
                fn ($v) => $v->field === $item,
            );
            $oldPosition = $column->order;

            if ($oldPosition === $position) {
                return;
            }

            $this->queryData->columns->each(function ($col) use (
                $oldPosition,
                $position,
            ) {
                if ($col->order == $oldPosition) {
                    $col->order = $position;
                } elseif (
                    $oldPosition < $position &&
                    $col->order > $oldPosition &&
                    $col->order <= $position
                ) {
                    $col->order--;
                } elseif (
                    $oldPosition > $position &&
                    $col->order >= $position &&
                    $col->order < $oldPosition
                ) {
                    $col->order++;
                }
            });

            $this->queryData->columns = $this->queryData->columns->sortBy(
                fn (TableReportColumnData $col) => $col->order,
            );

            return;
        }

        $movable = $this->queryData->columns
            ->filter(fn (TableReportColumnData $col) => $col->field !== $pinnedField)
            ->sortBy(fn (TableReportColumnData $col) => $col->order)
            ->values();

        $fromIndex = $movable->search(
            fn (TableReportColumnData $col) => $col->field === $item,
        );
        if ($fromIndex === false) {
            return;
        }

        $toIndex = max(0, min((int) $position, $movable->count() - 1));
        if ($fromIndex === $toIndex) {
            return;
        }

        $slots = $movable->pluck('order')->sort()->values();
        $moved = $movable->pull($fromIndex);
        $movable = $movable->values();
        $movable->splice($toIndex, 0, [$moved]);

        foreach ($movable->values() as $index => $col) {
            $col->order = $slots[$index];
        }

        $this->queryData->columns = $this->queryData->columns->sortBy(
            fn (TableReportColumnData $col) => $col->order,
        );
    }

    #[Computed]
    public function visibleColumns()
    {
        $columns = $this->queryData->columns
            ->filter(fn (TableReportColumnData $col) => $col->isVisible)
            ->sortBy(fn (TableReportColumnData $col) => $col->order)
            ->values();

        $pinnedField = $this->pinnedGroupingColumnField();
        if ($pinnedField === null) {
            return $columns;
        }

        $pinned = $this->queryData->columns->first(
            fn (TableReportColumnData $col) => $col->field === $pinnedField,
        );

        if ($pinned === null) {
            return $columns;
        }

        $pinned = clone $pinned;
        $pinned->isVisible = true;

        return $columns
            ->reject(fn (TableReportColumnData $col) => $col->field === $pinnedField)
            ->prepend($pinned)
            ->values();
    }

    #[Computed]
    public function sortableColumns()
    {
        return $this->queryData->columns->filter(function (TableReportColumnData $col, $key) {
            return $col->isSortable;
        });
    }

    #[Computed]
    public function reportData(): TableReportData
    {
        $this->queryData->normalizeSelectedMonth();

        // Как в Каналах: сохраняем настройки пользователя при построении отчёта
        $this->statisticsService->saveUserSettings(
            Auth::user()->id,
            $this->queryData,
        );

        $query = clone $this->queryData;
        if ($this->sidebarProjectId !== null) {
            $query->grouping = ChannelReportGrouping::NONE;
        }

        return $this->statisticsService->getReportData($query, $this->sidebarProjectId);
    }

    private function rebuildQueryDataForPeriod(): void
    {
        $this->queryData->normalizeSelectedMonth();

        $previous = $this->queryData;
        $rebuilt = StatisticsReportQueryData::create(
            $previous->detailLevel,
            $previous->dateFrom,
            $previous->dateTo,
        );
        $rebuilt->grouping = $previous->grouping;
        $rebuilt->showInactive = $previous->showInactive;
        $rebuilt->includeVat = $previous->includeVat;
        $rebuilt->accumulateData = $previous->accumulateData;
        $rebuilt->highlightUnmetKpi = $previous->highlightUnmetKpi;
        $rebuilt->treatMissingPlanAsUnmet = $previous->treatMissingPlanAsUnmet;
        $rebuilt->applySavedColumnPreferences($previous->columns);

        $this->queryData = $rebuilt;
        unset($this->reportData);
    }

    protected function reportRefreshProductKey(): string
    {
        return 'statistics';
    }

    protected function shouldRefreshDirectBudget(): bool
    {
        return false;
    }

    /**
     * @param  list<int>  $projectIds
     */
    protected function afterSuccessfulReportDataRefresh(array $projectIds): void
    {
        if (! $this->queryData->isSingleMonthPeriod()) {
            return;
        }

        $this->statisticsService->recalculateMonthlyBonuses(
            $projectIds,
            $this->queryData->dateFrom->copy()->startOfMonth()->startOfDay(),
            $this->queryData->includeVat,
        );
    }

    protected function setActionMessage(string $message, string $type): void
    {
        $this->actionMessage = $message;
        $this->actionMessageType = $type;
    }
};
