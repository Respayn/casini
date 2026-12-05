<?php

namespace Tests\Feature\Livewire;

use App\Enums\AttributionModel;
use App\Models\Agency;
use App\Models\Integration;
use App\Models\User;
use App\Services\YandexMetrikaService;
use Database\Seeders\IntegrationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Src\Domain\ValueObjects\ProjectType;
use Tests\TestCase;

class YandexMetrikaModalTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(IntegrationSeeder::class);

        config([
            'services.yandex_metrika.client_id' => 'test-metrika-client-id',
            'services.yandex_metrika.client_secret' => 'test-metrika-client-secret',
            'services.yandex_metrika.redirect_uri' => 'https://example.test/yandex-metrika/callback',
        ]);
    }

    private function createUserWithAgency(): User
    {
        $user = User::factory()->create();
        $agency = Agency::factory()->create();
        $user->agencies()->attach($agency->id);

        Permission::findOrCreate('full clients and projects all', 'web');
        $user->givePermissionTo('full clients and projects all');
        $user->load('permissions', 'roles');

        return $user;
    }

    private function fakeCountersResponse(): void
    {
        Http::fake([
            'api-metrika.yandex.net/management/v1/counters*' => Http::response([
                'counters' => [
                    [
                        'id' => 12345678,
                        'site' => 'example.ru',
                        'name' => 'Example',
                        'time_zone_name' => 'Europe/Moscow',
                    ],
                    [
                        'id' => 87654321,
                        'site2' => ['site' => 'shop.test'],
                    ],
                ],
            ]),
        ]);
    }

    #[Test]
    public function test_select_integration_opens_yandex_metrika_modal(): void
    {
        $user = $this->createUserWithAgency();

        Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->set('clientProjectForm.projectType', ProjectType::CONTEXT_AD->value)
            ->call('selectIntegration', 'yandex_metrika')
            ->assertSet('selectedIntegration.integration.code', 'yandex_metrika')
            ->assertDispatched('modal-show')
            ->assertSee('Номер счетчика')
            ->assertSee('Сначала включите синхронизацию')
            ->assertSee('Добавить фильтр по странице входа')
            ->assertSee('Откуда считаем цели?')
            ->assertSee('Из отчёта UTM-метки')
            ->assertSee('Из отчёта Директ, сводка')
            ->assertSee('Выберите цели, по которым хотите получать статистику')
            ->assertDontSee('По какому параметру рассчитываем достижение целей?')
            ->assertSee('Проверить работу интеграции');
    }

    #[Test]
    public function test_modal_shows_disabled_counter_timezone_field(): void
    {
        $component = Livewire::actingAs($this->createUserWithAgency())
            ->test('pages::system-settings.client-project-form')
            ->set('clientProjectForm.projectType', ProjectType::CONTEXT_AD->value)
            ->call('selectIntegration', 'yandex_metrika')
            ->assertDontSee('Основной часовой пояс агентства')
            ->assertSee('Часовой пояс счётчика')
            ->assertSee('По нему Касини определяет, к какому дню относятся визиты и достижения целей.');

        $this->assertMatchesRegularExpression(
            '/<input\b(?=[^>]*\bdisabled\b)(?=[^>]*\bid="metrika-counter-time-zone")[^>]*>/',
            $component->html(),
        );
    }

    #[Test]
    public function test_set_integration_settings_applies_context_reports_package(): void
    {
        $user = $this->createUserWithAgency();
        $integration = Integration::query()->where('code', 'yandex_metrika')->firstOrFail();

        Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->set('clientProjectForm.projectType', ProjectType::CONTEXT_AD->value)
            ->call('setIntegrationSettings', $integration->id, [
                'is_enabled' => true,
                'oauth_token' => 'token',
                'counter_id' => 12345678,
                'counter_domain' => 'example.ru',
                'counter_time_zone' => 'Asia/Yekaterinburg',
                'attribution_model' => ' lastsign ',
                'data_mode' => 'without_robots',
                'filters' => [
                    'entry_page' => '!*promo*',
                    'last_search_phrase' => null,
                    'geo' => 'Москва',
                ],
                'reports' => [
                    'goals_search_engines' => true,
                    'goals_utm' => false,
                    'goals_conversions' => false,
                    'goals_direct_summary' => false,
                    'visits_search_engines' => true,
                    'visits_search_queries' => false,
                    'visits_geo' => false,
                ],
                'goals_count_source' => 'direct_summary',
                'goals' => [111, 222],
                'goals_metric' => 'target_visits',
            ])
            ->assertSet("integrationSettings.{$integration->id}.isEnabled", true)
            ->assertSet("integrationSettings.{$integration->id}.settings.counter_id", 12345678)
            ->assertSet("integrationSettings.{$integration->id}.settings.counter_time_zone", 'Asia/Yekaterinburg')
            ->assertSet("integrationSettings.{$integration->id}.settings.attribution_model", 'cross_device_last_significant')
            ->assertSet("integrationSettings.{$integration->id}.settings.data_mode", 'without_robots')
            ->assertSet("integrationSettings.{$integration->id}.settings.filters.entry_page", '!*promo*')
            ->assertSet("integrationSettings.{$integration->id}.settings.reports.goals_utm", true)
            ->assertSet("integrationSettings.{$integration->id}.settings.reports.goals_conversions", true)
            ->assertSet("integrationSettings.{$integration->id}.settings.reports.goals_direct_summary", true)
            ->assertSet("integrationSettings.{$integration->id}.settings.reports.goals_search_engines", false)
            ->assertSet("integrationSettings.{$integration->id}.settings.reports.visits_search_engines", false)
            ->assertSet("integrationSettings.{$integration->id}.settings.goals_count_source", 'direct_summary')
            ->assertSet("integrationSettings.{$integration->id}.settings.goals", [111, 222])
            ->assertSet("integrationSettings.{$integration->id}.settings.goals_metric", 'goal_reaches');
    }

    #[Test]
    public function test_set_integration_settings_applies_seo_reports_package(): void
    {
        $user = $this->createUserWithAgency();
        $integration = Integration::query()->where('code', 'yandex_metrika')->firstOrFail();

        Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->set('clientProjectForm.projectType', ProjectType::SEO_PROMOTION->value)
            ->call('setIntegrationSettings', $integration->id, [
                'is_enabled' => true,
                'oauth_token' => 'token',
                'counter_id' => 12345678,
                'goals_count_source' => 'direct_summary',
                'goals' => [111],
                'goals_metric' => 'target_visits',
                'visits_metric' => 'users',
                'search_engines_all' => true,
            ])
            ->assertSet("integrationSettings.{$integration->id}.settings.reports.goals_search_engines", true)
            ->assertSet("integrationSettings.{$integration->id}.settings.reports.visits_search_engines", true)
            ->assertSet("integrationSettings.{$integration->id}.settings.reports.visits_search_queries", true)
            ->assertSet("integrationSettings.{$integration->id}.settings.reports.visits_geo", true)
            ->assertSet("integrationSettings.{$integration->id}.settings.reports.goals_utm", false)
            ->assertSet("integrationSettings.{$integration->id}.settings.reports.goals_direct_summary", false)
            ->assertSet("integrationSettings.{$integration->id}.settings.goals_count_source", 'utm')
            ->assertSet("integrationSettings.{$integration->id}.settings.visits_metric", null);
    }

    #[Test]
    public function test_prepare_yandex_metrika_oauth_returns_url(): void
    {
        $user = $this->createUserWithAgency();

        $component = Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('selectIntegration', 'yandex_metrika')
            ->call('prepareYandexMetrikaOAuth');

        $result = ($component->effects['returns'] ?? [])[0] ?? null;

        $this->assertIsArray($result);
        $this->assertArrayHasKey('url', $result);
        $this->assertArrayHasKey('cache_data_id', $result);
        $this->assertNotEmpty($result['cache_data_id']);
        $this->assertStringContainsString('popup=1', $result['url']);
        $this->assertStringContainsString(
            'cache_data_id='.urlencode($result['cache_data_id']),
            $result['url']
        );
    }

    #[Test]
    public function test_prepare_yandex_metrika_oauth_returns_error_when_not_configured(): void
    {
        config([
            'services.yandex_metrika.client_id' => null,
            'services.yandex_metrika.client_secret' => null,
        ]);

        $user = $this->createUserWithAgency();

        $component = Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('selectIntegration', 'yandex_metrika')
            ->call('prepareYandexMetrikaOAuth');

        $result = ($component->effects['returns'] ?? [])[0] ?? null;

        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
        $this->assertArrayNotHasKey('url', $result);
    }

    #[Test]
    public function test_is_yandex_metrika_oauth_configured_reflects_env(): void
    {
        $user = $this->createUserWithAgency();

        $configured = Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('selectIntegration', 'yandex_metrika');

        $this->assertTrue($configured->instance()->isYandexMetrikaOAuthConfigured);
        $this->assertTrue($configured->instance()->isSelectedIntegrationPlatformConfigured);

        config([
            'services.yandex_metrika.client_id' => null,
            'services.yandex_metrika.client_secret' => null,
        ]);

        $unconfigured = Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('selectIntegration', 'yandex_metrika');

        $this->assertFalse($unconfigured->instance()->isYandexMetrikaOAuthConfigured);
        $this->assertFalse($unconfigured->instance()->isSelectedIntegrationPlatformConfigured);
    }

    #[Test]
    public function test_finalize_yandex_metrika_oauth_applies_tokens_and_opens_modal(): void
    {
        $user = $this->createUserWithAgency();
        $integration = Integration::query()->where('code', 'yandex_metrika')->firstOrFail();
        $cacheDataId = 'metrika-oauth-session';

        Cache::put('yandex_metrika_oauth_result_'.$cacheDataId, [
            'oauth_token' => 'access-token',
            'refresh_token' => 'refresh-token',
            'token_expires_at' => '2026-08-14 12:00:00',
        ], now()->addMinutes(15));

        $this->fakeCountersResponse();

        $component = Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('finalizeYandexMetrikaOAuth', $cacheDataId);

        $result = ($component->effects['returns'] ?? [])[0] ?? null;

        $this->assertIsArray($result);
        $this->assertTrue($result['applied'] ?? false);
        $this->assertFalse(Cache::has('yandex_metrika_oauth_result_'.$cacheDataId));
        $component
            ->assertSet('selectedIntegration.integration.code', 'yandex_metrika')
            ->assertSet('selectedIntegration.isEnabled', true)
            ->assertSet('selectedIntegration.settings.oauth_token', 'access-token')
            ->assertSet("integrationSettings.{$integration->id}.settings.oauth_token", 'access-token')
            ->assertDispatched('modal-show')
            ->assertDispatched('yandex-metrika-oauth-applied');
    }

    #[Test]
    public function test_load_yandex_metrika_counters_returns_id_and_domain_labels(): void
    {
        $user = $this->createUserWithAgency();
        $this->fakeCountersResponse();

        $component = Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('loadYandexMetrikaCounters', 'oauth-token');

        $result = ($component->effects['returns'] ?? [])[0] ?? null;

        $this->assertIsArray($result);
        $this->assertArrayHasKey('counters', $result);
        $this->assertSame('12345678', $result['counters'][0]['value']);
        $this->assertSame('12345678 (example.ru)', $result['counters'][0]['label']);
        $this->assertSame('Europe/Moscow', $result['counters'][0]['time_zone_name']);
        $this->assertSame('', $result['counters'][1]['time_zone_name']);
        $this->assertSame('87654321 (shop.test)', $result['counters'][1]['label']);
    }

    #[Test]
    public function test_reauthorizing_yandex_metrika_keeps_the_saved_counter_and_goals(): void
    {
        $integration = Integration::query()->where('code', 'yandex_metrika')->firstOrFail();
        $this->fakeCountersResponse();

        Livewire::actingAs($this->createUserWithAgency())
            ->test('pages::system-settings.client-project-form')
            ->set('clientProjectForm.projectType', ProjectType::SEO_PROMOTION->value)
            ->call('setIntegrationSettings', $integration->id, [
                'is_enabled' => true,
                'reports' => ['goals_search_engines' => true],
                'counter_id' => 12345678,
                'goals' => [101, 202],
                'oauth_token' => 'old-token',
            ])
            ->call('selectIntegration', 'yandex_metrika')
            ->call('applyYandexMetrikaOAuthTokens', ['oauth_token' => 'new-token'])
            ->assertSet('selectedIntegration.settings.oauth_token', 'new-token')
            ->assertSet('selectedIntegration.settings.counter_id', 12345678)
            ->assertSet('selectedIntegration.settings.goals', [101, 202]);
    }

    #[Test]
    public function test_load_yandex_metrika_counters_empty_token_returns_error(): void
    {
        $user = $this->createUserWithAgency();

        $component = Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('loadYandexMetrikaCounters', '');

        $result = ($component->effects['returns'] ?? [])[0] ?? null;

        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
    }

    #[Test]
    public function test_delete_integration_button_visible_after_oauth_without_counter(): void
    {
        $user = $this->createUserWithAgency();
        $integration = Integration::query()->where('code', 'yandex_metrika')->firstOrFail();
        $this->fakeCountersResponse();

        Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('selectIntegration', 'yandex_metrika')
            ->call('applyYandexMetrikaOAuthTokens', [
                'oauth_token' => 'access-token',
                'refresh_token' => 'refresh-token',
                'token_expires_at' => '2026-08-14 12:00:00',
            ])
            ->assertSet('selectedIntegration.isEnabled', true)
            ->assertSet("integrationSettings.{$integration->id}.settings.oauth_token", 'access-token')
            ->assertSee('Удалить интеграцию');
    }

    #[Test]
    public function test_attribution_options_use_dictionary_labels(): void
    {
        $this->assertSame([
            ['value' => 'cross_device_first', 'label' => 'Первый переход (кросс-девайс)'],
            ['value' => 'last', 'label' => 'Последний переход'],
            ['value' => 'cross_device_last_significant', 'label' => 'Последний значимый переход (кросс-девайс)'],
            ['value' => 'automatic', 'label' => 'Автоматическая атрибуция'],
        ], AttributionModel::options());
    }

    #[Test]
    public function test_legacy_attribution_is_rendered_as_the_current_model(): void
    {
        $component = Livewire::actingAs($this->createUserWithAgency())
            ->test('pages::system-settings.client-project-form')
            ->call('selectIntegration', 'yandex_metrika')
            ->set('selectedIntegration.settings.attribution_model', ' lastsign ');

        $this->assertStringContainsString(
            'attribution_model\u0022:\u0022cross_device_last_significant',
            $component->html(),
        );
    }

    #[Test]
    public function test_normalizes_all_legacy_attribution_codes(): void
    {
        foreach ([
            ' first ' => AttributionModel::CROSS_DEVICE_FIRST,
            'lastsign' => AttributionModel::CROSS_DEVICE_LAST_SIGNIFICANT,
            'last_yandex_direct_click ' => AttributionModel::AUTOMATIC,
            'cross_device_last_yandex_direct_click' => AttributionModel::AUTOMATIC,
            ' last ' => AttributionModel::LAST,
            'invalid' => AttributionModel::AUTOMATIC,
            '' => AttributionModel::AUTOMATIC,
        ] as $legacy => $current) {
            $this->assertSame($current, AttributionModel::normalize($legacy));
        }
        $this->assertSame(AttributionModel::AUTOMATIC, AttributionModel::normalize(null));
    }

    #[Test]
    public function test_set_integration_settings_requires_goals_for_search_engines_report(): void
    {
        $user = $this->createUserWithAgency();
        $integration = Integration::query()->where('code', 'yandex_metrika')->firstOrFail();

        Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->set('clientProjectForm.projectType', ProjectType::SEO_PROMOTION->value)
            ->call('setIntegrationSettings', $integration->id, [
                'is_enabled' => true,
                'oauth_token' => 'token',
                'counter_id' => 12345678,
                'reports' => [
                    'goals_search_engines' => true,
                ],
                'goals' => [],
            ])
            ->assertHasErrors(['goals']);
    }

    #[Test]
    public function test_goal_picker_uses_standard_checkbox_and_search_for_both_project_types(): void
    {
        $user = $this->createUserWithAgency();

        foreach ([ProjectType::CONTEXT_AD, ProjectType::SEO_PROMOTION] as $type) {
            $component = Livewire::actingAs($user)
                ->test('pages::system-settings.client-project-form')
                ->set('clientProjectForm.projectType', $type->value)
                ->call('selectIntegration', 'yandex_metrika')
                ->assertSee('Поиск по названию или номеру цели')
                ->assertSee('Цели не найдены');

            $this->assertMatchesRegularExpression(
                '/<input\b(?=[^>]*type="text")(?=[^>]*x-model="goalSearchQuery")[^>]*>/',
                $component->html(),
            );
            $this->assertStringContainsString('class="checkbox-input"', $component->html());
            $this->assertStringContainsString('x-on:change="setGoalSelected(goal.id, $event.target.checked)"', $component->html());
            $this->assertStringNotContainsString('x-on:click.prevent="toggleGoal(goal.id)"', $component->html());
        }
    }

    #[Test]
    public function test_load_yandex_metrika_goals_returns_id_and_name(): void
    {
        $user = $this->createUserWithAgency();

        $this->mock(YandexMetrikaService::class, function ($mock) {
            $mock->shouldReceive('setupClient')->once();
            $mock->shouldReceive('listGoalOptions')->once()->andReturn([
                ['id' => 111, 'name' => 'Заявка'],
                ['id' => 222, 'name' => 'Звонок'],
            ]);
        });

        $component = Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('loadYandexMetrikaGoals', 'oauth-token', 12345678, 'login');

        $result = ($component->effects['returns'] ?? [])[0] ?? null;

        $this->assertIsArray($result);
        $this->assertSame('Заявка', $result['goals'][0]['name']);
        $this->assertSame(222, $result['goals'][1]['id']);
    }

    #[Test]
    public function test_yandex_metrika_goals_search_engines_test_returns_count(): void
    {
        $user = $this->createUserWithAgency();

        $this->mock(YandexMetrikaService::class, function ($mock) {
            $mock->shouldReceive('countSearchEnginesGoalsForDate')->once()->andReturn(15);
        });

        $component = Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('testYandexMetrikaGoalsSearchEnginesIntegration', [
                'oauth_token' => 'token',
                'oauth_yandex_login' => 'login',
                'counter_id' => 12345678,
                'goals' => [111],
                'goals_metric' => 'target_visits',
                'reports' => ['goals_search_engines' => true],
            ], '2026-08-18');

        $result = ($component->effects['returns'] ?? [])[0] ?? null;

        $this->assertIsArray($result);
        $this->assertSame(15, $result['count']);
    }

    #[Test]
    public function test_yandex_metrika_goals_utm_test_returns_count(): void
    {
        $user = $this->createUserWithAgency();

        $this->mock(YandexMetrikaService::class, function ($mock) {
            $mock->shouldReceive('countUtmGoalsForDate')->once()->andReturn(42);
        });

        $component = Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('testYandexMetrikaGoalsUtmIntegration', [
                'oauth_token' => 'token',
                'oauth_yandex_login' => 'login',
                'counter_id' => 12345678,
                'goals' => [111],
                'goals_metric' => 'target_visits',
                'reports' => ['goals_utm' => true],
                'utm_filter_mode' => 'source',
                'utm_source' => 'yandex',
            ], '2026-08-18');

        $result = ($component->effects['returns'] ?? [])[0] ?? null;

        $this->assertIsArray($result);
        $this->assertSame(42, $result['count']);
    }

    #[Test]
    public function test_modal_shows_goals_count_source_options_for_context(): void
    {
        $user = $this->createUserWithAgency();

        Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->set('clientProjectForm.projectType', ProjectType::CONTEXT_AD->value)
            ->call('selectIntegration', 'yandex_metrika')
            ->assertSee('Откуда считаем цели?')
            ->assertSee('Из отчёта UTM-метки')
            ->assertSee('Из отчёта Директ, сводка')
            ->assertDontSee('Эти три отчёта Касини забирает всегда');
    }

    #[Test]
    public function test_conversions_integration_returns_count(): void
    {
        $user = $this->createUserWithAgency();

        $this->mock(YandexMetrikaService::class, function ($mock) {
            $mock->shouldReceive('countConversionsGoalsForDate')->once()->andReturn(77);
        });

        $component = Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('testYandexMetrikaGoalsConversionsIntegration', [
                'oauth_token' => 'token',
                'oauth_yandex_login' => 'login',
                'counter_id' => 12345678,
                'goals' => [111],
                'goals_metric' => 'target_visits',
                'reports' => ['goals_conversions' => true],
            ], '2026-08-18');

        $result = ($component->effects['returns'] ?? [])[0] ?? null;

        $this->assertIsArray($result);
        $this->assertSame(77, $result['count']);
    }

    #[Test]
    public function test_modal_shows_direct_summary_report_label(): void
    {
        $user = $this->createUserWithAgency();

        Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('selectIntegration', 'yandex_metrika')
            ->assertSee('Достижение целей из отчета Директ, сводка');
    }

    #[Test]
    public function test_direct_summary_integration_returns_count(): void
    {
        $user = $this->createUserWithAgency();

        $this->mock(YandexMetrikaService::class, function ($mock) {
            $mock->shouldReceive('countDirectSummaryGoalsForDate')->once()->andReturn(42);
        });

        $component = Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('testYandexMetrikaGoalsDirectSummaryIntegration', [
                'oauth_token' => 'token',
                'oauth_yandex_login' => 'login',
                'counter_id' => 12345678,
                'goals' => [111],
                'goals_metric' => 'target_visits',
                'reports' => ['goals_direct_summary' => true],
            ], '2026-08-18');

        $result = ($component->effects['returns'] ?? [])[0] ?? null;

        $this->assertIsArray($result);
        $this->assertSame(42, $result['count']);
    }

    #[Test]
    public function test_modal_shows_visits_search_engines_report_labels(): void
    {
        $user = $this->createUserWithAgency();

        Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('selectIntegration', 'yandex_metrika')
            ->assertSee('Переходы из отчета Поисковые системы')
            ->assertSee('Выберите поисковые системы для отчётов')
            ->assertSee('Все поисковые системы')
            ->assertSee('По какому параметру рассчитываем переходы?');
    }

    #[Test]
    public function test_visits_search_engines_integration_returns_count(): void
    {
        $user = $this->createUserWithAgency();

        $this->mock(YandexMetrikaService::class, function ($mock) {
            $mock->shouldReceive('countSearchEnginesVisitsForDate')->once()->andReturn(55);
        });

        $component = Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('testYandexMetrikaVisitsSearchEnginesIntegration', [
                'oauth_token' => 'token',
                'oauth_yandex_login' => 'login',
                'counter_id' => 12345678,
                'visits_metric' => 'visits',
                'search_engines_all' => true,
                'search_engines' => [],
                'reports' => ['visits_search_engines' => true],
            ], '2026-08-18');

        $result = ($component->effects['returns'] ?? [])[0] ?? null;

        $this->assertIsArray($result);
        $this->assertSame(55, $result['count']);
    }

    #[Test]
    public function test_load_yandex_metrika_search_engines_returns_options(): void
    {
        $user = $this->createUserWithAgency();

        $this->mock(YandexMetrikaService::class, function ($mock) {
            $mock->shouldReceive('setupClient')->once();
            $mock->shouldReceive('listSearchEngineRootOptions')->once()->andReturn([
                ['id' => 'yandex', 'name' => 'Яндекс'],
                ['id' => 'google', 'name' => 'Google'],
            ]);
        });

        $component = Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('loadYandexMetrikaSearchEngines', 'oauth-token', 12345678, 'login');

        $result = ($component->effects['returns'] ?? [])[0] ?? null;

        $this->assertIsArray($result);
        $this->assertArrayHasKey('search_engines', $result);
        $this->assertSame('yandex', $result['search_engines'][0]['id']);
    }

    #[Test]
    public function test_modal_shows_visits_search_queries_report_labels(): void
    {
        $user = $this->createUserWithAgency();

        Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('selectIntegration', 'yandex_metrika')
            ->assertSee('Переходы из отчета Поисковые запросы')
            ->assertSee('Минус-фразы')
            ->assertSee('По какому параметру рассчитываем переходы?');
    }

    #[Test]
    public function test_visits_search_queries_integration_returns_count(): void
    {
        $user = $this->createUserWithAgency();

        $this->mock(YandexMetrikaService::class, function ($mock) {
            $mock->shouldReceive('countSearchQueriesVisitsForDate')->once()->andReturn(33);
        });

        $component = Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('testYandexMetrikaVisitsSearchQueriesIntegration', [
                'oauth_token' => 'token',
                'oauth_yandex_login' => 'login',
                'counter_id' => 12345678,
                'visits_metric' => 'visits',
                'search_queries_minus' => '',
                'reports' => ['visits_search_queries' => true],
            ], '2026-08-18');

        $result = ($component->effects['returns'] ?? [])[0] ?? null;

        $this->assertIsArray($result);
        $this->assertSame(33, $result['count']);
    }

    #[Test]
    public function test_modal_shows_visits_geo_report_labels(): void
    {
        $user = $this->createUserWithAgency();

        Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('selectIntegration', 'yandex_metrika')
            ->assertSee('Переходы из отчета География')
            ->assertSee('По какому параметру рассчитываем переходы?');
    }

    #[Test]
    public function test_visits_geo_integration_returns_count(): void
    {
        $user = $this->createUserWithAgency();

        $this->mock(YandexMetrikaService::class, function ($mock) {
            $mock->shouldReceive('countGeoVisitsForDate')->once()->andReturn(55);
        });

        $component = Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('testYandexMetrikaVisitsGeoIntegration', [
                'oauth_token' => 'token',
                'oauth_yandex_login' => 'login',
                'counter_id' => 12345678,
                'visits_metric' => 'visits',
                'reports' => ['visits_geo' => true],
            ], '2026-08-18');

        $result = ($component->effects['returns'] ?? [])[0] ?? null;

        $this->assertIsArray($result);
        $this->assertSame(55, $result['count']);
    }

    #[Test]
    public function test_yandex_metrika_modal_renders_project_type_notice(): void
    {
        $user = $this->createUserWithAgency();

        Livewire::actingAs($user)
            ->test('pages::system-settings.client-project-form')
            ->call('selectIntegration', 'yandex_metrika')
            ->assertSee('Чтобы выбрать цели и настроить отчёты Яндекс Метрики, сначала укажите «Тип клиенто-проекта»');
    }
}
