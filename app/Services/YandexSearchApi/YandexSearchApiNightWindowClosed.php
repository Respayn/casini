<?php

namespace App\Services\YandexSearchApi;

use RuntimeException;

/**
 * Окно ночных отложенных заказов (00:00-06:00 МСК) закрыто: новые заказы не отправляем.
 */
final class YandexSearchApiNightWindowClosed extends RuntimeException {}
