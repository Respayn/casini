<?php

namespace App\Services\YandexSearchApi;

use RuntimeException;

/**
 * Съём Search API остановлен до конца (бюджет времени и т.п.).
 * Уже сохранённые фразы остаются; повтор продолжит с курсора.
 */
final class YandexSearchApiCollectInterrupted extends RuntimeException {}
