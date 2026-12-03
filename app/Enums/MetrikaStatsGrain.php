<?php

namespace App\Enums;

/**
 * Тип строки Метрики: дневная или итог за месяц (старые данные до перехода на дни).
 */
enum MetrikaStatsGrain: string
{
    case Day = 'day';
    case Month = 'month';
}
