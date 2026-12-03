<?php

namespace Src\Domain\YandexMetrika;

use DateTimeImmutable;

/**
 * Данные о достижении цели из отчёта "Директ, сводка" Яндекс.Метрики.
 */
class YandexMetrikaGoalDirectSummary
{
    public function __construct(
        private ?int $id,
        private int $projectId,
        private string $goalName,
        private DateTimeImmutable $month,
        private string $grain,
        private int $conversions
    ) {}

    public static function restore(array $data): self
    {
        return new self(
            $data['id'] ?? null,
            $data['project_id'],
            $data['goal_name'],
            MetrikaMonth::fromMixed($data['month']),
            (string) ($data['grain'] ?? 'day'),
            (int) $data['conversions']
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

    public function getGoalName(): string
    {
        return $this->goalName;
    }

    public function getMonth(): DateTimeImmutable
    {
        return $this->month;
    }

    public function getGrain(): string
    {
        return $this->grain;
    }

    public function getConversions(): int
    {
        return $this->conversions;
    }
}
