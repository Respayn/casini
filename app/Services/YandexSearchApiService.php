<?php

namespace App\Services;

use App\Services\YandexSearchApi\YandexSearchApiAuthException;
use App\Services\YandexSearchApi\YandexSearchApiCollectInterrupted;
use App\Services\YandexSearchApi\YandexSearchApiDeferredPending;
use App\Services\YandexSearchApi\YandexSearchApiNightWindowClosed;
use App\Services\YandexSearchApi\YandexSearchApiRateLimitedException;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class YandexSearchApiService
{
    private const DEFAULT_BASE_URL = 'https://searchapi.api.cloud.yandex.net/v2/web/search';

    private const DEFAULT_ASYNC_URL = 'https://searchapi.api.cloud.yandex.net/v2/web/searchAsync';

    private const DEFAULT_OPERATIONS_BASE_URL = 'https://operation.api.cloud.yandex.net/operations';

    /** Ночные отложенные заказы: 00:00:00-05:59:59 Europe/Moscow. */
    public const DEFERRED_ORDER_TIMEZONE = 'Europe/Moscow';

    public const DEFERRED_ORDER_WINDOW_END_HOUR = 6;

    private const MAX_RESULTS = 100;

    /** Первый запрос + 2 повтора той же фразы при HTTP 429. */
    private const MAX_ATTEMPTS = 3;

    private const RATE_LIMIT_CACHE_KEY = 'yandex_search_api.rate_limit.next_at_ms';

    private const RATE_LIMIT_LOCK_KEY = 'yandex_search_api.rate_limit.lock';

    private const OPERATIONS_RATE_LIMIT_CACHE_KEY = 'yandex_search_api.operations_rate_limit.next_at_ms';

    private const OPERATIONS_RATE_LIMIT_LOCK_KEY = 'yandex_search_api.operations_rate_limit.lock';

    private const RATE_LIMIT_HUMAN_MESSAGE = 'Яндекс ограничил частоту запросов Search API. Съём продолжится со следующей попытки.';

    /** Верхняя граница ожидания по заголовку Retry-After. */
    private const RETRY_AFTER_MAX_SECONDS = 10;

    private ?string $apiKey = null;

    private ?string $folderId = null;

    public function setupClient(?string $apiKey = null, ?string $folderId = null): void
    {
        $this->apiKey = $apiKey;
        $this->folderId = $folderId;
    }

    public function validateCredentials(): bool
    {
        [$apiKey, $folderId] = $this->resolveCredentials();

        if ($apiKey === null || $apiKey === '') {
            throw new \InvalidArgumentException('Yandex Search API key is required');
        }

        if ($folderId === null || $folderId === '') {
            throw new \InvalidArgumentException('Yandex Search API folder id is required');
        }

        return true;
    }

    public function hasPlatformCredentials(): bool
    {
        try {
            $this->validateCredentials();

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    public function isDeferredOrderWindowOpen(?Carbon $now = null): bool
    {
        if ((bool) config('services.yandex_search_api.deferred_order_window_force_open', false)) {
            return true;
        }

        $moscow = ($now ?? Carbon::now('UTC'))->copy()->timezone(self::DEFERRED_ORDER_TIMEZONE);

        return (int) $moscow->format('G') < self::DEFERRED_ORDER_WINDOW_END_HOUR;
    }

    /**
     * @return list<array{position: int, url: string, title: string}>
     */
    public function searchWeb(
        string $phrase,
        int $regionId,
        int $results = self::MAX_RESULTS,
        ?Carbon $deadline = null,
    ): array {
        $this->validateCredentials();
        [$apiKey, $folderId] = $this->resolveCredentials();

        $results = max(1, min(self::MAX_RESULTS, $results));
        $baseUrl = (string) config('services.yandex_search_api.base_url', self::DEFAULT_BASE_URL);
        $payload = $this->buildSearchPayload($phrase, $regionId, $folderId, $results);

        $response = $this->postSearch($baseUrl, $apiKey, $payload, $phrase, $regionId, $deadline);

        return $this->parseOrganicResults($response->json() ?? []);
    }

    /**
     * Отложенный заказ: возвращает id операции Yandex Cloud.
     */
    public function searchWebAsync(
        string $phrase,
        int $regionId,
        int $results = self::MAX_RESULTS,
        ?Carbon $deadline = null,
        ?Carbon $now = null,
    ): string {
        if (! $this->isDeferredOrderWindowOpen($now)) {
            throw new YandexSearchApiNightWindowClosed(
                'Окно ночных отложенных заказов Search API закрыто (до 06:00 по Москве).'
            );
        }

        $this->validateCredentials();
        [$apiKey, $folderId] = $this->resolveCredentials();

        $results = max(1, min(self::MAX_RESULTS, $results));
        $asyncUrl = (string) config('services.yandex_search_api.async_url', self::DEFAULT_ASYNC_URL);
        $payload = $this->buildSearchPayload($phrase, $regionId, $folderId, $results);

        $response = $this->postSearch($asyncUrl, $apiKey, $payload, $phrase, $regionId, $deadline);
        $json = $response->json() ?? [];
        $operationId = (string) ($json['id'] ?? '');

        if ($operationId === '') {
            throw new \RuntimeException(
                'Yandex Search API: пустой id операции searchAsync: '.Str::limit($response->body(), 200)
            );
        }

        return $operationId;
    }

    /**
     * Забор результата отложенного заказа.
     *
     * @return list<array{position: int, url: string, title: string}>|null null = ещё не готово
     */
    public function fetchAsyncSearchResults(string $operationId, ?Carbon $deadline = null): ?array
    {
        $this->validateCredentials();
        [$apiKey] = $this->resolveCredentials();

        $base = rtrim(
            (string) config('services.yandex_search_api.operations_base_url', self::DEFAULT_OPERATIONS_BASE_URL),
            '/'
        );
        $timeout = (int) config('services.yandex_search_api.timeout', 30);
        $url = $base.'/'.$operationId;

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $this->ensureWithinDeadline($deadline);
            $this->waitForRateLimit(
                $deadline,
                self::OPERATIONS_RATE_LIMIT_CACHE_KEY,
                self::OPERATIONS_RATE_LIMIT_LOCK_KEY,
                max(0, (int) config(
                    'services.yandex_search_api.operations_min_interval_ms',
                    (int) config('services.yandex_search_api.min_interval_ms', 1500)
                )),
            );
            $this->ensureWithinDeadline($deadline);

            $httpTimeout = $this->httpTimeoutSeconds($timeout, $deadline);

            $response = Http::withHeaders([
                'Authorization' => 'Api-Key '.$apiKey,
            ])
                ->timeout($httpTimeout)
                ->acceptJson()
                ->get($url);

            $status = $response->status();

            if ($status === 429) {
                $this->deferRateLimitAfterThrottle(
                    $response,
                    self::OPERATIONS_RATE_LIMIT_CACHE_KEY,
                    self::OPERATIONS_RATE_LIMIT_LOCK_KEY,
                );

                Log::info('Yandex Search API operations rate limited', [
                    'operation_id' => $operationId,
                    'attempt' => $attempt,
                    'body' => Str::limit($response->body(), 500),
                ]);

                if ($attempt < self::MAX_ATTEMPTS) {
                    continue;
                }

                throw new YandexSearchApiRateLimitedException(self::RATE_LIMIT_HUMAN_MESSAGE);
            }

            if ($status === 401 || $status === 403) {
                throw new YandexSearchApiAuthException(
                    'Yandex Search API: ошибка авторизации HTTP '.$status
                );
            }

            if ($response->serverError()) {
                throw new RequestException($response);
            }

            if (! $response->successful()) {
                throw new \RuntimeException(
                    'Yandex Search API operation error HTTP '.$status.': '.Str::limit($response->body(), 200)
                );
            }

            $json = $response->json() ?? [];
            $done = (bool) ($json['done'] ?? false);

            if (! $done) {
                $pollSeconds = max(30, (int) config('services.yandex_search_api.deferred_poll_interval_seconds', 60));

                throw new YandexSearchApiDeferredPending(
                    'Отложенный заказ Search API ещё выполняется.',
                    $pollSeconds,
                );
            }

            if (isset($json['error']) && is_array($json['error'])) {
                $message = (string) ($json['error']['message'] ?? 'Ошибка отложенного заказа Search API');

                throw new \RuntimeException($message);
            }

            $payload = $json['response'] ?? [];
            if (! is_array($payload)) {
                $payload = [];
            }

            return $this->parseOrganicResults($payload);
        }

        throw new YandexSearchApiRateLimitedException(self::RATE_LIMIT_HUMAN_MESSAGE);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSearchPayload(string $phrase, int $regionId, ?string $folderId, int $results): array
    {
        return [
            'query' => [
                'searchType' => 'SEARCH_TYPE_RU',
                'queryText' => $phrase,
            ],
            'folderId' => $folderId,
            'region' => (string) $regionId,
            'groupSpec' => [
                'groupsOnPage' => $results,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postSearch(
        string $url,
        ?string $apiKey,
        array $payload,
        string $phrase,
        int $regionId,
        ?Carbon $deadline,
    ): Response {
        $timeout = (int) config('services.yandex_search_api.timeout', 30);

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $this->ensureWithinDeadline($deadline);
            $this->waitForRateLimit(
                $deadline,
                self::RATE_LIMIT_CACHE_KEY,
                self::RATE_LIMIT_LOCK_KEY,
                max(0, (int) config('services.yandex_search_api.min_interval_ms', 1500)),
            );
            $this->ensureWithinDeadline($deadline);

            $httpTimeout = $this->httpTimeoutSeconds($timeout, $deadline);

            $response = Http::withHeaders([
                'Authorization' => 'Api-Key '.$apiKey,
                'Content-Type' => 'application/json',
            ])
                ->timeout($httpTimeout)
                ->acceptJson()
                ->post($url, $payload);

            if ($response->status() === 429) {
                $this->deferRateLimitAfterThrottle(
                    $response,
                    self::RATE_LIMIT_CACHE_KEY,
                    self::RATE_LIMIT_LOCK_KEY,
                );

                Log::info('Yandex Search API rate limited', [
                    'phrase' => $phrase,
                    'region_id' => $regionId,
                    'attempt' => $attempt,
                    'url' => $url,
                    'body' => Str::limit($response->body(), 500),
                ]);

                if ($attempt < self::MAX_ATTEMPTS) {
                    continue;
                }

                throw new YandexSearchApiRateLimitedException(self::RATE_LIMIT_HUMAN_MESSAGE);
            }

            if ($response->serverError()) {
                throw new RequestException($response);
            }

            $status = $response->status();

            if ($status === 401 || $status === 403) {
                Log::warning('Yandex Search API authorization failed', [
                    'status' => $status,
                    'body' => Str::limit($response->body(), 500),
                    'phrase' => $phrase,
                    'region_id' => $regionId,
                ]);

                throw new YandexSearchApiAuthException(
                    'Yandex Search API: ошибка авторизации HTTP '.$status
                );
            }

            if (! $response->successful()) {
                Log::warning('Yandex Search API request failed', [
                    'status' => $status,
                    'body' => Str::limit($response->body(), 500),
                    'phrase' => $phrase,
                    'region_id' => $regionId,
                ]);

                throw new \RuntimeException(
                    'Yandex Search API error HTTP '.$status.': '.Str::limit($response->body(), 200)
                );
            }

            return $response;
        }

        throw new \RuntimeException('Yandex Search API: исчерпаны попытки запроса');
    }

    /**
     * Общая пауза на ключ: Яндекс пускает 1 запрос в секунду.
     * Замок только на чтение/запись срока; ожидание снаружи, чтобы другой воркер мог записать Retry-After.
     * Для POST search и GET operations - разные ключи кэша (раздельные квоты).
     */
    private function waitForRateLimit(
        ?Carbon $deadline,
        string $cacheKey,
        string $lockKey,
        int $intervalMs,
    ): void {
        $intervalMs = max(0, $intervalMs);
        $lockSeconds = max(10, (int) ceil($intervalMs / 1000) + 5);

        while (true) {
            $lockWaitSeconds = $this->resolveLockWaitSeconds($deadline);
            $waitMs = 0;
            $reserved = false;

            $this->withRateLimitLock(
                $lockKey,
                $lockSeconds,
                $lockWaitSeconds,
                function () use ($cacheKey, $intervalMs, $deadline, &$waitMs, &$reserved): void {
                    $nowMs = (int) floor(microtime(true) * 1000);
                    $nextAtMs = (int) Cache::get($cacheKey, 0);

                    if ($nextAtMs <= $nowMs) {
                        Cache::put($cacheKey, $nowMs + $intervalMs, now()->addMinutes(5));
                        $reserved = true;

                        return;
                    }

                    $waitMs = $nextAtMs - $nowMs;

                    if ($deadline !== null) {
                        $remainingMs = max(0, ($deadline->getTimestamp() * 1000) - $nowMs);

                        if ($remainingMs <= 0 || $waitMs > $remainingMs) {
                            throw new YandexSearchApiCollectInterrupted(
                                'Съём Search API остановлен по лимиту времени. Продолжение со следующей попытки.',
                            );
                        }
                    }
                }
            );

            if ($reserved) {
                return;
            }

            if ($waitMs > 0) {
                usleep($waitMs * 1000);
            }
        }
    }

    /**
     * После HTTP 429 сдвигаем очередь: Retry-After (не дольше 10 с) или retry_backoff_ms.
     *
     * @param  Response  $response
     */
    private function deferRateLimitAfterThrottle($response, string $cacheKey, string $lockKey): void
    {
        $backoffMs = max(0, (int) config('services.yandex_search_api.retry_backoff_ms', 3000));
        $retryAfter = $response->header('Retry-After');

        if (is_numeric($retryAfter) && (float) $retryAfter > 0) {
            $seconds = (int) ceil((float) $retryAfter);
            $backoffMs = min(self::RETRY_AFTER_MAX_SECONDS, max(1, $seconds)) * 1000;
        }

        if ($backoffMs <= 0) {
            return;
        }

        $lockSeconds = max(10, (int) ceil($backoffMs / 1000) + 5);
        $lockWaitSeconds = max(0, (int) config('services.yandex_search_api.lock_wait_seconds', 10));

        $this->withRateLimitLock($lockKey, $lockSeconds, $lockWaitSeconds, function () use ($cacheKey, $backoffMs): void {
            $nowMs = (int) floor(microtime(true) * 1000);
            $nextAtMs = max((int) Cache::get($cacheKey, 0), $nowMs + $backoffMs);
            Cache::put($cacheKey, $nextAtMs, now()->addMinutes(5));
        });
    }

    private function withRateLimitLock(
        string $lockKey,
        int $lockSeconds,
        int $lockWaitSeconds,
        callable $callback,
    ): void {
        $store = Cache::getStore();

        if ($store instanceof LockProvider) {
            Cache::lock($lockKey, $lockSeconds)->block($lockWaitSeconds, $callback);

            return;
        }

        $callback();
    }

    private function resolveLockWaitSeconds(?Carbon $deadline): int
    {
        $lockWaitSeconds = max(0, (int) config('services.yandex_search_api.lock_wait_seconds', 10));
        $remainingSeconds = $this->remainingSeconds($deadline);

        if ($remainingSeconds === null) {
            return $lockWaitSeconds;
        }

        if ($remainingSeconds <= 0) {
            throw new YandexSearchApiCollectInterrupted(
                'Съём Search API остановлен по лимиту времени. Продолжение со следующей попытки.',
            );
        }

        return min($lockWaitSeconds, $remainingSeconds);
    }

    private function ensureWithinDeadline(?Carbon $deadline): void
    {
        if ($deadline === null) {
            return;
        }

        if (Carbon::now()->gte($deadline)) {
            throw new YandexSearchApiCollectInterrupted(
                'Съём Search API остановлен по лимиту времени. Продолжение со следующей попытки.',
            );
        }
    }

    private function remainingSeconds(?Carbon $deadline): ?int
    {
        if ($deadline === null) {
            return null;
        }

        return max(0, $deadline->getTimestamp() - Carbon::now()->getTimestamp());
    }

    private function httpTimeoutSeconds(int $configuredTimeout, ?Carbon $deadline): int
    {
        $timeout = max(1, $configuredTimeout);
        $remaining = $this->remainingSeconds($deadline);

        if ($remaining === null) {
            return $timeout;
        }

        if ($remaining <= 0) {
            throw new YandexSearchApiCollectInterrupted(
                'Съём Search API остановлен по лимиту времени. Продолжение со следующей попытки.',
            );
        }

        return max(1, min($timeout, $remaining));
    }

    /**
     * @param  list<array{position: int, url: string, title: string}>  $results
     */
    public function resolvePositionForDomain(array $results, string $projectDomain): ?int
    {
        $normalizedDomain = $this->normalizeDomain($projectDomain);

        if ($normalizedDomain === '') {
            return null;
        }

        foreach ($results as $item) {
            $url = (string) ($item['url'] ?? '');
            $host = $this->normalizeDomain(parse_url($url, PHP_URL_HOST) ?: $url);

            if ($host === '') {
                continue;
            }

            if ($host === $normalizedDomain || Str::endsWith($host, '.'.$normalizedDomain)) {
                return isset($item['position']) ? (int) $item['position'] : null;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{position: int, url: string, title: string}>
     */
    public function parseOrganicResults(array $payload): array
    {
        $rawData = $payload['rawData'] ?? null;

        if (is_string($rawData) && $rawData !== '') {
            $decoded = base64_decode($rawData, true);
            if ($decoded !== false && str_contains($decoded, '<yandexsearch')) {
                return $this->parseXmlOrganicResults($decoded);
            }

            // Sometimes rawData is already a structured array after json_decode edge cases
        }

        if (is_array($rawData)) {
            $groups = data_get($rawData, 'groups') ?? [];
            if (is_array($groups) && $groups !== []) {
                return $this->mapGroupsToResults($groups);
            }
        }

        $groups = data_get($payload, 'groups')
            ?? data_get($payload, 'response.groups')
            ?? [];

        if (is_array($groups) && $groups !== []) {
            return $this->mapGroupsToResults($groups);
        }

        $documents = data_get($payload, 'documents')
            ?? data_get($payload, 'results')
            ?? [];

        return $this->mapDocumentsToResults(is_array($documents) ? $documents : []);
    }

    /**
     * @return list<array{position: int, url: string, title: string}>
     */
    private function parseXmlOrganicResults(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        $document = simplexml_load_string($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($document === false) {
            return [];
        }

        $results = [];
        $position = 1;

        $groups = $document->xpath('//group') ?: [];
        foreach ($groups as $group) {
            $doc = $group->doc[0] ?? null;
            if ($doc === null) {
                continue;
            }

            $url = trim((string) ($doc->url ?? ''));
            if ($url === '') {
                continue;
            }

            $title = trim(html_entity_decode(strip_tags((string) ($doc->title ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            $results[] = [
                'position' => $position++,
                'url' => $url,
                'title' => $title,
            ];
        }

        return $results;
    }

    /**
     * @param  array<int, mixed>  $groups
     * @return list<array{position: int, url: string, title: string}>
     */
    private function mapGroupsToResults(array $groups): array
    {
        $results = [];
        $position = 1;

        foreach ($groups as $group) {
            if (! is_array($group)) {
                continue;
            }

            $docs = $group['documents'] ?? $group['docs'] ?? [];
            if (! is_array($docs) || $docs === []) {
                continue;
            }

            $doc = $docs[0] ?? null;
            if (! is_array($doc)) {
                continue;
            }

            $url = (string) ($doc['url'] ?? $doc['link'] ?? '');
            if ($url === '') {
                continue;
            }

            $results[] = [
                'position' => $position++,
                'url' => $url,
                'title' => (string) ($doc['title'] ?? $doc['headline'] ?? ''),
            ];
        }

        return $results;
    }

    /**
     * @param  array<int, mixed>  $documents
     * @return list<array{position: int, url: string, title: string}>
     */
    private function mapDocumentsToResults(array $documents): array
    {
        $results = [];
        $position = 1;

        foreach ($documents as $doc) {
            if (! is_array($doc)) {
                continue;
            }

            $url = (string) ($doc['url'] ?? $doc['link'] ?? '');
            if ($url === '') {
                continue;
            }

            $results[] = [
                'position' => isset($doc['position']) ? (int) $doc['position'] : $position,
                'url' => $url,
                'title' => (string) ($doc['title'] ?? $doc['headline'] ?? ''),
            ];
            $position++;
        }

        return $results;
    }

    private function normalizeDomain(string $domain): string
    {
        $domain = mb_strtolower(trim($domain));
        $domain = preg_replace('#^https?://#', '', $domain) ?? $domain;
        $domain = preg_replace('#^www\.#', '', $domain) ?? $domain;
        $domain = explode('/', $domain)[0] ?? $domain;

        return rtrim($domain, '.');
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveCredentials(): array
    {
        $apiKey = $this->apiKey ?? config('services.yandex_search_api.api_key');
        $folderId = $this->folderId ?? config('services.yandex_search_api.folder_id');

        return [
            is_string($apiKey) ? $apiKey : null,
            is_string($folderId) ? $folderId : null,
        ];
    }
}
