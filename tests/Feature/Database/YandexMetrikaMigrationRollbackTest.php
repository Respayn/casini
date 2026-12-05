<?php

namespace Tests\Feature\Database;

use DateTimeImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Src\Domain\ValueObjects\DateTimeRange;
use Src\Infrastructure\Persistence\Eloquent\EloquentYandexMetrikaRepository;
use Tests\TestCase;

class YandexMetrikaMigrationRollbackTest extends TestCase
{
    private const PATHS = [
        'database/migrations/2026_11_29_220000_add_grain_and_metrika_visits_period_totals.php',
        'database/migrations/2026_12_04_220000_track_metrika_search_metrics.php',
        'database/migrations/2026_12_04_230000_confirm_metrika_search_engine_goal_months.php',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.metrika_rollback' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::setDefaultConnection('metrika_rollback');

        foreach (['projects', 'integrations', 'integration_project'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table) use ($tableName): void {
                $table->id();
                if ($tableName === 'integrations') {
                    $table->string('code');
                }
                if ($tableName === 'integration_project') {
                    $table->unsignedBigInteger('integration_id');
                    $table->unsignedBigInteger('project_id');
                    $table->text('settings')->nullable();
                }
            });
        }
        DB::table('projects')->insert(['id' => 1]);

        foreach ([
            '2026_03_11_042017_create_yandex_metrika_search_engines_stats_table',
            '2026_08_19_163000_create_yandex_metrika_goal_direct_summary_table',
            '2026_10_27_180000_create_yandex_metrika_search_engine_goals_table',
        ] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        $this->assertSame(0, Artisan::call('migrate', ['--path' => self::PATHS, '--force' => true]));
    }

    protected function tearDown(): void
    {
        DB::purge('metrika_rollback');
        parent::tearDown();
    }

    public static function protectedRows(): array
    {
        $searchStats = ['project_id' => 1, 'search_engine' => 'yandex', 'month' => '2026-11-10', 'visits' => 5];
        $goal = ['project_id' => 1, 'search_engine' => 'yandex', 'month' => '2026-11-01', 'goal_id' => 1, 'goal_name' => 'Заявка', 'month_confirmed' => true];

        return [
            'search day and Word' => [[
                'yandex_metrika_search_engines_stats' => $searchStats + ['grain' => 'day'],
                'yandex_metrika_search_engine_goals' => $goal + ['conversions' => 8],
            ], 'дневные данные'],
            'direct summary day' => [[
                'yandex_metrika_goal_direct_summary' => ['project_id' => 1, 'goal_name' => 'Заявка', 'month' => '2026-11-30', 'grain' => 'day'],
            ], 'дневные данные'],
            'period total' => [[
                'yandex_metrika_visits_period_totals' => ['project_id' => 1, 'report' => 'visits_search_engines', 'period_from' => '2026-11-01', 'period_to' => '2026-11-30', 'value' => 0],
            ], 'периодные итоги'],
            'legacy users' => [[
                'yandex_metrika_search_engines_stats' => $searchStats + ['grain' => 'month', 'visits_collected' => false],
            ], 'без подтверждённой метрики визитов'],
            'confirmed zero only' => [[
                'yandex_metrika_search_engine_goals' => $goal + ['conversions' => 0],
            ], 'подтверждённые месячные цели Word'],
        ];
    }

    #[DataProvider('protectedRows')]
    public function test_batch_rejects_rollback_before_the_first_schema_change(array $rows, string $reason): void
    {
        foreach ($rows as $table => $row) {
            DB::table($table)->insert($row);
        }

        try {
            Artisan::call('migrate:rollback', ['--path' => self::PATHS, '--force' => true]);
            $this->fail('Expected the Metrika rollback to be blocked.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
        }

        $this->assertDatabaseCount('migrations', 3);
        $this->assertTrue(Schema::hasColumn('yandex_metrika_search_engine_goals', 'month_confirmed'));
        $this->assertTrue(Schema::hasColumn('yandex_metrika_search_engines_stats', 'visits_collected'));
        $this->assertTrue(Schema::hasColumn('yandex_metrika_search_engines_stats', 'grain'));
        $this->assertTrue(Schema::hasTable('yandex_metrika_visits_period_totals'));
        foreach ($rows as $table => $row) {
            $this->assertDatabaseHas($table, $row);
        }
        if (isset($rows['yandex_metrika_search_engine_goals'])) {
            $period = new DateTimeRange(new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-11-30'));
            $wordRows = app(EloquentYandexMetrikaRepository::class)->getSearchEngineGoals(1, $period);
            $this->assertCount(1, $wordRows);
            $this->assertSame($rows['yandex_metrika_search_engine_goals']['conversions'], $wordRows[0]->getConversions());
        }
    }

    public function test_batch_and_individual_steps_restore_legacy_schema_without_losing_monthly_data(): void
    {
        $legacy = ['project_id' => 1, 'search_engine' => 'yandex', 'month' => '2026-11-01', 'visits' => 23];
        DB::table('yandex_metrika_search_engines_stats')->insert($legacy + ['grain' => 'month']);

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::PATHS, '--force' => true]));
        $this->assertDatabaseCount('migrations', 0);
        $this->assertFalse(Schema::hasColumn('yandex_metrika_search_engines_stats', 'grain'));
        $this->assertFalse(Schema::hasColumn('yandex_metrika_search_engine_goals', 'month_confirmed'));
        $this->assertDatabaseHas('yandex_metrika_search_engines_stats', $legacy);

        $this->assertSame(0, Artisan::call('migrate', ['--path' => self::PATHS, '--force' => true]));
        $this->assertDatabaseHas('yandex_metrika_search_engines_stats', $legacy + ['grain' => 'month']);
        foreach ([2, 1, 0] as $remaining) {
            $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::PATHS, '--step' => 1, '--force' => true]));
            $this->assertDatabaseCount('migrations', $remaining);
        }
        $this->assertDatabaseHas('yandex_metrika_search_engines_stats', $legacy);
    }
}
