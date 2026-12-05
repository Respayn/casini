<?php

namespace App\Enums;

enum AttributionModel: string
{
    case CROSS_DEVICE_FIRST = 'cross_device_first';
    case LAST = 'last';
    case CROSS_DEVICE_LAST_SIGNIFICANT = 'cross_device_last_significant';
    case AUTOMATIC = 'automatic';

    public function label(): string
    {
        return match ($this) {
            self::CROSS_DEVICE_FIRST => 'Первый переход (кросс-девайс)',
            self::LAST => 'Последний переход',
            self::CROSS_DEVICE_LAST_SIGNIFICANT => 'Последний значимый переход (кросс-девайс)',
            self::AUTOMATIC => 'Автоматическая атрибуция',
        };
    }

    public static function normalize(mixed $value): self
    {
        $code = is_string($value) ? trim($value) : '';

        return match ($code) {
            'first' => self::CROSS_DEVICE_FIRST,
            'lastsign' => self::CROSS_DEVICE_LAST_SIGNIFICANT,
            'last_yandex_direct_click', 'cross_device_last_yandex_direct_click' => self::AUTOMATIC,
            default => self::tryFrom($code) ?? self::AUTOMATIC,
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $model) => [
                'value' => $model->value,
                'label' => $model->label(),
            ],
            self::cases()
        );
    }
}
