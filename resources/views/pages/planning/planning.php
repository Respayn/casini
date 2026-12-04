<?php

use App\Enums\ChannelReportGrouping;
use App\Enums\PermissionGroup;
use App\Livewire\Concerns\WithSidebarProjectFilter;
use App\Services\AgencyReportViewSettingsService;
use App\Support\ClientsAndProjectsPermissions;
use App\Support\ReportSettingsDeviationCount;
use App\Support\SharedProductFilters;
use App\Support\SidebarProjectAccess;
use App\Support\SystemSettingsSectionPermissions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;
use Src\Planning\Application\ProjectPlanService;

new
    #[Title('Планирование')]
    class extends Component
    {
        use WithSidebarProjectFilter;

        public int $year;

        /** Год, за который сейчас загружена таблица (для отката при несохранённых правках). */
        public int $loadedYear;

        /** Как на Каналах/Статистике: показывать неактивные клиенто-проекты. */
        public bool $showInactive = false;

        /**
         * Галочка «НДС»: показ/ввод бюджета, CPL, CPC с НДС 22% (в базе всегда без НДС).
         */
        public bool $includeVat = false;

        /**
         * Группировка таблицы: none | clients | project_type (как в Каналах).
         * Общая для продуктов через SharedProductFilters.
         */
        public string $grouping = 'none';

        /** Черновик группировки в модалке «Настроить отчет». */
        public string $groupingDraft = 'none';

        public array $tableData = [];

        public bool $hasChanges = false;

        public array $modifiedProjectIds = [];

        /** Счётчик для принудительного remount дочерних plan-value после discard. */
        public int $dataEpoch = 0;

        /**
         * Чем занята модалка «Выйти без сохранения?»:
         * navigate — уход на другую страницу / продукт;
         * year — смена года в таблице;
         * null — модалка не ждёт ответа.
         */
        public ?string $leaveGuardIntent = null;

        public ?string $actionMessage = null;

        public string $actionMessageType = 'success';

        public ?int $agencyId = null;

        public ?int $pendingYear = null;

        private ProjectPlanService $projectPlanService;

        private AgencyReportViewSettingsService $agencyReportViewSettings;

        public function boot(
            ProjectPlanService $projectPlanService,
            AgencyReportViewSettingsService $agencyReportViewSettings,
        ): void {
            $this->projectPlanService = $projectPlanService;
            $this->agencyReportViewSettings = $agencyReportViewSettings;
        }

        public function mount(): void
        {
            $this->year = Carbon::now()->year;
            $this->loadedYear = $this->year;
            $this->agencyId = $this->agencyReportViewSettings->currentAgencyId();
            $this->agencyReportViewSettings->syncSessionFromAgency($this->agencyId);
            $this->showInactive = SharedProductFilters::resolveShowInactive($this->showInactive);
            $this->includeVat = SharedProductFilters::resolveIncludeVat($this->includeVat);
            $this->grouping = SharedProductFilters::resolveGrouping($this->grouping, $this->agencyId);
            $this->groupingDraft = $this->grouping;
            $this->loadTableData();
        }

        public function openReportSettings(): void
        {
            $this->grouping = SharedProductFilters::normalizeGrouping($this->grouping);
            $this->groupingDraft = $this->grouping;
        }

        public function applyReportGrouping(): void
        {
            SystemSettingsSectionPermissions::ensureUserCanEdit(PermissionGroup::PLANNING, Auth::user());

            if (! $this->agencyReportViewSettings->matchesCurrentAgency($this->agencyId)) {
                $this->actionMessage = 'Контекст агентства изменился в другой вкладке. Обновите страницу, чтобы применить настройки.';
                $this->actionMessageType = 'error';

                return;
            }

            SharedProductFilters::rememberGrouping($this->groupingDraft, $this->agencyId);
            $this->grouping = SharedProductFilters::normalizeGrouping($this->groupingDraft);
            $this->groupingDraft = $this->grouping;
            $this->agencyReportViewSettings->save(grouping: $this->grouping, agencyId: $this->agencyId);
            unset($this->planGroups, $this->isFlatGroupingView);
        }

        public function cancelReportSettings(): void
        {
            $this->groupingDraft = $this->grouping;
        }

        public function isTypeFirstColumn(): bool
        {
            return $this->grouping === ChannelReportGrouping::PROJECT_TYPE->value
                && $this->sidebarProjectId === null;
        }

        #[Computed]
        public function reportSettingsDeviationCount(): int
        {
            return ReportSettingsDeviationCount::forGroupingOnly($this->grouping);
        }

        #[Computed]
        public function canEditClientsAndProjects(): bool
        {
            return ClientsAndProjectsPermissions::userCanEdit(Auth::user());
        }

        #[Computed]
        public function canEditReportSettings(): bool
        {
            return SystemSettingsSectionPermissions::userCanEdit(PermissionGroup::PLANNING, Auth::user());
        }

        #[Computed]
        public function isFlatGroupingView(): bool
        {
            return $this->sidebarProjectId !== null
                || $this->grouping === ChannelReportGrouping::NONE->value;
        }

        /**
         * @return list<array{key: string, label: ?string, rows: list<array{index: int, data: array}>}>
         */
        #[Computed]
        public function planGroups(): array
        {
            $rows = [];
            foreach ($this->tableData as $index => $row) {
                $rows[] = [
                    'index' => (int) $index,
                    'data' => $row,
                ];
            }

            if ($this->isFlatGroupingView) {
                return [[
                    'key' => 'flat',
                    'label' => null,
                    'rows' => $rows,
                ]];
            }

            $byClients = $this->grouping === ChannelReportGrouping::CLIENTS->value;

            $grouped = [];
            foreach ($rows as $item) {
                $label = (string) ($item['data'][$byClients ? 'client_name' : 'department'] ?? '-');
                $groupKey = $byClients
                    ? 'client-' . (string) ($item['data']['client_id'] ?? $label)
                    : 'type-' . md5($label);

                if (! isset($grouped[$groupKey])) {
                    $grouped[$groupKey] = [
                        'key' => $groupKey,
                        'label' => $label,
                        'rows' => [],
                    ];
                }
                $grouped[$groupKey]['rows'][] = $item;
            }

            return array_values($grouped);
        }

        public function loadTableData()
        {
            $this->tableData = $this->projectPlanService->getPlansForYear(
                $this->year,
                $this->sidebarProjectId,
                $this->showInactive,
            );
        }

        public function updatedShowInactive(): void
        {
            SharedProductFilters::rememberShowInactive($this->showInactive);
            $this->reloadTableAfterFilterChange();
        }

        /**
         * Смена режима НДС не трогает tableData и не ставит hasChanges —
         * ячейки пересчитывают показ на клиенте.
         */
        public function updatedIncludeVat(): void
        {
            SharedProductFilters::rememberIncludeVat($this->includeVat);
            $this->js('window.dispatchEvent(new CustomEvent("planning-vat-sync"))');
            $this->skipRender();
        }

        private function reloadTableAfterFilterChange(): void
        {
            if ($this->hasChanges) {
                $this->resetDraftState();
            }

            $this->loadTableData();
        }

        protected function afterSidebarProjectFilterChanged(): void
        {
            if ($this->hasChanges) {
                // Фильтр сайдбара уже сменился — сбрасываем черновик, иначе данные «чужого» фильтра смешаются.
                $this->resetDraftState();
            }

            $this->loadTableData();
            unset($this->planGroups, $this->isFlatGroupingView);
        }

        public function updatedYear(int $value): void
        {
            if ($this->hasChanges && $value !== $this->loadedYear) {
                $this->pendingYear = $value;
                $this->year = $this->loadedYear;
                $this->leaveGuardIntent = 'year';
                $this->pendingNavigateUrl = null;
                $this->dispatch('modal-show', name: 'planning-leave-guard');

                return;
            }

            $this->applyYearChange();
        }

        #[On('project-plan-updated')]
        public function updateProjectPlan(int $rowIndex, array $parameters, int $month)
        {
            if (! $this->canEditPlanValues) {
                return;
            }

            if (! isset($this->tableData[$rowIndex])) {
                return;
            }

            foreach ($this->tableData[$rowIndex]['parameters'] as $index => $param) {
                if (empty($param['is_calculated'])) {
                    $this->tableData[$rowIndex]['parameters'][$index]['plans'][$month] = $parameters[$index]['plans'][$month];
                }
            }

            $this->syncRecalculatedRow($rowIndex, $month);
        }

        #[On('project-plan-cell-updated')]
        public function updatePlanCell(int $rowIndex, int $month, int $index, mixed $value): void
        {
            if (! $this->canEditPlanValues) {
                return;
            }

            if (! isset($this->tableData[$rowIndex]['parameters'][$index])) {
                return;
            }

            if (! empty($this->tableData[$rowIndex]['parameters'][$index]['is_calculated'])) {
                return;
            }

            $this->tableData[$rowIndex]['parameters'][$index]['plans'][$month] = $value;
            $this->syncRecalculatedRow($rowIndex, $month);
        }

        public function updatedTableData($value, $key)
        {
            $parts = explode('.', $key);

            if (preg_match('/^(\d+)\.approvals\.(\d+)\.approved$/', $key, $matches)) {
                if (! $this->canEditApprovals) {
                    return;
                }

                $rowIndex = (int) $matches[1];
                $quarter = (int) $matches[2];
                $approved = (bool) $value;

                if ($approved) {
                    $today = Carbon::now();
                    $user = Auth::user();
                    $this->tableData[$rowIndex]['approvals'][$quarter]['approved'] = true;
                    $this->tableData[$rowIndex]['approvals'][$quarter]['approved_at'] = $today->toDateString();
                    $this->tableData[$rowIndex]['approvals'][$quarter]['date'] = $today->format('d.m.y');
                    $this->tableData[$rowIndex]['approvals'][$quarter]['approved_by'] = $user?->id;
                    $this->tableData[$rowIndex]['approvals'][$quarter]['approved_by_name'] = $user
                        ? trim($user->first_name.' '.$user->last_name)
                        : null;
                } else {
                    $this->tableData[$rowIndex]['approvals'][$quarter]['approved'] = false;
                    $this->tableData[$rowIndex]['approvals'][$quarter]['approved_at'] = null;
                    $this->tableData[$rowIndex]['approvals'][$quarter]['date'] = null;
                    $this->tableData[$rowIndex]['approvals'][$quarter]['approved_by'] = null;
                    $this->tableData[$rowIndex]['approvals'][$quarter]['approved_by_name'] = null;
                }

                // Подсветка ячейки и дата в Alpine — только через sync (без «залипшего» bg-primary в HTML).
                $this->js('window.dispatchEvent(new CustomEvent("planning-table-sync"))');
            }

            if (isset($parts[0]) && isset($this->tableData[$parts[0]])) {
                $rowIndex = (int) $parts[0];
                $projectId = $this->tableData[$rowIndex]['project_id'];
                $this->modifiedProjectIds[$projectId] = true;
            }

            $this->hasChanges = true;
        }

        public function save()
        {
            if (! $this->canEditPlanValues && ! $this->canEditApprovals) {
                return;
            }

            $plansToSave = array_filter($this->tableData, function ($plan) {
                $projectId = (int) ($plan['project_id'] ?? 0);

                return isset($this->modifiedProjectIds[$projectId])
                    && SidebarProjectAccess::userCanAccessProject($projectId);
            });

            if (! empty($plansToSave)) {
                $this->projectPlanService->savePlansForYear($this->year, $plansToSave);
            }

            $this->modifiedProjectIds = [];
            $this->hasChanges = false;
        }

        public function discardChanges(): void
        {
            $this->resetDraftState();
            $this->loadTableData();
        }

        /**
         * Сохранить черновик и продолжить отложенный уход / смену года.
         */
        public function saveAndContinue(?string $url = null): void
        {
            $this->save();
            $this->finishLeaveGuard($url);
        }

        /**
         * Отбросить черновик и продолжить отложенный уход / смену года.
         */
        public function discardAndContinue(?string $url = null): void
        {
            $this->discardChanges();
            $this->finishLeaveGuard($url);
        }

        public function cancelLeaveGuard(): void
        {
            if ($this->leaveGuardIntent === null && $this->pendingYear === null) {
                return;
            }

            $this->leaveGuardIntent = null;
            $this->pendingYear = null;
            $this->pendingNavigateUrl = null;
            $this->year = $this->loadedYear;
        }

        private function finishLeaveGuard(?string $url = null): void
        {
            $intent = $this->leaveGuardIntent;
            $pendingYear = $this->pendingYear;
            $navigateUrl = $url ?? $this->pendingNavigateUrl;

            $this->leaveGuardIntent = null;
            $this->pendingYear = null;
            $this->pendingNavigateUrl = null;

            $this->dispatch('modal-hide', name: 'planning-leave-guard');

            if ($intent === 'year' && $pendingYear !== null) {
                $this->year = $pendingYear;
                $this->applyYearChange();

                return;
            }

            if (filled($navigateUrl)) {
                $this->js('Livewire.navigate('.json_encode($navigateUrl).')');
            }
        }

        private function applyYearChange(): void
        {
            $previousIds = array_map('intval', array_column($this->tableData, 'project_id'));

            $this->modifiedProjectIds = [];
            $this->hasChanges = false;
            $this->loadedYear = $this->year;
            $this->loadTableData();

            $newIds = array_map('intval', array_column($this->tableData, 'project_id'));
            $sameRows = $previousIds === $newIds && $previousIds !== [];

            if ($sameRows) {
                $this->dispatchPlanningTableSync();
                $this->skipRender();
            } else {
                $this->dataEpoch++;
            }
        }

        private function dispatchPlanningTableSync(): void
        {
            $this->js('window.dispatchEvent(new CustomEvent("planning-table-sync"))');
        }

        private function syncRecalculatedRow(int $rowIndex, int $month): void
        {
            $this->tableData[$rowIndex] = $this->projectPlanService->recalculateRow(
                $this->tableData[$rowIndex],
                $this->year,
                $month
            );

            $this->dispatch(
                "row-{$rowIndex}-updated",
                parameters: $this->tableData[$rowIndex]['parameters']
            );

            $projectId = $this->tableData[$rowIndex]['project_id'];
            $this->modifiedProjectIds[$projectId] = true;
            $this->hasChanges = true;
        }

        private function resetDraftState(): void
        {
            $this->modifiedProjectIds = [];
            $this->hasChanges = false;
            $this->dataEpoch++;
        }

        #[Computed]
        public function canEditPlanValues(): bool
        {
            return Auth::user()->hasAnyPermission([
                'edit planning',
                'full planning',
            ]);
        }

        #[Computed]
        public function canViewApprovals(): bool
        {
            return Auth::user()->hasAnyPermission([
                'read planning approval',
                'edit planning approval',
                'full planning approval',
            ]);
        }

        #[Computed]
        public function canEditApprovals(): bool
        {
            return Auth::user()->hasAnyPermission([
                'edit planning approval',
                'full planning approval',
            ]);
        }
    };
