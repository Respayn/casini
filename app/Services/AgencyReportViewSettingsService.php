<?php

namespace App\Services;

use App\Repositories\AgencyReportViewSettingsRepository;
use App\Support\SharedProductFilters;
use Illuminate\Support\Facades\Auth;

/**
 * Общие настройки «Настроить отчет» на агентство: группировка и округление копеек.
 */
class AgencyReportViewSettingsService
{
    public function __construct(
        private readonly AgencyReportViewSettingsRepository $repository = new AgencyReportViewSettingsRepository,
    ) {}

    public function currentAgencyId(): ?int
    {
        $sessionAgencyId = session('current_agency_id');
        if (filled($sessionAgencyId) && (int) $sessionAgencyId > 0) {
            return (int) $sessionAgencyId;
        }

        $fallback = Auth::user()?->agencies()->value('agencies.id');

        return filled($fallback) && (int) $fallback > 0
            ? (int) $fallback
            : null;
    }

    public function matchesCurrentAgency(?int $openedAgencyId): bool
    {
        return $openedAgencyId === $this->currentAgencyId();
    }

    /**
     * Запись агентства → сессия SharedProductFilters (перезапись при каждом открытии экрана).
     */
    public function syncSessionFromAgency(?int $agencyId = null): void
    {
        $agencyId ??= $this->currentAgencyId();
        if ($agencyId === null) {
            return;
        }

        $settings = $this->repository->get($agencyId);
        if ($settings === null) {
            SharedProductFilters::forgetAgencyReportView($agencyId);

            return;
        }

        if (isset($settings['grouping']) && is_string($settings['grouping'])) {
            SharedProductFilters::rememberGrouping($settings['grouping'], $agencyId);
        } else {
            session()->forget("shared_product_filters.grouping.agency_{$agencyId}");
        }

        if (array_key_exists('round_kopecks', $settings)) {
            SharedProductFilters::rememberRoundKopecks((bool) $settings['round_kopecks'], $agencyId);
        } else {
            session()->forget("shared_product_filters.round_kopecks.agency_{$agencyId}");
        }
    }

    /**
     * Сохранить частичные поля атомарно, остальное из уже сохранённого не затирать.
     */
    public function save(?string $grouping = null, ?bool $roundKopecks = null, ?int $agencyId = null): void
    {
        $agencyId ??= $this->currentAgencyId();
        if ($agencyId === null) {
            return;
        }

        if ($grouping === null && $roundKopecks === null) {
            return;
        }

        $this->repository->updateAtomically($agencyId, function (array $current) use ($grouping, $roundKopecks): array {
            if ($grouping !== null) {
                $current['grouping'] = SharedProductFilters::normalizeGrouping($grouping);
            }

            if ($roundKopecks !== null) {
                $current['round_kopecks'] = $roundKopecks;
            }

            return $current;
        });
    }
}
