<?php

namespace Src\Domain\YandexMetrika;

use DateTimeImmutable;

class YandexMetrikaSearchEnginesStats
{
    public const COVERAGE_ENGINE = '__coverage__';

    public function __construct(
        private ?int $id,
        private int $projectId,
        private string $searchEngine,
        private DateTimeImmutable $month,
        private string $grain,
        private int $visits,
        private int $conversions,
        private ?bool $visitsCollected = null,
        private ?bool $conversionsCollected = null,
    ) {}

    public static function restore(array $data): self
    {
        return new self(
            $data['id'] ?? null,
            $data['project_id'],
            $data['search_engine'],
            MetrikaMonth::fromMixed($data['month']),
            (string) ($data['grain'] ?? 'day'),
            (int) $data['visits'],
            (int) $data['conversions'],
            isset($data['visits_collected']) ? (bool) $data['visits_collected'] : null,
            isset($data['conversions_collected']) ? (bool) $data['conversions_collected'] : null,
        );
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProjectId(): int
    {
        return $this->projectId;
    }

    public function getSearchEngine(): string
    {
        return $this->searchEngine;
    }

    public function getMonth(): DateTimeImmutable
    {
        return $this->month;
    }

    public function getGrain(): string
    {
        return $this->grain;
    }

    public function hasVisits(): bool
    {
        return $this->visitsCollected ?? ($this->grain === 'month' || $this->visits > 0);
    }

    public function hasConversions(): bool
    {
        return $this->conversionsCollected ?? ($this->grain === 'month' || $this->conversions > 0);
    }

    public function getVisits(): int
    {
        return $this->visits;
    }

    public function getConversions(): int
    {
        return $this->conversions;
    }
}
