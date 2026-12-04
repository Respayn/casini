<?php

use App\Enums\ChannelReportGrouping;
use App\Enums\PermissionGroup;
use App\Livewire\Concerns\WithSidebarProjectFilter;
use App\Services\AgencyReportViewSettingsService;
use App\Support\ReportSettingsDeviationCount;
use App\Support\SharedProductFilters;
use App\Support\SidebarProjectAccess;
use App\Support\SystemSettingsSectionPermissions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Src\Application\Reports\Delete\DeleteReportCommand;
use Src\Application\Reports\Delete\DeleteReportCommandHandler;
use Src\Application\Reports\Download\DownloadReportFileQuery;
use Src\Application\Reports\Download\DownloadReportFileQueryHandler;
use Src\Application\Reports\GetList\GetReportsListQuery;
use Src\Application\Reports\GetList\GetReportsListQueryHandler;
use Src\Application\Reports\GetList\ReportListItemDto;
use Src\Domain\Reports\ReportRepositoryInterface;
use Src\Presentation\Livewire\Traits\WithColumnSettings;

new
    #[Title('Отчеты')]
    class extends Component
    {
        use WithColumnSettings;
        use WithSidebarProjectFilter;

        protected function getTableId(): string
        {
            return 'reports';
        }

        protected function getUserId(): int
        {
            return Auth::id();
        }

        protected function getDefaultColumns(): array
        {
            return [
                ['key' => 'date', 'label' => 'Дата'],
                ['key' => 'template', 'label' => 'Шаблон'],
                ['key' => 'client', 'label' => 'Клиент'],
                ['key' => 'id', 'label' => 'ID'],
                ['key' => 'channel', 'label' => 'Тип клиенто-проекта'],
                ['key' => 'project', 'label' => 'Клиенто-проект'],
                ['key' => 'period', 'label' => 'Период'],
                ['key' => 'specialist', 'label' => 'Специалист'],
                ['key' => 'format', 'label' => 'Формат'],
                ['key' => 'download', 'label' => 'Действия'],
            ];
        }

        public ?int $pendingDownloadId = null;

        public ?string $actionMessage = null;

        public string $actionMessageType = 'success';

        public ?int $agencyId = null;

        /** @var list<string> */
        public array $generationWarnings = [];

        public bool $showInactiveProjects = false;

        public Carbon $periodFrom;

        public Carbon $periodTo;

        /**
         * Группировка списка: none | clients | project_type (как в Каналах).
         * Общая для продуктов через SharedProductFilters.
         * Для «типа» - полное имя типа клиенто-проекта (channelGroupLabel).
         */
        public string $grouping = 'none';

        /** Черновик группировки в модалке «Настроить отчет». */
        public string $groupingDraft = 'none';

        public array $columnSettings = [];

        /** Снимок настроек до открытия модалки */
        public array $columnSettingsSnapshot = [];

        #[Computed]
        public function reportSettingsDeviationCount(): int
        {
            return ReportSettingsDeviationCount::forGroupingOnly($this->grouping);
        }

        #[Computed]
        public function canEditReportSettings(): bool
        {
            return SystemSettingsSectionPermissions::userCanEdit(PermissionGroup::REPORTS, Auth::user());
        }

        #[Computed]
        public function canCreateReports(): bool
        {
            $user = Auth::user();

            return $user !== null
                && ($user->can('edit reports') || $user->can('full reports'));
        }

        #[Computed]
        public function canDeleteReports(): bool
        {
            $user = Auth::user();

            return $user !== null && $user->can('full reports');
        }

        private AgencyReportViewSettingsService $agencyReportViewSettings;

        public function boot(AgencyReportViewSettingsService $agencyReportViewSettings): void
        {
            $this->agencyReportViewSettings = $agencyReportViewSettings;
        }

        public function mount()
        {
            if (Session::has('download')) {
                $this->pendingDownloadId = Session::get('download');
            }

            if (Session::has('report_generation_warnings')) {
                $warnings = Session::get('report_generation_warnings');
                $this->generationWarnings = is_array($warnings)
                    ? array_values(array_filter($warnings, static fn ($item): bool => is_string($item) && $item !== ''))
                    : [];
            }

            $this->periodFrom = Carbon::now()->startOfMonth()->startOfDay();
            $this->periodTo = $this->periodFrom->copy();
            $this->agencyId = $this->agencyReportViewSettings->currentAgencyId();
            $this->agencyReportViewSettings->syncSessionFromAgency($this->agencyId);
            $this->showInactiveProjects = SharedProductFilters::resolveShowInactive($this->showInactiveProjects);
            $this->grouping = SharedProductFilters::resolveGrouping($this->grouping, $this->agencyId);
            $this->groupingDraft = $this->grouping;
        }

        public function openReportSettings(): void
        {
            $this->grouping = SharedProductFilters::normalizeGrouping($this->grouping);
            $this->groupingDraft = $this->grouping;
        }

        public function applyReportGrouping(): void
        {
            SystemSettingsSectionPermissions::ensureUserCanEdit(PermissionGroup::REPORTS, Auth::user());

            if (! $this->agencyReportViewSettings->matchesCurrentAgency($this->agencyId)) {
                $this->actionMessage = 'Контекст агентства изменился в другой вкладке. Обновите страницу, чтобы применить настройки.';
                $this->actionMessageType = 'error';

                return;
            }

            SharedProductFilters::rememberGrouping($this->groupingDraft, $this->agencyId);
            $this->grouping = SharedProductFilters::normalizeGrouping($this->groupingDraft);
            $this->groupingDraft = $this->grouping;
            $this->agencyReportViewSettings->save(grouping: $this->grouping, agencyId: $this->agencyId);
            unset($this->reportGroups, $this->isFlatGroupingView, $this->visibleColumns);
        }

        public function cancelReportSettings(): void
        {
            $this->groupingDraft = $this->grouping;
        }

        protected function pinnedColumnKey(): ?string
        {
            return SharedProductFilters::pinnedColumnField(
                $this->grouping,
                clientField: 'client',
                projectTypeField: 'channel',
            );
        }

        #[Computed]
        public function isFlatGroupingView(): bool
        {
            return $this->sidebarProjectId !== null
                || $this->grouping === ChannelReportGrouping::NONE->value;
        }

        /**
         * @return list<array{key: string, label: ?string, rows: list<ReportListItemDto>}>
         */
        #[Computed]
        public function reportGroups(): array
        {
            $reports = $this->reports;

            if ($this->isFlatGroupingView) {
                return [[
                    'key' => 'flat',
                    'label' => null,
                    'rows' => $reports,
                ]];
            }

            $byClients = $this->grouping === ChannelReportGrouping::CLIENTS->value;

            $grouped = [];
            foreach ($reports as $report) {
                $label = $byClients ? $report->clientName : $report->channelGroupLabel;
                $groupKey = $byClients
                    ? 'client-' . $report->clientId
                    : 'type-' . md5($label);

                if (! isset($grouped[$groupKey])) {
                    $grouped[$groupKey] = [
                        'key' => $groupKey,
                        'label' => $label,
                        'rows' => [],
                    ];
                }
                $grouped[$groupKey]['rows'][] = $report;
            }

            return array_values($grouped);
        }

        public function updatedShowInactiveProjects(): void
        {
            SharedProductFilters::rememberShowInactive($this->showInactiveProjects);
            unset($this->reports, $this->reportGroups, $this->isFlatGroupingView);
        }

        public function updatedPeriodFrom(): void
        {
            $this->clampPeriodToPresent();
        }

        public function updatedPeriodTo(): void
        {
            $this->clampPeriodToPresent();
        }

        /**
         * Нормализация: начало месяца, не позже текущего месяца, periodFrom <= periodTo.
         */
        private function clampPeriodToPresent(): void
        {
            $currentMonth = Carbon::now()->startOfMonth()->startOfDay();

            $this->periodFrom = $this->periodFrom->copy()->startOfMonth()->startOfDay();
            $this->periodTo = $this->periodTo->copy()->startOfMonth()->startOfDay();

            if ($this->periodFrom->greaterThan($currentMonth)) {
                $this->periodFrom = $currentMonth->copy();
            }

            if ($this->periodTo->greaterThan($currentMonth)) {
                $this->periodTo = $currentMonth->copy();
            }

            if ($this->periodFrom->greaterThan($this->periodTo)) {
                $this->periodTo = $this->periodFrom->copy();
            }
        }

        #[Computed]
        public function reports(): array
        {
            return app(GetReportsListQueryHandler::class)->handle(new GetReportsListQuery(
                $this->showInactiveProjects,
                $this->periodFrom->copy(),
                $this->periodTo->copy()->endOfMonth(),
                Auth::id(),
                $this->sidebarProjectId,
            ));
        }

        protected function afterSidebarProjectFilterChanged(): void
        {
            unset($this->reports, $this->reportGroups, $this->isFlatGroupingView);
        }

        public function download(DownloadReportFileQueryHandler $queryHandler, int $reportId)
        {
            $this->ensureCanAccessReport($reportId);

            $query = new DownloadReportFileQuery($reportId);
            $file = $queryHandler->handle($query);

            return response()->download($file->path, $file->name);
        }

        public function delete(DeleteReportCommandHandler $command, int $reportId): void
        {
            $this->ensureCanDeleteReports();
            $this->ensureCanAccessReport($reportId);
            $this->resetErrorBag();

            $command->handle(new DeleteReportCommand($reportId));
            unset($this->reports, $this->reportGroups, $this->isFlatGroupingView);
        }

        private function ensureCanDeleteReports(): void
        {
            abort_unless($this->canDeleteReports, 403, __('permissions.denied'));
        }

        private function ensureCanAccessReport(int $reportId): void
        {
            $report = app(ReportRepositoryInterface::class)->findById($reportId);

            abort_unless(
                SidebarProjectAccess::userCanAccessProject($report->getProjectId()),
                403,
                __('permissions.denied')
            );
        }
    };
