<?php

namespace Tests\Unit\Services;

use App\Services\YandexSearchApi\YandexSearchApiAuthException;
use App\Services\YandexSearchApi\YandexSearchApiCollectInterrupted;
use App\Services\YandexSearchApi\YandexSearchApiDeferredPending;
use App\Services\YandexSearchApi\YandexSearchApiNightWindowClosed;
use App\Services\YandexSearchApi\YandexSearchApiRateLimitedException;
use App\Services\YandexSearchApiService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class YandexSearchApiServiceUnitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.yandex_search_api.api_key' => 'test-key',
            'services.yandex_search_api.folder_id' => 'test-folder',
            'services.yandex_search_api.base_url' => 'https://searchapi.test/v2/web/search',
            'services.yandex_search_api.async_url' => 'https://searchapi.test/v2/web/searchAsync',
            'services.yandex_search_api.operations_base_url' => 'https://operation.test/operations',
            'services.yandex_search_api.min_interval_ms' => 0,
            'services.yandex_search_api.retry_backoff_ms' => 0,
            'services.yandex_search_api.deferred_order_window_force_open' => true,
        ]);

        Cache::forget('yandex_search_api.rate_limit.next_at_ms');
    }

    #[Test]
    public function test_resolve_position_for_domain_matches_host_and_subdomain(): void
    {
        $service = new YandexSearchApiService;
        $results = [
            ['position' => 1, 'url' => 'https://other.ru/page', 'title' => 'Other'],
            ['position' => 2, 'url' => 'https://www.example.com/seo', 'title' => 'Example'],
        ];

        $this->assertSame(2, $service->resolvePositionForDomain($results, 'example.com'));
        $this->assertSame(2, $service->resolvePositionForDomain($results, 'https://example.com'));
        $this->assertNull($service->resolvePositionForDomain($results, 'missing.ru'));
    }

    #[Test]
    public function test_search_web_waits_min_interval_between_requests(): void
    {
        config(['services.yandex_search_api.min_interval_ms' => 200]);
        Cache::forget('yandex_search_api.rate_limit.next_at_ms');

        Http::fake([
            'searchapi.test/*' => Http::response([
                'groups' => [
                    ['documents' => [['url' => 'https://example.com', 'title' => 'Example']]],
                ],
            ], 200),
        ]);

        $service = new YandexSearchApiService;

        $startedAt = microtime(true);
        $service->searchWeb('фраза один', 213);
        $service->searchWeb('фраза два', 213);
        $elapsedMs = (microtime(true) - $startedAt) * 1000;

        $this->assertGreaterThanOrEqual(180, $elapsedMs);
        Http::assertSentCount(2);
    }

    #[Test]
    public function test_search_web_retries_same_phrase_on_429(): void
    {
        config([
            'services.yandex_search_api.min_interval_ms' => 0,
            'services.yandex_search_api.retry_backoff_ms' => 80,
        ]);
        Cache::forget('yandex_search_api.rate_limit.next_at_ms');

        Http::fake([
            'searchapi.test/*' => Http::sequence()
                ->push(['message' => 'rate quota limit exceed'], 429)
                ->push([
                    'groups' => [
                        ['documents' => [['url' => 'https://example.com', 'title' => 'Example']]],
                    ],
                ], 200),
        ]);

        $service = new YandexSearchApiService;
        $startedAt = microtime(true);
        $results = $service->searchWeb('фраза с повтором', 213);
        $elapsedMs = (microtime(true) - $startedAt) * 1000;

        $this->assertCount(1, $results);
        $this->assertSame('https://example.com', $results[0]['url']);
        $this->assertGreaterThanOrEqual(60, $elapsedMs);
        Http::assertSentCount(2);
    }

    #[Test]
    public function test_search_web_throws_after_exhausted_429_retries(): void
    {
        config([
            'services.yandex_search_api.min_interval_ms' => 0,
            'services.yandex_search_api.retry_backoff_ms' => 0,
        ]);

        Http::fake([
            'searchapi.test/*' => Http::response(['message' => 'rate quota limit exceed'], 429),
        ]);

        $service = new YandexSearchApiService;

        try {
            $service->searchWeb('фраза без удачи', 213);
            $this->fail('Ожидался YandexSearchApiRateLimitedException после исчерпания повторов 429');
        } catch (YandexSearchApiRateLimitedException $e) {
            $this->assertStringContainsString('ограничил частоту запросов', $e->getMessage());
            $this->assertStringNotContainsString('429', $e->getMessage());
            Http::assertSentCount(3);
        }
    }

    #[Test]
    public function test_search_web_honors_retry_after_header_on_429(): void
    {
        config([
            'services.yandex_search_api.min_interval_ms' => 0,
            'services.yandex_search_api.retry_backoff_ms' => 5000,
        ]);
        Cache::forget('yandex_search_api.rate_limit.next_at_ms');

        Http::fake([
            'searchapi.test/*' => Http::sequence()
                ->push(['message' => 'rate quota limit exceed'], 429, ['Retry-After' => '1'])
                ->push([
                    'groups' => [
                        ['documents' => [['url' => 'https://example.com', 'title' => 'Example']]],
                    ],
                ], 200),
        ]);

        $service = new YandexSearchApiService;
        $startedAt = microtime(true);
        $service->searchWeb('фраза с Retry-After', 213);
        $elapsedMs = (microtime(true) - $startedAt) * 1000;

        $this->assertGreaterThanOrEqual(800, $elapsedMs);
        $this->assertLessThan(4000, $elapsedMs);
        Http::assertSentCount(2);
    }

    #[Test]
    public function test_search_web_throws_auth_exception_on_401(): void
    {
        config(['services.yandex_search_api.min_interval_ms' => 0]);

        Http::fake([
            'searchapi.test/*' => Http::response(['message' => 'Unauthorized'], 401),
        ]);

        $service = new YandexSearchApiService;

        $this->expectException(YandexSearchApiAuthException::class);
        $service->searchWeb('фраза без ключа', 213);
    }

    #[Test]
    public function test_search_web_interrupts_when_deadline_expires_during_429_retries(): void
    {
        config(['services.yandex_search_api.min_interval_ms' => 0]);

        $startedAt = Carbon::parse('2026-12-01 12:00:00', 'UTC');
        Carbon::setTestNow($startedAt);
        $deadline = $startedAt->copy()->addSeconds(5);

        $call = 0;
        Http::fake(function () use (&$call, $startedAt) {
            $call++;
            Carbon::setTestNow($startedAt->copy()->addSeconds(3 * $call));

            return Http::response(['message' => 'rate quota limit exceed'], 429);
        });

        $service = new YandexSearchApiService;

        try {
            $service->searchWeb('фраза у дедлайна', 213, deadline: $deadline);
            $this->fail('Ожидался YandexSearchApiCollectInterrupted при исчерпании бюджета времени');
        } catch (YandexSearchApiCollectInterrupted $e) {
            $this->assertStringContainsString('лимиту времени', $e->getMessage());
            Http::assertSentCount(2);
        } finally {
            Carbon::setTestNow();
        }
    }

    #[Test]
    public function test_search_web_throws_when_rate_limit_lock_is_busy(): void
    {
        config([
            'services.yandex_search_api.min_interval_ms' => 100,
            'services.yandex_search_api.lock_wait_seconds' => 0,
        ]);

        Http::fake([
            'searchapi.test/*' => Http::response([
                'groups' => [
                    ['documents' => [['url' => 'https://example.com', 'title' => 'Example']]],
                ],
            ], 200),
        ]);

        $lock = Cache::lock('yandex_search_api.rate_limit.lock', 10);
        $this->assertTrue($lock->get());

        try {
            $service = new YandexSearchApiService;
            $service->searchWeb('фраза при занятом замке', 213);
            $this->fail('Ожидался LockTimeoutException при занятом замке');
        } catch (LockTimeoutException) {
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
    }

    #[Test]
    public function test_parse_organic_results_from_base64_xml(): void
    {
        $service = new YandexSearchApiService;
        $xml = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<yandexsearch version="1.0">
  <response>
    <results>
      <grouping>
        <group>
          <doc>
            <url>https://a.ru/page</url>
            <title>A</title>
          </doc>
        </group>
        <group>
          <doc>
            <url>https://b.ru/page</url>
            <title>B</title>
          </doc>
        </group>
      </grouping>
    </results>
  </response>
</yandexsearch>
XML;

        $parsed = $service->parseOrganicResults([
            'rawData' => base64_encode($xml),
        ]);

        $this->assertCount(2, $parsed);
        $this->assertSame(1, $parsed[0]['position']);
        $this->assertSame('https://a.ru/page', $parsed[0]['url']);
        $this->assertSame(2, $parsed[1]['position']);
    }

    #[Test]
    public function test_parse_organic_results_from_groups(): void
    {
        $service = new YandexSearchApiService;
        $parsed = $service->parseOrganicResults([
            'groups' => [
                ['documents' => [['url' => 'https://a.ru', 'title' => 'A']]],
                ['documents' => [['url' => 'https://b.ru', 'title' => 'B']]],
            ],
        ]);

        $this->assertCount(2, $parsed);
        $this->assertSame(1, $parsed[0]['position']);
        $this->assertSame('https://a.ru', $parsed[0]['url']);
        $this->assertSame(2, $parsed[1]['position']);
    }

    #[Test]
    public function test_search_web_async_returns_operation_id(): void
    {
        Http::fake([
            'searchapi.test/v2/web/searchAsync' => Http::response(['id' => 'op-123'], 200),
        ]);

        $service = new YandexSearchApiService;
        $operationId = $service->searchWebAsync('фраза', 213);

        $this->assertSame('op-123', $operationId);
    }

    #[Test]
    public function test_search_web_async_rejects_outside_night_window(): void
    {
        config(['services.yandex_search_api.deferred_order_window_force_open' => false]);
        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:00', 'Europe/Moscow'));

        $service = new YandexSearchApiService;

        $this->expectException(YandexSearchApiNightWindowClosed::class);
        $service->searchWebAsync('фраза', 213);
    }

    #[Test]
    public function test_fetch_async_search_results_pending_and_done(): void
    {
        Http::fake([
            'operation.test/operations/op-1' => Http::sequence()
                ->push(['id' => 'op-1', 'done' => false], 200)
                ->push([
                    'id' => 'op-1',
                    'done' => true,
                    'response' => [
                        'groups' => [
                            ['documents' => [['url' => 'https://example.com', 'title' => 'Example']]],
                        ],
                    ],
                ], 200),
        ]);

        $service = new YandexSearchApiService;

        try {
            $service->fetchAsyncSearchResults('op-1');
            $this->fail('Expected deferred pending');
        } catch (YandexSearchApiDeferredPending $e) {
            $this->assertGreaterThan(0, $e->retryAfterSeconds);
        }

        $results = $service->fetchAsyncSearchResults('op-1');
        $this->assertSame('https://example.com', $results[0]['url'] ?? null);
    }

    #[Test]
    public function test_deferred_order_window_open_before_6_moscow(): void
    {
        config(['services.yandex_search_api.deferred_order_window_force_open' => false]);
        $service = new YandexSearchApiService;

        $this->assertTrue($service->isDeferredOrderWindowOpen(
            Carbon::parse('2026-12-03 05:59:00', 'Europe/Moscow')->utc()
        ));
        $this->assertFalse($service->isDeferredOrderWindowOpen(
            Carbon::parse('2026-12-03 06:00:00', 'Europe/Moscow')->utc()
        ));
    }

    #[Test]
    public function test_fetch_async_throws_rate_limited_after_exhausted_429(): void
    {
        config([
            'services.yandex_search_api.operations_min_interval_ms' => 0,
            'services.yandex_search_api.retry_backoff_ms' => 0,
        ]);
        Cache::forget('yandex_search_api.operations_rate_limit.next_at_ms');

        Http::fake([
            'operation.test/operations/op-429' => Http::response(['message' => 'quota'], 429),
        ]);

        $service = new YandexSearchApiService;

        try {
            $service->fetchAsyncSearchResults('op-429');
            $this->fail('Ожидался YandexSearchApiRateLimitedException');
        } catch (YandexSearchApiRateLimitedException $e) {
            $this->assertStringContainsString('частоту', $e->getMessage());
        }

        Http::assertSentCount(3);
    }
}
