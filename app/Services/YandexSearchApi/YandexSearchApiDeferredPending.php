<?php

namespace App\Services\YandexSearchApi;

use RuntimeException;

/**
 * Отложенный заказ ещё не готов или ждём минимальные 5 минут.
 * Повтор не тратит попытки ночной очереди.
 */
final class YandexSearchApiDeferredPending extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $retryAfterSeconds = 300,
    ) {
        parent::__construct($message);
    }
}
