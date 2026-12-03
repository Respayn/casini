<?php

use App\Data\BonusData;
use App\Data\Integrations\IntegrationData;
use App\Data\IntegrationSettings\YandexMetrikaIntegrationSettingsData;
use App\Data\IntervalData;
use App\Data\ProjectData;
use App\Data\ProjectForm\ProjectIntegrationData;
use App\Data\ProjectUtmMappingData;
use App\Data\UserData;
use App\Enums\IntegrationCategory;
use App\Exceptions\CallibriApiException;
use App\Factories\IntegrationSettingsFactory;
use App\Helpers\PhraseDuplicateHelper;
use App\Livewire\Concerns\WithYandexMetrikaOAuth;
use App\Livewire\Forms\SystemSettings\ClientAndProjects\CreateClientProjectForm;
use App\Livewire\Forms\SystemSettings\ClientAndProjects\ProjectBonusGuaranteeForm;
use App\Livewire\Forms\SystemSettings\ClientAndProjects\ProjectUtmMappingForm;
use App\Models\Agency;
use App\Models\Project;
use App\Models\ProjectFieldHistory;
use App\Services\CallibriService;
use App\Services\ClientProject\ParameterCalculationSchemeBuilder;
use App\Services\ClientService;
use App\Services\GoogleSheets\GoogleSheetsServiceAccountCredentials;
use App\Services\IntegrationService;
use App\Services\IntegrationSync\IntegrationSyncIssueStatus;
use App\Services\ProjectService;
use App\Services\PromotionRegionService;
use App\Services\PromotionTopicService;
use App\Services\UserService;
use App\Services\YandexDirectService;
use App\Services\YandexMetrikaService;
use App\Services\YandexSearchApiPhraseParser;
use App\Support\Bitrix24ProjectSettingsValidator;
use App\Support\ClientsAndProjectsPermissions;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Src\Application\Clients\Access\ClientProjectAccessPolicy;
use Src\Domain\Clients\ClientRepositoryInterface;
use Src\Domain\ValueObjects\Kpi;
use Src\Domain\ValueObjects\ProjectType;

new
#[Layout('layouts::system-settings')]
#[Title('Клиенто-проект')]
class extends Component
{
    use WithFileUploads;
    use WithYandexMetrikaOAuth;

    /** Помечена как public, чтобы Livewire сохранял флаг между запросами формы. */
    public bool $autoEnabledGoogleSheetsForSeo = false;

    /** Id проекта со страницы; с фронта не меняется. */
    #[Locked]
    public ?int $editingProjectId = null;

    public CreateClientProjectForm $clientProjectForm;

    public ProjectBonusGuaranteeForm $bonusGuaranteeForm;

    public ProjectUtmMappingForm $utmMappingForm;

    private ClientRepositoryInterface $clientRepository;

    private ClientService $clientService;

    private ProjectService $projectService;

    private PromotionRegionService $promotionRegionService;

    private PromotionTopicService $promotionTopicService;

    private IntegrationService $integrationService;

    private UserService $userService;

    public Collection $clients;

    public Collection $promotionRegions;

    public Collection $promotionTopics;

    public ?ProjectIntegrationData $selectedIntegration = null;

    public Collection $integrationSettings;

    public int $integrationModalBodyRevision = 0;

    public $phraseDocxFile;

    /** После возврата из OAuth форма уже содержит несохранённые данные */
    public bool $startWithPendingChanges = false;

    /** Показать баннер «Изменения сохранены» после редиректа с успешного save */
    public bool $startWithSuccessMessage = false;

    /**
     * Схемы расчёта параметров (пересобираются при смене интеграций / KPI / типа).
     *
     * @var list<array{code: string, label: string, scheme: string}>
     */
    public array $parameterCalculationRows = [];

    public function boot(
        ClientService $clientService,
        ProjectService $projectService,
        PromotionRegionService $promotionRegionService,
        PromotionTopicService $promotionTopicService,
        IntegrationService $integrationService,
        UserService $userService,
        ClientRepositoryInterface $clientRepository
    ) {
        $this->clientService = $clientService;
        $this->projectService = $projectService;
        $this->promotionRegionService = $promotionRegionService;
        $this->promotionTopicService = $promotionTopicService;
        $this->integrationService = $integrationService;
        $this->userService = $userService;
        $this->clientRepository = $clientRepository;
    }

    #[Computed]
    public function canEditClientsAndProjects(): bool
    {
        return ClientsAndProjectsPermissions::userCanEdit(Auth::user());
    }

