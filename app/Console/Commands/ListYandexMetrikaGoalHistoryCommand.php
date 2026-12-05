<?php

namespace App\Console\Commands;

use App\Models\Report;
use App\Repositories\AgencyRepository;
use App\Services\IntegrationSync\IntegrationProjectCredentials;
use App\Services\YandexMetrika\YandexMetrikaReportsSync;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Src\Application\Templates\TemplateTagReaderInterface;
use Src\Domain\ValueObjects\DateTimeRange;
use Src\Infrastructure\Reports\YandexMetrikaSearchEngineGoals;

class ListYandexMetrikaGoalHistoryCommand extends Command
{
    protected $signature = 'metrika:goal-history';

    protected $description = 'Список используемых месяцев для пересъёма целей Яндекс Метрики в Word';

    public function handle(
        TemplateTagReaderInterface $reader,
        IntegrationProjectCredentials $credentials,
        YandexMetrikaReportsSync $reportsSync,
        AgencyRepository $agencies,
    ): int {
        $templates = [];
        $projects = [];
        $pairs = [];

        foreach (Report::query()->with('template:id,path')->where('format', 'docx')->lazyById() as $report) {
            $templateId = $report->template_id;
            if (! array_key_exists($templateId, $templates)) {
                $variables = $report->template ? $reader->read($report->template->path) : null;
                $templates[$templateId] = $variables === null ? null : collect($variables)->contains(
                    fn (string $tag): bool => YandexMetrikaSearchEngineGoals::isPairTag($tag)
                        || preg_match('/^ym\.goals_(yandex|google)\.total(?:#\d+)?$/D', $tag) === 1,
                );
            }

            if ($templates[$templateId] === null) {
                $this->warn("Отчёт {$report->id}, проект {$report->project_id} — шаблон недоступен.");
            }
            if ($templates[$templateId] !== true) {
                continue;
            }

            $projectId = (int) $report->project_id;
            if (! isset($projects[$projectId])) {
                $settings = $credentials->settingsFor($projectId, 'yandex_metrika') ?? [];
                $timezone = $agencies->getProjectTimeZone($projectId) ?: ($settings['counter_time_zone'] ?? null);
                $projects[$projectId] = [
                    'currentMonth' => Carbon::now($timezone ?: config('app.timezone'))->format('Y-m'),
                    'ready' => in_array(YandexMetrikaReportsSync::GOALS_SEARCH_ENGINES, $reportsSync->readyReports($settings), true),
                ];
            }

            $period = new DateTimeRange($report->period_start, $report->period_end);
            foreach ($period->monthKeys() as $month) {
                if ($month < $projects[$projectId]['currentMonth']) {
                    $pairs[$projectId][$month] = $projects[$projectId]['ready'];
                }
            }
        }

        $rows = [];
        ksort($pairs);
        foreach ($pairs as $projectId => $months) {
            ksort($months);
            foreach ($months as $month => $ready) {
                $rows[] = [$projectId, $month, $ready ? 'Готов к пересъёму' : 'Нет доступа к отчёту Метрики'];
            }
        }
        $this->table(['Проект', 'Месяц', 'Статус'], $rows);

        return self::SUCCESS;
    }
}
