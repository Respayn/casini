<?php

namespace App\Services\IntegrationSync\Collectors;

use App\Contracts\IntegrationSyncCollector;
use App\Data\IntegrationSync\IntegrationSyncCollectContext;
use App\Data\IntegrationSync\IntegrationSyncResult;
use App\Exceptions\YandexMetrikaAccessDenied;
use App\Models\Project;
use App\Services\IntegrationSync\IntegrationProjectCredentials;
use App\Services\IntegrationSync\YandexMetrikaSyncPeriod;
use App\Services\YandexMetrika\YandexMetrikaReportsSync;
use App\Support\SafeLogger;
use App\Support\YandexMetrikaTimezone;
use Illuminate\Support\Carbon;
use Src\Domain\ValueObjects\DateTimeRange;
use Throwable;

class YandexMetrikaReportsCollector implements IntegrationSyncCollector
{
    public const KEY = 'yandex_metrika';

    public const INTEGRATION_CODE = 'yandex_metrika';

    public function __construct(
        private readonly IntegrationProjectCredentials $credentials,
        private readonly YandexMetrikaReportsSync $reportsSync,
        private readonly YandexMetrikaSyncPeriod $syncPeriod,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function integrationCode(): string
    {
        return self::INTEGRATION_CODE;
    }

    public function supportsProject(int $projectId): bool
    {
        if (! Project::query()->whereKey($projectId)->where('is_active', true)->exists()) {
            return false;
        }

        $settings = $this->credentials->settingsFor($projectId, self::INTEGRATION_CODE);

        return $settings !== null && $this->reportsSync->readyReports($settings) !== [];
    }

    public function collect(IntegrationSyncCollectContext $context): IntegrationSyncResult
    {
        return $this->sync(
            $context->projectId,
            fn (string $syncEnabledAt, string $timezone) => $this->syncPeriod->nightly(
                Carbon::parse($context->targetDate->toDateString(), $timezone),
                $syncEnabledAt,
            ),
            $context->targetDate,
        );
    }

    public function collectRange(
        int $projectId,
        Carbon $from,
        Carbon $to,
        ?Carbon $jobDeadline = null,
    ): IntegrationSyncResult {
        return $this->sync(
            $projectId,
            fn (string $_syncEnabledAt, string $timezone) => $this->syncPeriod->requestedRange(
                Carbon::parse($from->toDateString(), $timezone),
                Carbon::parse($to->toDateString(), $timezone),
            ),
        );
    }

    /**
     * @param  callable(string, string): ?DateTimeRange  $resolvePeriod
     */
    private function sync(int $projectId, callable $resolvePeriod, ?Carbon $nightlyDate = null): IntegrationSyncResult
    {
        $settings = $this->credentials->settingsFor($projectId, self::INTEGRATION_CODE);
        $reports = $settings === null ? [] : $this->reportsSync->readyReports($settings);

        if ($reports === []) {
            return IntegrationSyncResult::failure('Нет настроенной интеграции Яндекс Метрики', requeue: false);
        }

        try {
            $settings = $this->reportsSync->confirmCounterTimezone($projectId, $settings);
        } catch (YandexMetrikaAccessDenied $e) {
            return IntegrationSyncResult::failure($e->getMessage(), requeue: false);
        } catch (Throwable $e) {
            return IntegrationSyncResult::failure(SafeLogger::publicMessage($e), requeue: true);
        }

        $reports = $this->reportsSync->readyReports($settings);
        if ($reports === []) {
            return IntegrationSyncResult::failure('Нет настроенной интеграции Яндекс Метрики', requeue: false);
        }

        $timezone = YandexMetrikaTimezone::calendarTimezone($settings);
        $period = $resolvePeriod((string) $settings['sync_enabled_at'], $timezone);

        if ($period === null) {
            return IntegrationSyncResult::success();
        }

        if ($nightlyDate !== null) {
            $closesAt = Carbon::parse($nightlyDate->toDateString(), $timezone)->addDay();
            $now = Carbon::now($timezone);
            if ($now->lt($closesAt)) {
                return IntegrationSyncResult::defer(
                    'День в часовом поясе счётчика Яндекс Метрики ещё не завершён',
                    (int) ceil($now->diffInSeconds($closesAt)),
                );
            }
        }

        $from = Carbon::instance($period->getStart());
        $to = Carbon::instance($period->getEnd());

        $replay = null;
        if ($nightlyDate !== null && $to->day === 1) {
            $previousMonthEnd = $to->copy()->subDay();
            if ($this->syncPeriod->nightly($previousMonthEnd, (string) $settings['sync_enabled_at']) !== null) {
                $replay = $previousMonthEnd;
            }
        }

        foreach ($reports as $report) {
            try {
                $this->reportsSync->syncReport($projectId, $settings, $report, $from, $to);
                if ($replay !== null) {
                    $this->reportsSync->syncReport($projectId, $settings, $report, $replay, $replay, replayMonthEnd: true);
                }
            } catch (Throwable $e) {
                $message = SafeLogger::publicMessage($e);
                SafeLogger::warning('Integration sync: Yandex Metrika report failed', [
                    'project_id' => $projectId,
                    'report' => $report,
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                    'message' => $message,
                ]);

                return IntegrationSyncResult::failure('Не удалось получить отчёт Яндекс Метрики: '.$message, requeue: true);
            }
        }

        return IntegrationSyncResult::success();
    }
}