    #[Computed]
    public function canSubmitClientProject(): bool
    {
        if (! $this->canEditClientsAndProjects) {
            return false;
        }

        if (
            blank($this->clientProjectForm->name)
            || blank($this->clientProjectForm->client)
            || blank($this->clientProjectForm->domain)
            || blank($this->clientProjectForm->kpi)
            || blank($this->clientProjectForm->projectType)
        ) {
            return false;
        }

        if ($this->bonusGuaranteeForm->bonusesEnabled) {
            foreach (array_keys($this->getErrorBag()->messages()) as $key) {
                if (str_starts_with($key, 'bonusGuaranteeForm.')) {
                    return false;
                }
            }
        }

        if ($this->clientProjectForm->projectType !== ProjectType::CONTEXT_AD->value) {
            return true;
        }

        foreach ($this->utmMappingForm->utmMappings as $mapping) {
            if (blank($mapping['utmValue'] ?? null) || blank($mapping['replacementValue'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    public function updatedClientProjectFormIsActive(mixed $value): void
    {
        if (filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        if ($this->clientProjectForm->archivedAt === '') {
            $this->clientProjectForm->archivedAt = now()->format('d.m.Y');
        }
    }

    public function updatedClientProjectFormClient(mixed $value): void
    {
        if (blank($value)) {
            $this->clientProjectForm->manager = null;

            return;
        }

        $client = $this->clientRepository->findById((int) $value);
        $this->clientProjectForm->manager = $client->getManagerId();
    }

    public function updatedClientProjectFormIsInternal(mixed $value): void
    {
        if (! filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $this->bonusGuaranteeForm->resetToDefaults();

        foreach (array_keys($this->getErrorBag()->messages()) as $key) {
            if (str_starts_with($key, 'bonusGuaranteeForm.')) {
                $this->resetErrorBag($key);
            }
        }
    }

    protected function ensureCanEdit(): void
    {
        ClientsAndProjectsPermissions::ensureUserCanEdit(Auth::user());
    }

    protected function markPendingChanges(): void
    {
        if (! $this->canEditClientsAndProjects) {
            return;
        }

        $this->dispatch('client-project-mark-dirty');
    }

    public function cancelChanges(): mixed
    {
        $projectId = $this->clientProjectForm->id;

        if ($projectId) {
            return $this->redirect(
                route('system-settings.clients-and-projects.projects.manage', [
                    'projectId' => $projectId,
                ]),
                navigate: true
            );
        }

        return $this->redirect(
            route('system-settings.clients-and-projects'),
            navigate: true
        );
    }

    public function mount(Request $request, $projectId = null)
    {
        if ($projectId === null) {
            ClientsAndProjectsPermissions::ensureUserCanEdit(Auth::user());
        }

        $this->editingProjectId = filled($projectId) ? (int) $projectId : null;

        $this->clients = $this->clientService->getClients();
        $this->promotionRegions = $this->promotionRegionService->getPromotionRegions();
        $this->promotionTopics = $this->promotionTopicService->getPromotionTopics();
        $this->integrationSettings = collect();

        if ($projectId) {
            // Получение данных
            $project = $this->projectService->getProjectDataById($projectId);
            $client = $this->clientRepository->findById($project->client_id);

            app(ClientProjectAccessPolicy::class)
                ->ensureUserCanViewProject(Auth::user(), $project, $client->getManagerId());

            $this->clientProjectForm->from($project);
            $this->clientProjectForm->manager = $client->getManagerId();
            $createdAt = Project::query()->whereKey($projectId)->value('created_at');
            $this->clientProjectForm->createdAt = $createdAt
                ? Carbon::parse($createdAt)->format('d.m.Y')
                : '';
            $archivedAt = ProjectFieldHistory::query()
                ->where('project_id', $projectId)
                ->where('field', 'is_active')
                ->whereIn('new_value', [0, '0', false, 'false'])
                ->orderByDesc('changed_at')
                ->value('changed_at');
            $this->clientProjectForm->archivedAt = $archivedAt
                ? Carbon::parse($archivedAt)->format('d.m.Y')
                : '';
            $this->bonusGuaranteeForm->from($project->bonusCondition);
            $this->utmMappingForm->from($project->utmMappings->toArray());
            $this->integrationSettings = $this->integrationService->getIntegrationSettingsForProject($projectId);
        } else {
            $this->clientProjectForm->isActive = true;
        }

        if ($request->input('state') && ClientsAndProjectsPermissions::userCanEdit(Auth::user())) {
            $state = json_decode(Crypt::decryptString(base64_decode($request->input('state'))), true);
            $cachedData = Cache::pull('integration_data_'.$state['cache_data_id']);

            if ($cachedData) {
                $this->restoreFromOAuthCache($cachedData);
            }

            foreach ($state['integrations'] ?? [] as $setting) {
                $integrationData = new ProjectIntegrationData;
                $integrationData->integration = IntegrationData::from($setting['integration']);
                $integrationData->settings = $setting['settings'];
                $integrationData->isEnabled = $setting['isEnabled'];
                $this->integrationSettings[$integrationData->integration->id] = $integrationData;
            }

            if (! empty($state['open_integration'])) {
                $this->selectIntegration($state['open_integration']);
            }

            $this->startWithPendingChanges = true;
        }

        if (empty($this->clientProjectForm->promotionRegions)) {
            $this->clientProjectForm->promotionRegions[] = null;
        }

        if (empty($this->clientProjectForm->promotionTopics)) {
            $this->clientProjectForm->promotionTopics[] = null;
        }

        if (empty($this->clientProjectForm->assistants)) {
            $this->clientProjectForm->assistants[] = null;
        }

        if (session()->pull('client_project_saved')) {
            $this->startWithSuccessMessage = true;
        }

        $this->ensureDefaultGoogleSheetsForSeo();
        $this->rebuildParameterCalculationRows();
    }

    public function updatedClientProjectFormProjectType(mixed $value): void
    {
        unset(
            $this->analyticsIntegrations,
            $this->configuredAnalyticsIntegrations,
            $this->configuredMoneyIntegrations,
            $this->toolsIntegrations,
            $this->configuredToolsIntegrations,
            $this->moneyIntegrations,
            $this->moneyIntegrationDisabledReasons,
            $this->isSelectedIntegrationPlatformConfigured,
        );
        $this->ensureDefaultGoogleSheetsForSeo();
        $this->rebuildParameterCalculationRows();
    }

    public function updatedClientProjectFormKpi(mixed $value): void
    {
        unset(
            $this->analyticsIntegrations,
            $this->configuredAnalyticsIntegrations,
            $this->toolsIntegrations,
            $this->configuredToolsIntegrations,
        );
        $this->rebuildParameterCalculationRows();
    }

    public function updatedIntegrationSettings(mixed $value = null, ?string $key = null): void
    {
        // Тогл на карточке: wire:model="integrationSettings.{id}.isEnabled"
        if ($key !== null && (str_ends_with($key, 'isEnabled') || str_ends_with($key, '.isEnabled'))) {
            if ((bool) $value === true) {
                $integrationId = $this->integrationIdFromSettingsKey($key);

                if ($integrationId !== null) {
                    try {
                        $this->assertEnabledYandexSearchApiPhraseLimit($integrationId);
                    } catch (ValidationException $e) {
                        $this->integrationSettings[$integrationId]->isEnabled = false;
                        throw $e;
                    }
                }
            }

            $this->markPendingChanges();
        }

        if ($key === null || str_ends_with($key, 'isEnabled') || str_ends_with($key, '.isEnabled')) {
            $this->rebuildParameterCalculationRows();
        }
    }

    public function validateUtmField(int $index, string $attribute): void
    {
        $this->utmMappingForm->validateOnly("utmMappings.{$index}.{$attribute}");
    }

    public function validateBonusIntervalField(int $index, string $attribute): void
    {
        $this->bonusGuaranteeForm->validateOnly("intervals.{$index}.{$attribute}");
    }

    #[Computed]
    public function integrations(): Collection
    {
        return $this->integrationService->getIntegrations();
    }

    #[Computed]
    public function moneyIntegrations(): Collection
    {
        $hiddenCodes = $this->hiddenIntegrationCodes();

        return $this->integrations()
            ->filter(fn ($integration) => $integration->category === IntegrationCategory::MONEY)
            ->reject(fn ($integration) => in_array((string) $integration->code, $hiddenCodes, true));
    }

    #[Computed]
    public function analyticsIntegrations(): Collection
    {
        $hiddenCodes = $this->hiddenIntegrationCodes();

        return $this->integrations()
            ->filter(fn ($integration) => $integration->category === IntegrationCategory::ANALYTICS)
            ->reject(fn ($integration) => in_array((string) $integration->code, $hiddenCodes, true));
    }

    #[Computed]
    public function toolsIntegrations(): Collection
    {
        $hiddenCodes = $this->hiddenIntegrationCodes();

        return $this->integrations()
            ->filter(fn ($integration) => $integration->category === IntegrationCategory::TOOLS)
            ->reject(fn ($integration) => in_array((string) $integration->code, $hiddenCodes, true));
    }

    #[Computed]
    public function configuredMoneyIntegrations(): Collection
    {
        $moneyIntegrationIds = $this->moneyIntegrations()->pluck('id');

        return $this->integrationSettings
            ->filter(fn ($setting, $integrationId) => $moneyIntegrationIds->contains($integrationId))
            ->reject(fn ($setting) => $this->isIntegrationManuallyRemoved($setting));
    }

    #[Computed]
    public function configuredAnalyticsIntegrations(): Collection
    {
        $analyticsIntegrationIds = $this->analyticsIntegrations()->pluck('id');

        return $this->integrationSettings
            ->filter(fn ($setting, $integrationId) => $analyticsIntegrationIds->contains($integrationId))
            ->reject(fn ($setting) => $this->isIntegrationManuallyRemoved($setting));
    }

    #[Computed]
    public function configuredToolsIntegrations(): Collection
    {
        $toolsIntegrationIds = $this->toolsIntegrations()->pluck('id');

        return $this->integrationSettings
            ->filter(fn ($setting, $integrationId) => $toolsIntegrationIds->contains($integrationId))
            ->reject(fn ($setting) => $this->isIntegrationManuallyRemoved($setting));
    }

    private function isIntegrationManuallyRemoved(mixed $setting): bool
    {
        $settings = is_array($setting->settings ?? null) ? $setting->settings : [];

        return (bool) ($settings['manually_removed'] ?? false);
    }

    /**
     * @return list<string>
     */
    public function enabledIntegrationCodesForKey(): array
    {
        return $this->enabledIntegrationCodes();
    }

    /**
     * @return list<string>
     */
    private function enabledIntegrationCodes(): array
    {
        return $this->integrationSettings
            ->filter(fn ($setting) => (bool) ($setting->isEnabled ?? false))
            ->map(fn ($setting) => (string) ($setting->integration->code ?? ''))
            ->filter(fn (string $code) => $code !== '')
            ->values()
            ->all();
    }

    private function rebuildParameterCalculationRows(): void
    {
        $projectType = ProjectType::tryFrom((string) $this->clientProjectForm->projectType);
        $kpi = Kpi::tryFrom((string) $this->clientProjectForm->kpi);

        if ($projectType === null || $kpi === null) {
            $this->parameterCalculationRows = [];

            return;
        }

        $this->parameterCalculationRows = app(ParameterCalculationSchemeBuilder::class)->build(
            $projectType,
            $kpi,
            $this->enabledIntegrationCodes()
        );
    }

    /**
     * Интеграции, которые не показываем для текущего типа/KPI.
     *
     * @return list<string>
     */
    private function hiddenIntegrationCodes(): array
    {
        // Пока не подключены в продукте - не предлагать в модалке «Деньги»
        $codes = ['1c_check', '1c_ad_budget_flow'];

        $projectType = (string) $this->clientProjectForm->projectType;

        if ($projectType === ProjectType::SEO_PROMOTION->value) {
            $codes[] = 'yandex_direct';

            return $codes;
        }

        if ($projectType !== ProjectType::CONTEXT_AD->value) {
            return $codes;
        }

        $codes[] = 'yandex_search_api';

        if ((string) $this->clientProjectForm->kpi === Kpi::TRAFFIC->value) {
            $codes[] = 'yandex_metrika';
            $codes[] = 'callibri';
        }

        return $codes;
    }

    private function disableHiddenIntegrations(): void
    {
        $hiddenCodes = $this->hiddenIntegrationCodes();
        if ($hiddenCodes === []) {
            return;
        }

        foreach ($this->integrationSettings as $setting) {
            $code = (string) ($setting->integration->code ?? '');
            if (! in_array($code, $hiddenCodes, true)) {
                continue;
            }

            if ((bool) ($setting->isEnabled ?? false)) {
                $setting->isEnabled = false;
            }
        }
    }

    private function integrationIdFromSettingsKey(string $key): ?int
    {
        if (! preg_match('/(?:^|\.)(\d+)\.isEnabled$/', $key, $matches)) {
            return null;
        }

        $integrationId = (int) $matches[1];

        return $integrationId > 0 ? $integrationId : null;
    }

    /**
     * @param  list<array<string, mixed>>|array<int, mixed>  $regions
     */
    private function assertYandexSearchApiPhraseLimit(array $regions): void
    {
        if (PhraseDuplicateHelper::exceedsPhraseLimit($regions)) {
            throw ValidationException::withMessages([
                'regions' => 'В одном клиенто-проекте не больше 200 фраз.',
            ]);
        }
    }

    /**
     * Старый включённый список длиннее 200 можно оставить, если фразы в БД те же.
     * Читаем через IntegrationService, как при открытии формы (в т.ч. двойной JSON).
     *
     * @param  list<array<string, mixed>>|array<int, mixed>  $regions
     */
    private function isUnchangedLegacySearchApiOverLimit(int $integrationId, array $regions): bool
    {
        if (! PhraseDuplicateHelper::exceedsPhraseLimit($regions)) {
            return false;
        }

        $projectId = $this->editingProjectId;
        if ($projectId === null || $projectId <= 0) {
            return false;
        }

        $stored = $this->integrationService
            ->getIntegrationSettingsForProject($projectId)
            ->get($integrationId);

        if ($stored === null || ! (bool) ($stored->isEnabled ?? false)) {
            return false;
        }

        $storedRegions = is_array($stored->settings['regions'] ?? null)
            ? $stored->settings['regions']
            : [];

        return PhraseDuplicateHelper::regionsMatch($storedRegions, $regions);
    }

    private function assertEnabledYandexSearchApiPhraseLimit(int $integrationId): void
    {
        $setting = $this->integrationSettings->get($integrationId);

        if ($setting === null || ($setting->integration->code ?? null) !== 'yandex_search_api') {
            return;
        }

        $regions = is_array($setting->settings['regions'] ?? null)
            ? $setting->settings['regions']
            : [];

        $this->assertYandexSearchApiPhraseLimit($regions);
    }

    private function assertEnabledSearchApiIntegrationsPhraseLimit(): void
    {
        foreach ($this->integrationSettings as $integrationId => $setting) {
            if (! (bool) ($setting->isEnabled ?? false)) {
                continue;
            }

            if (($setting->integration->code ?? null) !== 'yandex_search_api') {
                continue;
            }

            $regions = is_array($setting->settings['regions'] ?? null)
                ? $setting->settings['regions']
                : [];

            if ($this->isUnchangedLegacySearchApiOverLimit((int) $integrationId, $regions)) {
                continue;
            }

            $this->assertYandexSearchApiPhraseLimit($regions);
        }
    }

    /**
     * Для SEO-проектов включаем Google Таблицы, если записи ещё нет.
     * Уже выключенные руками не трогаем. Автоподстановку снимаем при смене типа на контекст.
     */
    private function ensureDefaultGoogleSheetsForSeo(): void
    {
        $integration = $this->integrations()->firstWhere('code', 'google_sheets');

        if ($integration === null) {
            return;
        }

        $isSeo = (string) $this->clientProjectForm->projectType === ProjectType::SEO_PROMOTION->value;

        if (! $isSeo) {
            if ($this->autoEnabledGoogleSheetsForSeo && $this->integrationSettings->has($integration->id)) {
                $this->integrationSettings = $this->integrationSettings
                    ->reject(fn ($setting, $id) => (int) $id === (int) $integration->id)
                    ->mapWithKeys(fn ($setting, $id) => [(int) $id => $setting]);
                $this->autoEnabledGoogleSheetsForSeo = false;
                unset($this->configuredMoneyIntegrations);
            }

            return;
        }

        if ($this->integrationSettings->has($integration->id)) {
            return;
        }

        $projectIntegration = new ProjectIntegrationData;
        $projectIntegration->integration = IntegrationData::from($integration);
        $projectIntegration->isEnabled = true;
        $projectIntegration->settings = [
            'sync_enabled_at' => now()->format('Y-m-d'),
        ];

        $this->integrationSettings[$integration->id] = $projectIntegration;
        $this->integrationSettings = $this->integrationSettings->mapWithKeys(
            fn ($setting, $id) => [(int) $id => $setting]
        );
        $this->autoEnabledGoogleSheetsForSeo = true;
        unset($this->configuredMoneyIntegrations);
    }

    protected function refreshParameterCalculationRows(): void
    {
        $this->rebuildParameterCalculationRows();
    }

    #[Computed]
    public function managers()
    {
        return $this->userService->getManagers();
    }

    #[Computed]
    public function specialists()
    {
        $agencyId = Auth::user()?->agencies()->first()?->id;

        return $agencyId
            ? $this->userService->getByAgency((int) $agencyId, with: ['roles'])
            : collect();
    }

    /**
     * @return list<array{label: string, value: int|null}>
     */
    #[Computed]
    public function specialistSelectOptions(): array
    {
        return $this->mapUsersToSelectOptions($this->specialists);
    }

    /**
     * @param  Collection<int, UserData>  $users
     * @return list<array{label: string, value: int|null}>
     */
    private function mapUsersToSelectOptions(Collection $users): array
    {
        return $users
            ->map(fn ($user) => [
                'label' => $this->formatUserSelectLabel($user),
                'value' => $user->id,
            ])
            ->values()
            ->all();
    }

    private function formatUserSelectLabel(object $user): string
    {
        $name = trim(($user->first_name ?? '').' '.($user->last_name ?? ''));
        $role = collect($user->roles ?? [])
            ->map(fn ($role) => $role->display_name ?? $role['display_name'] ?? null)
            ->filter()
            ->first();

        if ($role === null || $role === '') {
            return $name;
        }

        return $name.' ('.$role.')';
    }

    #[Computed]
    public function isYandexSearchApiConfigured(): bool
    {
        return filled(config('services.yandex_search_api.api_key'))
            && filled(config('services.yandex_search_api.folder_id'));
    }

    #[Computed]
    public function isYandexDirectOAuthConfigured(): bool
    {
        return filled(config('services.yandex_direct.client_id'))
            && filled(config('services.yandex_direct.client_secret'));
    }

    #[Computed]
    public function isBitrix24AgencyConfigured(): bool
    {
        $agency = $this->currentAgency();

        return $agency !== null && $agency->isBitrix24Configured();
    }

    #[Computed]
    public function isGoogleSheetsAgencyConfigured(): bool
    {
        $agency = $this->currentAgency();

        return $agency !== null
            && $agency->isGoogleSheetsSpreadsheetConfigured()
            && app(GoogleSheetsServiceAccountCredentials::class)->isConfigured();
    }

    private function currentAgency(): ?Agency
    {
        $agencyId = (int) (session('current_agency_id') ?? 0);

        if ($agencyId <= 0) {
            $agencyId = (int) (Auth::user()?->agencies()->first()?->id ?? 0);
        }

        if ($agencyId <= 0) {
            return null;
        }

        return Agency::query()->find($agencyId);
    }

    #[Computed]
    public function moneyIntegrationDisabledReasons(): array
    {
        $reasons = [];

        if (! $this->isBitrix24AgencyConfigured) {
            $reasons['bitrix24'] = 'Сначала укажите URL портала и вебхук в настройках агентства';
        }

        if (! $this->isGoogleSheetsAgencyConfigured) {
            $agency = $this->currentAgency();
            $hasUrl = $agency !== null && $agency->isGoogleSheetsSpreadsheetConfigured();
            $hasKey = app(GoogleSheetsServiceAccountCredentials::class)->isConfigured();

            if (! $hasUrl && ! $hasKey) {
                $reasons['google_sheets'] = 'Сначала укажите ссылку на таблицу в настройках агентства и положите ключ служебной учётки на сервер';
            } elseif (! $hasUrl) {
                $reasons['google_sheets'] = 'Сначала укажите ссылку на таблицу в настройках агентства';
            } else {
                $reasons['google_sheets'] = 'Сначала положите ключ служебной учётки на сервер';
            }
        }

        return $reasons;
    }

    #[Computed]
    public function isSelectedIntegrationPlatformConfigured(): bool
    {
        $code = $this->selectedIntegration?->integration->code ?? null;

        return match ($code) {
            'yandex_search_api' => $this->isYandexSearchApiConfigured,
            'yandex_direct' => $this->isYandexDirectOAuthConfigured,
            'yandex_metrika' => $this->isYandexMetrikaOAuthConfigured,
            'google_sheets' => $this->isGoogleSheetsAgencyConfigured,
            'bitrix24' => $this->isBitrix24AgencyConfigured,
            default => true,
        };
    }

    public function selectIntegration(string $code)
    {
        $this->ensureCanEdit();

        if ($code === 'bitrix24' && ! $this->isBitrix24AgencyConfigured) {
            return;
        }

        if (in_array($code, $this->hiddenIntegrationCodes(), true)) {
            return;
        }

        $integration = $this->integrations()->firstWhere('code', $code);

        if ($integration === null) {
            return;
        }

        $existingSetting = $this->integrationSettings->get($integration->id);
        $existingIsManuallyRemoved = $existingSetting !== null && $this->isIntegrationManuallyRemoved($existingSetting);

        // Из списка «Добавить» без ссылки/ключа не открываем; уже добавленную карточку открыть можно.
        if ($code === 'google_sheets'
            && ! $this->isGoogleSheetsAgencyConfigured
            && ($existingSetting === null || $existingIsManuallyRemoved)
        ) {
            return;
        }

        if ($existingSetting !== null && ! $existingIsManuallyRemoved) {
            $this->selectedIntegration = $existingSetting;
        } else {
            $integrationSettingsFactory = new IntegrationSettingsFactory;
            $selectedIntegration = new ProjectIntegrationData;
            $selectedIntegration->integration = IntegrationData::from($integration);
            $selectedIntegration->isEnabled = false;
            $selectedIntegration->settings = $integrationSettingsFactory->create($code)->toArray();
            $this->selectedIntegration = $selectedIntegration;
        }

        $listModalName = match ($integration->category) {
            IntegrationCategory::TOOLS => 'tools-integrations-modal',
            IntegrationCategory::MONEY => 'money-integrations-modal',
            IntegrationCategory::ANALYTICS => 'analytics-integrations-modal',
        };

        $this->dispatch('modal-hide', name: $listModalName);
        $this->integrationModalBodyRevision++;
        $this->dispatch('modal-show', name: 'integration-settings-modal');
    }

    public function setIntegrationSettings(int $integrationId, array $settings)
    {
        $this->ensureCanEdit();

        $integration = $this->integrations()->firstWhere('id', $integrationId);

        if ($integration !== null
            && in_array((string) $integration->code, $this->hiddenIntegrationCodes(), true)
        ) {
            return;
        }

        $projectIntegrationData = new ProjectIntegrationData;
        $projectIntegrationData->integration = IntegrationData::from($integration);
        $settingsCollection = collect($settings);
        $projectIntegrationData->isEnabled = $settingsCollection->pull('is_enabled', false);
        $previousSettings = is_array($this->integrationSettings->get($integrationId)?->settings ?? null)
            ? $this->integrationSettings->get($integrationId)->settings
            : [];
        $projectIntegrationData->settings = IntegrationSyncIssueStatus::mergePreserved(
            $previousSettings,
            $settingsCollection->toArray()
        );

        if ($integration?->code === 'google_sheets') {
            unset(
                $projectIntegrationData->settings['document_id'],
                $projectIntegrationData->settings['documentId'],
                $projectIntegrationData->settings['oauth_token'],
                $projectIntegrationData->settings['refresh_token'],
                $projectIntegrationData->settings['token_expires_at'],
                $projectIntegrationData->settings['oauth_google_user_id'],
                $projectIntegrationData->settings['oauth_google_email'],
                $projectIntegrationData->settings['oauth_google_display_name'],
                $projectIntegrationData->settings['oauth_google_avatar_url'],
                $projectIntegrationData->settings['manually_removed'],
            );

            if (($projectIntegrationData->isEnabled ?? false)
                && blank($projectIntegrationData->settings['sync_enabled_at'] ?? null)
            ) {
                $projectIntegrationData->settings['sync_enabled_at'] = now()->format('Y-m-d');
            }

            if (! ($projectIntegrationData->isEnabled ?? false)) {
                unset($projectIntegrationData->settings['sync_enabled_at']);
            }

            $this->autoEnabledGoogleSheetsForSeo = false;
        }

        if ($integration?->code === 'yandex_search_api') {
            $regions = $projectIntegrationData->settings['regions'] ?? [];

            if (! is_array($regions)) {
                throw ValidationException::withMessages([
                    'regions' => 'Проверьте регионы и фразы: нужны код региона, непустые фразы без дубликатов.',
                ]);
            }

            $isEnabled = (bool) ($projectIntegrationData->isEnabled ?? false);

            if ($isEnabled
                && PhraseDuplicateHelper::exceedsPhraseLimit($regions)
                && ! $this->isUnchangedLegacySearchApiOverLimit($integrationId, $regions)
            ) {
                $this->assertYandexSearchApiPhraseLimit($regions);
            }

            if ($isEnabled && ! PhraseDuplicateHelper::isValidForSave($regions)) {
                throw ValidationException::withMessages([
                    'regions' => 'Проверьте регионы и фразы: нужны код региона, непустые фразы без дубликатов.',
                ]);
            }
        }

        if ($integration?->code === 'yandex_metrika') {
            $projectType = (string) $this->clientProjectForm->projectType;
            $reports = YandexMetrikaIntegrationSettingsData::reportsPackageFor($projectType);
            $projectIntegrationData->settings['reports'] = $reports;
            $projectIntegrationData->settings['goals_count_source'] = YandexMetrikaIntegrationSettingsData::normalizeGoalsCountSource(
                $projectIntegrationData->settings['goals_count_source'] ?? null
            );

            if ($projectType === ProjectType::SEO_PROMOTION->value) {
                $projectIntegrationData->settings['goals_count_source'] = YandexMetrikaIntegrationSettingsData::DEFAULT_GOALS_COUNT_SOURCE;
            }

            $needsGoals = ($reports['goals_search_engines'] ?? false)
                || ($reports['goals_utm'] ?? false)
                || ($reports['goals_conversions'] ?? false)
                || ($reports['goals_direct_summary'] ?? false);

            if ($needsGoals) {
                $goals = YandexMetrikaIntegrationSettingsData::normalizeGoalIds(
                    $projectIntegrationData->settings['goals'] ?? []
                );

                if ($goals === []) {
                    throw ValidationException::withMessages([
                        'goals' => 'Выберите хотя бы одну цель',
                    ]);
                }

                $projectIntegrationData->settings['goals'] = $goals;
                $projectIntegrationData->settings['goals_metric'] = YandexMetrikaIntegrationSettingsData::normalizeGoalsMetric(
                    $projectIntegrationData->settings['goals_metric'] ?? null
                );
            }

            if ($reports['goals_utm'] ?? false) {
                $projectIntegrationData->settings['utm_filter_mode'] = YandexMetrikaIntegrationSettingsData::normalizeUtmFilterMode(
                    $projectIntegrationData->settings['utm_filter_mode'] ?? null
                );
                $projectIntegrationData->settings['utm_source'] = trim((string) ($projectIntegrationData->settings['utm_source'] ?? ''));
                $projectIntegrationData->settings['utm_medium'] = trim((string) ($projectIntegrationData->settings['utm_medium'] ?? ''));
                $projectIntegrationData->settings['utm_campaign'] = trim((string) ($projectIntegrationData->settings['utm_campaign'] ?? ''));
            }

            if (($reports['visits_search_engines'] ?? false)
                || ($reports['visits_search_queries'] ?? false)
                || ($reports['visits_geo'] ?? false)
            ) {
                $projectIntegrationData->settings['visits_metric'] = YandexMetrikaIntegrationSettingsData::normalizeVisitsMetric(
                    $projectIntegrationData->settings['visits_metric'] ?? null
                );
            }

            if ($reports['visits_search_engines'] ?? false) {
                $searchEnginesAll = (bool) ($projectIntegrationData->settings['search_engines_all'] ?? true);
                $projectIntegrationData->settings['search_engines_all'] = $searchEnginesAll;
                $projectIntegrationData->settings['search_engines'] = $searchEnginesAll
                    ? []
                    : YandexMetrikaIntegrationSettingsData::normalizeSearchEngineIds(
                        $projectIntegrationData->settings['search_engines'] ?? []
                    );
                unset($projectIntegrationData->settings['search_engines_display']);
            }

            if ($reports['visits_search_queries'] ?? false) {
                $projectIntegrationData->settings['search_queries_minus'] = (string) (
                    $projectIntegrationData->settings['search_queries_minus'] ?? ''
                );
            }
        }

        if ($integration?->code === 'bitrix24') {
            $normalized = Bitrix24ProjectSettingsValidator::normalize(
                $projectIntegrationData->settings,
                (bool) $projectIntegrationData->isEnabled
            );
            $errors = Bitrix24ProjectSettingsValidator::errors(
                (bool) $projectIntegrationData->isEnabled,
                $normalized,
                $this->isBitrix24AgencyConfigured
            );

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $projectIntegrationData->settings = $normalized;
        }

        $this->integrationSettings[$integrationId] = $projectIntegrationData;
        // Пересоздаём коллекцию, чтобы Livewire точно увидел изменение для UI схем.
        $this->integrationSettings = $this->integrationSettings->mapWithKeys(
            fn ($setting, $id) => [(int) $id => $setting]
        );
        unset($this->configuredMoneyIntegrations, $this->configuredAnalyticsIntegrations, $this->configuredToolsIntegrations);
        $this->refreshParameterCalculationRows();
        $this->markPendingChanges();
    }

    public function loadCallibriProjects(string $email, string $token, ?string $includeSiteId = null): array
    {
        $this->ensureCanEdit();

        if (trim($email) === '' || trim($token) === '') {
            return ['error' => 'Укажите email и API token'];
        }

        try {
            $projects = app(CallibriService::class)
                ->listSites(
                    $email,
                    $token,
                    $includeSiteId !== null && $includeSiteId !== '' ? (int) $includeSiteId : null
                )
                ->map(fn (array $site) => [
                    'value' => (string) $site['id'],
                    'label' => $site['label'],
                ])
                ->values()
                ->all();

            return ['projects' => $projects];
        } catch (CallibriApiException $e) {
            report($e);

            return ['error' => 'Не удалось загрузить проекты Callibri. Проверьте email и token.'];
        } catch (Throwable $e) {
            report($e);

            return ['error' => 'Не удалось загрузить проекты Callibri.'];
        }
    }

    public function testCallibriIntegration(array $settings, string $date): array
    {
        $this->ensureCanEdit();

        if (trim($settings['email'] ?? '') === '' || trim($settings['token'] ?? '') === '') {
            return ['error' => 'Укажите email и API token'];
        }

        if (empty($settings['site_id'])) {
            return ['error' => 'Выберите проект Callibri'];
        }

        if (empty($settings['appeals_type'])) {
            return ['error' => 'Выберите хотя бы один тип обращений'];
        }

        try {
            $parsedDate = Carbon::createFromFormat('Y-m-d', $date);

            if ($parsedDate === false) {
                $parsedDate = Carbon::createFromFormat('d.m.Y', $date);
            }

            if ($parsedDate === false) {
                return ['error' => 'Укажите корректную дату'];
            }

            $count = app(CallibriService::class)->countLeadsForDate($settings, $parsedDate);

            return ['count' => $count];
        } catch (CallibriApiException $e) {
            return ['error' => 'Ошибка API Callibri. Проверьте настройки интеграции.'];
        } catch (Throwable $e) {
            return ['error' => 'Не удалось проверить интеграцию.'];
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{count?: int, error?: string}
     */
    public function testYandexMetrikaGoalsSearchEnginesIntegration(array $settings, string $date): array
    {
        $this->ensureCanEdit();

        if (trim((string) ($settings['oauth_token'] ?? '')) === '') {
            return ['error' => 'Сначала авторизуйтесь через Яндекс Метрику'];
        }

        if ((int) ($settings['counter_id'] ?? 0) <= 0) {
            return ['error' => 'Выберите счётчик Яндекс Метрики'];
        }

        $reports = is_array($settings['reports'] ?? null) ? $settings['reports'] : [];
        if (! ($reports['goals_search_engines'] ?? false)) {
            return ['error' => 'Включите отчёт «Достижение целей из отчета Поисковые системы»'];
        }

        if (YandexMetrikaIntegrationSettingsData::normalizeGoalIds($settings['goals'] ?? []) === []) {
            return ['error' => 'Выберите хотя бы одну цель'];
        }

        try {
            $parsedDate = Carbon::createFromFormat('Y-m-d', $date);

            if ($parsedDate === false) {
                $parsedDate = Carbon::createFromFormat('d.m.Y', $date);
            }

            if ($parsedDate === false) {
                return ['error' => 'Укажите корректную дату'];
            }

            $count = app(YandexMetrikaService::class)->countSearchEnginesGoalsForDate($settings, $parsedDate);

            return ['count' => $count];
        } catch (Throwable $e) {
            report($e);

            return ['error' => 'Не удалось проверить интеграцию Яндекс Метрики.'];
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{count?: int, error?: string}
     */
    public function testYandexMetrikaVisitsSearchEnginesIntegration(array $settings, string $date): array
    {
        $this->ensureCanEdit();

        if (trim((string) ($settings['oauth_token'] ?? '')) === '') {
            return ['error' => 'Сначала авторизуйтесь через Яндекс Метрику'];
        }

        if ((int) ($settings['counter_id'] ?? 0) <= 0) {
            return ['error' => 'Выберите счётчик Яндекс Метрики'];
        }

        $reports = is_array($settings['reports'] ?? null) ? $settings['reports'] : [];
        if (! ($reports['visits_search_engines'] ?? false)) {
            return ['error' => 'Включите отчёт «Переходы из отчета Поисковые системы»'];
        }

        try {
            $parsedDate = Carbon::createFromFormat('Y-m-d', $date);

            if ($parsedDate === false) {
                $parsedDate = Carbon::createFromFormat('d.m.Y', $date);
            }

            if ($parsedDate === false) {
                return ['error' => 'Укажите корректную дату'];
            }

            $count = app(YandexMetrikaService::class)->countSearchEnginesVisitsForDate($settings, $parsedDate);

            return ['count' => $count];
        } catch (Throwable $e) {
            report($e);

            return ['error' => 'Не удалось проверить интеграцию Яндекс Метрики.'];
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{count?: int, error?: string}
     */
    public function testYandexMetrikaVisitsSearchQueriesIntegration(array $settings, string $date): array
    {
        $this->ensureCanEdit();

        if (trim((string) ($settings['oauth_token'] ?? '')) === '') {
            return ['error' => 'Сначала авторизуйтесь через Яндекс Метрику'];
        }

        if ((int) ($settings['counter_id'] ?? 0) <= 0) {
            return ['error' => 'Выберите счётчик Яндекс Метрики'];
        }

        $reports = is_array($settings['reports'] ?? null) ? $settings['reports'] : [];
        if (! ($reports['visits_search_queries'] ?? false)) {
            return ['error' => 'Включите отчёт «Переходы из отчета Поисковые запросы»'];
        }

        try {
            $parsedDate = Carbon::createFromFormat('Y-m-d', $date);

            if ($parsedDate === false) {
                $parsedDate = Carbon::createFromFormat('d.m.Y', $date);
            }

            if ($parsedDate === false) {
                return ['error' => 'Укажите корректную дату'];
            }

            $count = app(YandexMetrikaService::class)->countSearchQueriesVisitsForDate($settings, $parsedDate);

            return ['count' => $count];
        } catch (Throwable $e) {
            report($e);

            return ['error' => 'Не удалось проверить интеграцию Яндекс Метрики.'];
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{count?: int, error?: string}
     */
    public function testYandexMetrikaVisitsGeoIntegration(array $settings, string $date): array
    {
        $this->ensureCanEdit();

        if (trim((string) ($settings['oauth_token'] ?? '')) === '') {
            return ['error' => 'Сначала авторизуйтесь через Яндекс Метрику'];
        }

        if ((int) ($settings['counter_id'] ?? 0) <= 0) {
            return ['error' => 'Выберите счётчик Яндекс Метрики'];
        }

        $reports = is_array($settings['reports'] ?? null) ? $settings['reports'] : [];
        if (! ($reports['visits_geo'] ?? false)) {
            return ['error' => 'Включите отчёт «Переходы из отчета География»'];
        }

        try {
            $parsedDate = Carbon::createFromFormat('Y-m-d', $date);

            if ($parsedDate === false) {
                $parsedDate = Carbon::createFromFormat('d.m.Y', $date);
            }

            if ($parsedDate === false) {
                return ['error' => 'Укажите корректную дату'];
            }

            $count = app(YandexMetrikaService::class)->countGeoVisitsForDate($settings, $parsedDate);

            return ['count' => $count];
        } catch (Throwable $e) {
            report($e);

            return ['error' => 'Не удалось проверить интеграцию Яндекс Метрики.'];
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{count?: int, error?: string}
     */
    public function testYandexMetrikaGoalsUtmIntegration(array $settings, string $date): array
    {
        $this->ensureCanEdit();

        if (trim((string) ($settings['oauth_token'] ?? '')) === '') {
            return ['error' => 'Сначала авторизуйтесь через Яндекс Метрику'];
        }

        if ((int) ($settings['counter_id'] ?? 0) <= 0) {
            return ['error' => 'Выберите счётчик Яндекс Метрики'];
        }

        $reports = is_array($settings['reports'] ?? null) ? $settings['reports'] : [];
        if (! ($reports['goals_utm'] ?? false)) {
            return ['error' => 'Включите отчёт «Достижение целей из отчета UTM-метки»'];
        }

        if (YandexMetrikaIntegrationSettingsData::normalizeGoalIds($settings['goals'] ?? []) === []) {
            return ['error' => 'Выберите хотя бы одну цель'];
        }

        try {
            $parsedDate = Carbon::createFromFormat('Y-m-d', $date);

            if ($parsedDate === false) {
                $parsedDate = Carbon::createFromFormat('d.m.Y', $date);
            }

            if ($parsedDate === false) {
                return ['error' => 'Укажите корректную дату'];
            }

            $count = app(YandexMetrikaService::class)->countUtmGoalsForDate($settings, $parsedDate);

            return ['count' => $count];
        } catch (Throwable $e) {
            report($e);

            return ['error' => 'Не удалось проверить интеграцию Яндекс Метрики.'];
        }
    }

    public function testYandexMetrikaGoalsConversionsIntegration(array $settings, string $date): array
    {
        $this->ensureCanEdit();

        if (trim((string) ($settings['oauth_token'] ?? '')) === '') {
            return ['error' => 'Сначала авторизуйтесь через Яндекс Метрику'];
        }

        if ((int) ($settings['counter_id'] ?? 0) <= 0) {
            return ['error' => 'Выберите счётчик Яндекс Метрики'];
        }

        $reports = is_array($settings['reports'] ?? null) ? $settings['reports'] : [];
        if (! ($reports['goals_conversions'] ?? false)) {
            return ['error' => 'Включите отчёт «Достижение целей из отчета Конверсии»'];
        }

        if (YandexMetrikaIntegrationSettingsData::normalizeGoalIds($settings['goals'] ?? []) === []) {
            return ['error' => 'Выберите хотя бы одну цель'];
        }

        try {
            $parsedDate = Carbon::createFromFormat('Y-m-d', $date);

            if ($parsedDate === false) {
                $parsedDate = Carbon::createFromFormat('d.m.Y', $date);
            }

            if ($parsedDate === false) {
                return ['error' => 'Укажите корректную дату'];
            }

            $count = app(YandexMetrikaService::class)->countConversionsGoalsForDate($settings, $parsedDate);

            return ['count' => $count];
        } catch (Throwable $e) {
            report($e);

            return ['error' => 'Не удалось проверить интеграцию Яндекс Метрики.'];
        }
    }

    public function testYandexMetrikaGoalsDirectSummaryIntegration(array $settings, string $date): array
    {
        $this->ensureCanEdit();

        if (trim((string) ($settings['oauth_token'] ?? '')) === '') {
            return ['error' => 'Сначала авторизуйтесь через Яндекс Метрику'];
        }

        if ((int) ($settings['counter_id'] ?? 0) <= 0) {
            return ['error' => 'Выберите счётчик Яндекс Метрики'];
        }

        $reports = is_array($settings['reports'] ?? null) ? $settings['reports'] : [];
        if (! ($reports['goals_direct_summary'] ?? false)) {
            return ['error' => 'Включите отчёт «Достижение целей из отчета Директ, сводка»'];
        }

        if (YandexMetrikaIntegrationSettingsData::normalizeGoalIds($settings['goals'] ?? []) === []) {
            return ['error' => 'Выберите хотя бы одну цель'];
        }

        try {
            $parsedDate = Carbon::createFromFormat('Y-m-d', $date);

            if ($parsedDate === false) {
                $parsedDate = Carbon::createFromFormat('d.m.Y', $date);
            }

            if ($parsedDate === false) {
                return ['error' => 'Укажите корректную дату'];
            }

            $count = app(YandexMetrikaService::class)->countDirectSummaryGoalsForDate($settings, $parsedDate);

            return ['count' => $count];
        } catch (Throwable $e) {
            report($e);

            return ['error' => 'Не удалось проверить интеграцию Яндекс Метрики.'];
        }
    }

    /**
     * @return array{url?: string, cache_data_id?: string, error?: string}
     */
    public function prepareYandexDirectOAuth(bool $popup = true): array
    {
        $this->ensureCanEdit();
        $this->ensureSelectedIntegration('yandex_direct');

        if (! $this->isYandexDirectOAuthConfigured) {
            return [
                'error' => 'Интеграция Яндекс.Директ не настроена на сервере. Обратитесь к администратору.',
            ];
        }

        $cacheDataId = (string) Str::uuid();

        Cache::put(
            'integration_data_'.$cacheDataId,
            $this->buildOAuthCachePayload(),
            now()->addMinutes(15)
        );

        $url = route('yandex_direct.oauth.redirect', [
            'project_id' => $this->clientProjectForm->id,
            'cache_data_id' => $cacheDataId,
            'popup' => $popup ? 1 : 0,
        ]);

        return [
            'url' => $url,
            'cache_data_id' => $cacheDataId,
        ];
    }

    /**
     * @return array{settings?: array<string, mixed>, pending?: bool}
     */
    public function pullYandexDirectOAuthResult(string $cacheDataId): array
    {
        $this->ensureCanEdit();

        if (trim($cacheDataId) === '') {
            return ['pending' => true];
        }

        $settings = Cache::pull('yandex_direct_oauth_result_'.$cacheDataId);

        if (! is_array($settings) || $settings === []) {
            return ['pending' => true];
        }

        return ['settings' => $settings];
    }

    /**
     * @return array{applied?: bool, pending?: bool}
     */
    public function finalizeYandexDirectOAuth(string $cacheDataId): array
    {
        $this->ensureCanEdit();

        $cacheDataId = trim($cacheDataId);

        if ($cacheDataId === '') {
            return ['pending' => true];
        }

        $settings = Cache::pull('yandex_direct_oauth_result_'.$cacheDataId);

        if (! is_array($settings) || $settings === []) {
            return ['pending' => true];
        }

        $this->selectIntegration('yandex_direct');
        $this->applyYandexDirectOAuthTokens($settings);
        $this->dispatch('modal-show', name: 'integration-settings-modal');

        return ['applied' => true];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function applyYandexDirectOAuthFromBroadcast(array $settings, ?int $integrationId = null): void
    {
        $this->ensureCanEdit();

        $this->selectIntegration('yandex_direct');

        if ($integrationId !== null
            && $this->selectedIntegration?->integration?->id !== $integrationId) {
            return;
        }

        if ($settings === []) {
            return;
        }

        $this->applyYandexDirectOAuthTokens($settings);
        $this->dispatch('modal-show', name: 'integration-settings-modal');
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    #[On('yandex-direct-oauth-received')]
    public function handleYandexDirectOAuthReceived(
        ?array $settings = null,
        ?string $cacheDataId = null,
        ?int $integrationId = null
    ): void {
        $this->ensureCanEdit();

        if (is_array($settings) && $settings !== []) {
            $this->applyYandexDirectOAuthFromBroadcast($settings, $integrationId);

            return;
        }

        if (filled($cacheDataId)) {
            $this->finalizeYandexDirectOAuth($cacheDataId);
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function applyYandexDirectOAuthTokens(array $settings): void
    {
        $this->ensureCanEdit();
        $this->ensureSelectedIntegration('yandex_direct');

        if ($this->selectedIntegration?->integration === null) {
            return;
        }

        $integrationId = $this->selectedIntegration->integration->id;
        $existingToken = (string) ($this->selectedIntegration->settings['oauth_token'] ?? '');
        $newToken = (string) ($settings['oauth_token'] ?? '');

        if ($existingToken !== '' && $existingToken === $newToken && ($this->selectedIntegration->isEnabled ?? false)) {
            $mergedSettings = $this->selectedIntegration->settings ?? [];
        } else {
            $mergedSettings = array_merge(
                $this->selectedIntegration->settings ?? [],
                [
                    'oauth_token' => $settings['oauth_token'] ?? null,
                    'refresh_token' => $settings['refresh_token'] ?? null,
                    'token_expires_at' => $settings['token_expires_at'] ?? null,
                    'sync_enabled_at' => now()->format('Y-m-d'),
                ],
                $this->extractYandexDirectOAuthProfile($settings)
            );

            $this->selectedIntegration->isEnabled = true;
            $this->selectedIntegration->settings = $mergedSettings;

            $projectIntegrationData = new ProjectIntegrationData;
            $projectIntegrationData->integration = $this->selectedIntegration->integration;
            $projectIntegrationData->isEnabled = true;
            $projectIntegrationData->settings = $mergedSettings;
            $this->integrationSettings[$integrationId] = $projectIntegrationData;
            $this->refreshParameterCalculationRows();

            $this->integrationModalBodyRevision++;
            $this->markPendingChanges();
        }

        $oauthToken = (string) ($mergedSettings['oauth_token'] ?? '');
        $loginsResult = $oauthToken !== ''
            ? $this->loadYandexDirectLogins($oauthToken)
            : ['error' => 'Сначала авторизуйтесь через Яндекс.Директ'];

        $this->dispatch(
            'yandex-direct-oauth-applied',
            settings: array_merge(
                [
                    'oauth_token' => $mergedSettings['oauth_token'] ?? null,
                    'refresh_token' => $mergedSettings['refresh_token'] ?? null,
                    'token_expires_at' => $mergedSettings['token_expires_at'] ?? null,
                    'sync_enabled_at' => $mergedSettings['sync_enabled_at'] ?? null,
                    'is_enabled' => true,
                ],
                $this->extractYandexDirectOAuthProfile($mergedSettings)
            ),
            logins: $loginsResult['logins'] ?? [],
            loginsError: $loginsResult['error'] ?? null,
            integrationId: $integrationId,
        );
    }

    /**
     * @return array{
     *     profile?: array<string, string|null>,
     *     error?: string
     * }
     */
    public function loadYandexDirectOAuthProfile(string $oauthToken): array
    {
        $this->ensureCanEdit();

        if (trim($oauthToken) === '') {
            return ['error' => 'Сначала авторизуйтесь через Яндекс.Директ'];
        }

        try {
            $profile = app(YandexDirectService::class)->fetchOauthUserProfile($oauthToken);
        } catch (Throwable $e) {
            report($e);

            return ['error' => 'Не удалось получить данные аккаунта Яндекса'];
        }

        if ($profile === null) {
            return ['error' => 'Не удалось получить данные аккаунта Яндекса'];
        }

        $this->ensureSelectedIntegration('yandex_direct');

        if ($this->selectedIntegration?->integration !== null) {
            $integrationId = $this->selectedIntegration->integration->id;
            $mergedSettings = array_merge(
                $this->selectedIntegration->settings ?? [],
                $profile
            );

            $this->selectedIntegration->settings = $mergedSettings;

            if ($this->integrationSettings->has($integrationId)) {
                $this->integrationSettings[$integrationId]->settings = $mergedSettings;
            } else {
                $projectIntegrationData = new ProjectIntegrationData;
                $projectIntegrationData->integration = $this->selectedIntegration->integration;
                $projectIntegrationData->isEnabled = $this->selectedIntegration->isEnabled ?? false;
                $projectIntegrationData->settings = $mergedSettings;
                $this->integrationSettings[$integrationId] = $projectIntegrationData;
                $this->refreshParameterCalculationRows();
            }
        }

        return ['profile' => $profile];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, string|null>
     */
    private function extractYandexDirectOAuthProfile(array $settings): array
    {
        return [
            'oauth_yandex_user_id' => isset($settings['oauth_yandex_user_id'])
                ? (string) $settings['oauth_yandex_user_id']
                : null,
            'oauth_yandex_login' => isset($settings['oauth_yandex_login'])
                ? (string) $settings['oauth_yandex_login']
                : null,
            'oauth_yandex_display_name' => isset($settings['oauth_yandex_display_name'])
                ? (string) $settings['oauth_yandex_display_name']
                : null,
            'oauth_yandex_avatar_url' => isset($settings['oauth_yandex_avatar_url'])
                ? (string) $settings['oauth_yandex_avatar_url']
                : null,
        ];
    }

    /**
     * @return array{logins?: array<int, array{value: string, label: string}>, error?: string}
     */
    public function loadYandexDirectLogins(string $oauthToken): array
    {
        $this->ensureCanEdit();

        if (trim($oauthToken) === '') {
            return ['error' => 'Сначала авторизуйтесь через Яндекс.Директ'];
        }

        try {
            $resolved = app(YandexDirectService::class)->resolveClientLogins($oauthToken);

            $logins = $resolved['logins']
                ->map(fn (array $login) => [
                    'value' => (string) $login['value'],
                    'label' => (string) $login['label'],
                ])
                ->values()
                ->all();

            if ($logins === []) {
                return [
                    'error' => $resolved['error'] ?? 'Не найдено доступных логинов Яндекс.Директ',
                ];
            }

            return ['logins' => $logins];
        } catch (Throwable $e) {
            report($e);

            return ['error' => 'Не удалось загрузить логины Яндекс.Директ'];
        }
    }

    protected function buildOAuthCachePayload(): array
    {
        return [
            'integrationSettings' => $this->integrationSettings
                ->map(fn (ProjectIntegrationData $item) => $item->toArray())
                ->all(),
            'clientProjectForm' => $this->clientProjectForm->all(),
            'bonusGuaranteeForm' => $this->bonusGuaranteeForm->all(),
            'utmMappingForm' => $this->utmMappingForm->all(),
        ];
    }

    private function restoreFromOAuthCache(array $cachedData): void
    {
        if (isset($cachedData['clientProjectForm']) && is_array($cachedData['clientProjectForm'])) {
            $this->clientProjectForm->fill($cachedData['clientProjectForm']);
        }

        if (isset($cachedData['bonusGuaranteeForm']) && is_array($cachedData['bonusGuaranteeForm'])) {
            $this->bonusGuaranteeForm->fill($cachedData['bonusGuaranteeForm']);
        }

        if (isset($cachedData['utmMappingForm']) && is_array($cachedData['utmMappingForm'])) {
            $this->utmMappingForm->fill($cachedData['utmMappingForm']);
        }

        if (! isset($cachedData['integrationSettings']) || ! is_array($cachedData['integrationSettings'])) {
            return;
        }

        foreach ($cachedData['integrationSettings'] as $id => $setting) {
            if (! is_array($setting)) {
                continue;
            }

            $integrationData = new ProjectIntegrationData;
            $integrationData->integration = IntegrationData::from($setting['integration']);
            $integrationData->settings = $setting['settings'] ?? [];
            $integrationData->isEnabled = $setting['isEnabled'] ?? false;
            $this->integrationSettings[$id] = $integrationData;
        }
    }

    /**
     * @return array{phrases: string[], error?: string}
     */
    public function parsePhrasesFromDocx(): array
    {
        $this->ensureCanEdit();

        $this->validate([
            'phraseDocxFile' => 'required|file|mimes:docx|max:5120',
        ]);

        try {
            $phrases = app(YandexSearchApiPhraseParser::class)
                ->parseFromPath($this->phraseDocxFile->getRealPath());
        } catch (Throwable $exception) {
            $this->reset('phraseDocxFile');

            return ['phrases' => [], 'error' => $exception->getMessage()];
        }

        $this->reset('phraseDocxFile');

        if ($phrases === []) {
            return ['phrases' => [], 'error' => 'В файле не найдено фраз.'];
        }

        return ['phrases' => $phrases];
    }

    protected function ensureSelectedIntegration(string $code): void
    {
        if ($this->selectedIntegration?->integration?->code === $code) {
            return;
        }

        $integration = $this->integrations()->firstWhere('code', $code);

        if ($integration === null) {
            return;
        }

        if ($this->selectedIntegration === null) {
            $this->selectedIntegration = new ProjectIntegrationData;
            $this->selectedIntegration->isEnabled = false;
            $this->selectedIntegration->settings = [];
        }

        $this->selectedIntegration->integration = IntegrationData::from($integration);
    }

    public function removeIntegration(int $integrationId)
    {
        $this->ensureCanEdit();

        $setting = $this->integrationSettings->get($integrationId);
        $code = (string) ($setting?->integration?->code ?? '');

        // Для SEO автоподстановка смотрит на отсутствие записи. После ручного удаления
        // оставляем выключенный маркер, чтобы интеграция не вернулась после сохранения.
        if ($code === 'google_sheets' && $setting !== null) {
            $this->autoEnabledGoogleSheetsForSeo = false;
            $setting->isEnabled = false;
            $settings = is_array($setting->settings) ? $setting->settings : [];
            unset($settings['sync_enabled_at']);
            $settings['manually_removed'] = true;
            $setting->settings = $settings;
            $this->integrationSettings[$integrationId] = $setting;
        } else {
            $this->integrationSettings->forget($integrationId);
        }

        $this->integrationSettings = $this->integrationSettings->mapWithKeys(
            fn ($setting, $id) => [(int) $id => $setting]
        );
        unset($this->configuredMoneyIntegrations, $this->configuredAnalyticsIntegrations, $this->configuredToolsIntegrations);
        $this->refreshParameterCalculationRows();
        $this->markPendingChanges();
    }

    public function setIntegrationEnabled(int $integrationId, bool $isEnabled)
    {
        $this->ensureCanEdit();

        if ($isEnabled) {
            $this->assertEnabledYandexSearchApiPhraseLimit($integrationId);
        }

        $this->integrationSettings[$integrationId]->isEnabled = $isEnabled;
        $this->refreshParameterCalculationRows();
        $this->markPendingChanges();
    }

    public function addRegion()
    {
        $this->ensureCanEdit();

        $this->clientProjectForm->promotionRegions[] = null;
        $this->markPendingChanges();
    }

    public function addAssistant()
    {
        $this->ensureCanEdit();

        $this->clientProjectForm->assistants[] = null;
        $this->markPendingChanges();
    }

    public function removeAssistant(int $index)
    {
        $this->ensureCanEdit();

        if ($index <= 0) {
            return;
        }

        unset($this->clientProjectForm->assistants[$index]);
        $this->clientProjectForm->assistants = array_values($this->clientProjectForm->assistants);

        if ($this->clientProjectForm->assistants === []) {
            $this->clientProjectForm->assistants[] = null;
        }

        $this->markPendingChanges();
    }

    public function removeRegion($index)
    {
        $this->ensureCanEdit();

        unset($this->clientProjectForm->promotionRegions[$index]);
        $this->clientProjectForm->promotionRegions = array_values($this->clientProjectForm->promotionRegions);
        $this->markPendingChanges();
    }

    public function addTopic()
    {
        $this->ensureCanEdit();

        $this->clientProjectForm->promotionTopics[] = null;
        $this->markPendingChanges();
    }

    public function removeTopic($index)
    {
        $this->ensureCanEdit();

        unset($this->clientProjectForm->promotionTopics[$index]);
        $this->clientProjectForm->promotionTopics = array_values($this->clientProjectForm->promotionTopics);
        $this->markPendingChanges();
    }

    public function addInterval()
    {
        $this->ensureCanEdit();

        $this->bonusGuaranteeForm->intervals[] = [];
        $this->markPendingChanges();
    }

    public function removeInterval($index)
    {
        $this->ensureCanEdit();

        unset($this->bonusGuaranteeForm->intervals[$index]);
        $this->bonusGuaranteeForm->intervals = array_values($this->bonusGuaranteeForm->intervals);

        foreach (array_keys($this->getErrorBag()->messages()) as $key) {
            if (str_starts_with($key, 'bonusGuaranteeForm.intervals')) {
                $this->resetErrorBag($key);
            }
        }

        $this->markPendingChanges();
    }

    public function addMapping()
    {
        $this->ensureCanEdit();

        $this->utmMappingForm->addMapping();
        $this->markPendingChanges();
    }

    public function removeMapping(int $index)
    {
        $this->ensureCanEdit();

        $this->utmMappingForm->removeMapping($index);
        $this->markPendingChanges();

        foreach (array_keys($this->getErrorBag()->messages()) as $key) {
            if (str_starts_with($key, 'utmMappingForm.utmMappings')) {
                $this->resetErrorBag($key);
            }
        }
    }

    public function save()
    {
        $this->ensureCanEdit();

        $editingProjectId = $this->editingProjectId;

        if ($editingProjectId !== null) {
            $existingProject = $this->projectService->getProjectDataById($editingProjectId);
            $existingClient = $this->clientRepository->findById($existingProject->client_id);
            app(ClientProjectAccessPolicy::class)
                ->ensureUserCanViewProject(
                    Auth::user(),
                    $existingProject,
                    $existingClient->getManagerId()
                );
        }

        // Валидация обязательных форм
        $this->clientProjectForm->validate();

        if ($this->clientProjectForm->isInternal) {
            $this->bonusGuaranteeForm->resetToDefaults();
        } else {
            $this->bonusGuaranteeForm->validate();
        }

        if ($this->clientProjectForm->projectType === ProjectType::CONTEXT_AD->value) {
            $this->utmMappingForm->validate();
        }

        DB::beginTransaction();

        try {
            // Подготовка данных для проекта
            $projectData = new ProjectData(
                id: $editingProjectId,
                name: $this->clientProjectForm->name,
                domain: $this->clientProjectForm->domain ?? null,
                client_id: $this->clientProjectForm->client,
                specialist_id: $this->clientProjectForm->specialist ?? null,
                project_type: $this->clientProjectForm->projectType ? ProjectType::from($this->clientProjectForm->projectType) : null,
                kpi: Kpi::from($this->clientProjectForm->kpi),
                is_active: $this->clientProjectForm->isActive ?? true,
                is_internal: $this->clientProjectForm->isInternal ?? false,
                traffic_attribution: $this->clientProjectForm->trafficAttribution ?? null,
                metrika_counter: $this->clientProjectForm->metrikaCounter ?? null,
                metrika_targets: $this->clientProjectForm->metrikaTargets ?? null,
                google_ads_client_id: $this->clientProjectForm->googleAdsClientId ?? null,
                contract_number: $this->clientProjectForm->contractNumber ?? null,
                additional_contract_number: $this->clientProjectForm->additionalContractNumber ?? null,
                recommendation_url: $this->clientProjectForm->recommendationUrl ?? null,
                legal_entity: $this->clientProjectForm->legalEntity ?? null,
                inn: $this->clientProjectForm->inn ?? null,
                assistantIds: array_values(array_filter(array_map(
                    static fn ($id) => filled($id) ? (int) $id : null,
                    $this->clientProjectForm->assistants
                ))),
            );

            // Сохраняем проект через сервис
            $project = $this->projectService->updateOrCreateProject($projectData);

            // Подготовка данных для бонусных настроек
            $intervals = array_map(function ($intervalData) {
                $intervalData = new IntervalData(
                    from_percentage: (float) $intervalData['fromPercentage'],
                    to_percentage: (float) $intervalData['toPercentage'],
                    bonus_amount: isset($intervalData['bonusAmount']) ? (float) $intervalData['bonusAmount'] : null,
                    bonus_percentage: isset($intervalData['bonusPercentage']) ? (float) $intervalData['bonusPercentage'] : null,
                );

                return $intervalData;
            }, $this->bonusGuaranteeForm->intervals);

            $bonusData = new BonusData(
                bonuses_enabled: $this->bonusGuaranteeForm->bonusesEnabled,
                calculate_in_percentage: $this->bonusGuaranteeForm->calculateInPercentage,
                client_payment: $this->bonusGuaranteeForm->clientPayment,
                start_month: $this->bonusGuaranteeForm->startMonth,
                intervals: $intervals,
            );

            // Сохраняем бонусные настройки через сервис
            $this->projectService->saveBonusSettings($project, $bonusData);

            $utmMappingsData = [];

            if ($this->clientProjectForm->projectType === ProjectType::CONTEXT_AD->value) {
                // Подготовка данных для UTM-мэппингов с указанием project_id
                $utmMappingsData = array_map(function ($utmMapping) use ($project) {
                    $projectUtmMappingData = new ProjectUtmMappingData(
                        id: $utmMapping['id'],
                        project_id: $project->id,
                        utm_type: $utmMapping['utmType'],
                        utm_value: $utmMapping['utmValue'],
                        replacement_value: $utmMapping['replacementValue'],
                    );

                    return $projectUtmMappingData;
                }, $this->utmMappingForm->utmMappings ?? []);
            }

            // Сохраняем UTM-мэппинги через сервис
            $this->projectService->saveProjectUtmMapping($utmMappingsData, $project->id);

            $this->disableHiddenIntegrations();
            $this->assertEnabledSearchApiIntegrationsPhraseLimit();

            $this->integrationService->updateIntegrationsSettings($project->id, $this->integrationSettings);

            DB::commit();

            session()->flash('client_project_saved', true);

            return $this->redirect(
                route('system-settings.clients-and-projects.projects.manage', [
                    'projectId' => $project->id,
                ]),
                navigate: true
            );
        } catch (Exception $e) {
            DB::rollBack();

            // Обработка исключения, можно добавить сообщение об ошибке
            throw $e;
        }
    }
};
