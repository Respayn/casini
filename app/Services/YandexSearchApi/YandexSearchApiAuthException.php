<?php

namespace App\Services\YandexSearchApi;

use RuntimeException;

/**
 * HTTP 401/403 Search API: ключ или доступ неверны, повтор съёма не поможет.
 */
final class YandexSearchApiAuthException extends RuntimeException {}
