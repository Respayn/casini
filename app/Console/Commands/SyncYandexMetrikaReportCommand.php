<?php

namespace App\Console\Commands;

use App\Data\IntegrationSettings\YandexMetrikaIntegrationSettingsData;
use App\Services\IntegrationSync\IntegrationProjectCredentials;
use App\Services\YandexMetrika\YandexMetrikaReportsSync;
use App\Support\YandexMetrikaTimezone;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Src\Domain\ValueObjects\DateTimeRange;
use Src\Domain\YandexMetrika\YandexMetrikaRepositoryInterface;
use Throwable;

/**
 * Ручной съём отчёта с месяца включения по последний закрытый день. Ночью отчёты снимает collector yandex_metrika.
 */
class SyncYandexMetrikaReportCommand extends Command
{
    protected $signature = 'metrika:sync {report : Ключ отчёта из YandexMetrikaReportsSync::REPORTS}
        {--project= : ID клиенто-проекта для съёма целей за месяц}
        {--month= : Закрытый месяц YYYY-MM для съёма целей}';

    protected $description = 'Съём отчёта Яндекс Метрики по всем проектам';

    public function handle(YandexMetrikaReportsSync $reportsSync): int
    {
        $report = (string) $this->argument('report');

        if (! in_array($report, YandexMetrikaReportsSync::REPORTS, true)) {
            $this->error('Неизвестный отчёт: '.$report.'. Допустимые: '.implode(', ', YandexMetrikaReportsSync::REPORTS));

            return self::INVALID;
        }

        if ($this->option('project') !== null || $this->option('month') !== null) {
            return $this->syncGoalMonth($reportsSync, $report);
        }

        $stats = $reportsSync->syncReportForAllProjects($report);

        foreach ($stats['errors'] as $projectId => $message) {
            $this->error('Проект '.$projectId.': '.$message);
        }

        $this->info("Синхронизировано: {$stats['synced']}, пропущено: {$stats['skipped']}, ошибок: {$stats['failed']}");

        return $stats['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function syncGoalMonth(YandexMetrikaReportsSync $reportsSync, string $report): int
    {
        $project = (string) $this->option('project');
        $month = (string) $this->option('month');
        if ($report !== YandexMetrikaReportsSync::GOALS_SEARCH_ENGINES
            || ! ctype_digit($project) || (int) $project < 1
            || ! preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D', $month)) {
            $this->error('Для goals_search_engines укажите вместе --project=ID и --month=YYYY-MM.');

            return self::INVALID;
        }

        $projectId = (int) $project;
        $settings = app(IntegrationProjectCredentials::class)->settingsFor($projectId, 'yandex_metrika') ?? [];
        if (! in_array($report, $reportsSync->readyReports($settings), true)) {
            $this->error('У проекта нет готовой интеграции для съёма целей из поиска.');

            return self::FAILURE;
        }

        try {
            $settings = $reportsSync->confirmCounterTimezone($projectId, $settings);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $timezone = YandexMetrikaTimezone::calendarTimezone($settings);
        $from = Carbon::parse($month.'-01', $timezone)->startOfDay();
        if ($from->gte(Carbon::now($timezone)->startOfMonth())) {
            $this->error('Укажите закрытый месяц.');

            return self::INVALID;
        }
        $to = $from->copy()->endOfMonth()->startOfDay();

        try {
            $reportsSync->syncReport($projectId, $settings, $report, $from, $to);
            $period = new DateTimeRange($from->toDateTimeImmutable(), $to->toDateTimeImmutable());
            $goalIds = YandexMetrikaIntegrationSettingsData::normalizeGoalIds($settings['goals'] ?? []);
            $rows = app(YandexMetrikaRepositoryInterface::class)->getSearchEngineGoals($projectId, $period);
        } catch (Throwable $e) {
            $this->error('Не удалось переснять цели за месяц ('.class_basename($e).').');

            return self::FAILURE;
        }

        $coverage = [];
        foreach ($rows as $row) {
            $coverage[$row->getSearchEngine()][] = $row->getGoalId();
        }
        foreach (['yandex', 'google'] as $engine) {
            $missing = array_diff($goalIds, $coverage[$engine] ?? []);
            if ($missing !== []) {
                $this->error($engine.' — отсутствуют цели '.implode(', ', $missing));

                return self::FAILURE;
            }
        }

        $this->info("Подтверждены цели Яндекса и Google за {$month} для проекта {$projectId}.");

        return self::SUCCESS;
    }
}
