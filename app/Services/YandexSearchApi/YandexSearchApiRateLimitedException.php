<?php

namespace App\Services\YandexSearchApi;

use RuntimeException;

/**
 * Исчерпаны повторы HTTP 429. Курсор и незавершённый день сохраняются;
 * ночная очередь ставит повтор, ручной клик без автопродолжения показывает ошибку.
 */
final class YandexSearchApiRateLimitedException extends RuntimeException {}
