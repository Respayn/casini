<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'yandex_direct' => [
        'client_id' => env('YANDEX_DIRECT_CLIENT_ID'),
        'client_secret' => env('YANDEX_DIRECT_CLIENT_SECRET'),
        'redirect_uri' => env('YANDEX_DIRECT_REDIRECT_URI', 'https://oauth.yandex.ru/verification_code'),

        'api_url' => env('YANDEX_DIRECT_API_URL', 'https://api.direct.yandex.com/json/v5/'),
        'sandbox_api_url' => env('YANDEX_DIRECT_SANDBOX_API_URL', 'https://api-sandbox.direct.yandex.com/json/v5/'),

        'test_token' => env('YANDEX_DIRECT_TEST_TOKEN'),
        'test_client_login' => env('YANDEX_DIRECT_TEST_CLIENT_LOGIN'),

        'v4_api_url' => 'https://api.direct.yandex.ru/live/v4/json/',
        'v4_sandbox_url' => 'https://api-sandbox.direct.yandex.ru/live/v4/json/',

        'use_sandbox' => env('YANDEX_DIRECT_USE_SANDBOX', false),
    ],

    'yandex_metrika' => [
        'client_id' => env('YANDEX_METRIKA_CLIENT_ID'),
        'client_secret' => env('YANDEX_METRIKA_CLIENT_SECRET'),
        'redirect_uri' => env('YANDEX_METRIKA_REDIRECT_URI'),

        // API параметры
        'api_url' => env('YANDEX_METRIKA_API_URL', 'https://api-metrika.yandex.net/'),

        'test_token' => env('YANDEX_METRIKA_TEST_TOKEN'),
        'test_client_login' => env('YANDEX_METRIKA_TEST_CLIENT_LOGIN'),
        'test_counter_id' => env('YANDEX_METRIKA_TEST_COUNTER_ID'),

        // Настройки запросов
        'timeout' => 15,
        'cache_ttl' => 3600,
    ],

    'yandex_search_api' => [
        'api_key' => env('YANDEX_SEARCH_API_API_KEY'),
        'folder_id' => env('YANDEX_SEARCH_API_FOLDER_ID'),
        'test_token' => env('YANDEX_SEARCH_API_TEST_TOKEN'),
        'test_folder_id' => env('YANDEX_SEARCH_API_TEST_FOLDER_ID'),
        'base_url' => env('YANDEX_SEARCH_API_BASE_URL', 'https://searchapi.api.cloud.yandex.net/v2/web/search'),
        'async_url' => env('YANDEX_SEARCH_API_ASYNC_URL', 'https://searchapi.api.cloud.yandex.net/v2/web/searchAsync'),
        'operations_base_url' => env(
            'YANDEX_SEARCH_API_OPERATIONS_BASE_URL',
            'https://operation.api.cloud.yandex.net/operations'
        ),
        'timeout' => (int) env('YANDEX_SEARCH_API_TIMEOUT', 30),
        'max_phrases_per_run' => (int) env('YANDEX_SEARCH_API_MAX_PHRASES', 200),
        // Яндекс: webSearchRequestsPerSecond = 1 на ключ; запас, чтобы два запроса не попали в одну секунду.
        'min_interval_ms' => (int) env('YANDEX_SEARCH_API_MIN_INTERVAL_MS', 1500),
        // Отдельная квота GET operations/{id}; по умолчанию тот же интервал, что у поиска.
        'operations_min_interval_ms' => (int) env('YANDEX_SEARCH_API_OPERATIONS_MIN_INTERVAL_MS', 1500),
        // Пауза перед повтором той же фразы после HTTP 429, если нет Retry-After.
        'retry_backoff_ms' => (int) env('YANDEX_SEARCH_API_RETRY_BACKOFF_MS', 3000),
        // Сколько секунд ждать общий замок паузы; 0 - сразу ошибка, если занят.
        'lock_wait_seconds' => (int) env('YANDEX_SEARCH_API_LOCK_WAIT_SECONDS', 10),
        // Бюджет съёма одного проекта (сек). Запас до таймаута job 600 с.
        'collect_time_budget_seconds' => (int) env('YANDEX_SEARCH_API_COLLECT_TIME_BUDGET_SECONDS', 540),
        // Минимальное ожидание отложенного заказа (док Яндекса: 5 минут).
        'deferred_min_wait_seconds' => (int) env('YANDEX_SEARCH_API_DEFERRED_MIN_WAIT_SECONDS', 300),
        // Хранение результата отложенного заказа (док Яндекса: 12 часов).
        'deferred_result_ttl_hours' => (int) env('YANDEX_SEARCH_API_DEFERRED_RESULT_TTL_HOURS', 12),
        // Пауза перед повторным опросом операции.
        'deferred_poll_interval_seconds' => (int) env('YANDEX_SEARCH_API_DEFERRED_POLL_INTERVAL_SECONDS', 60),
        // Только для тестов: считать окно заказов всегда открытым.
        'deferred_order_window_force_open' => (bool) env('YANDEX_SEARCH_API_DEFERRED_WINDOW_FORCE_OPEN', false),
    ],

    'callibri' => [
        'api_url' => env('CALLIBRI_API_URL', 'https://api.callibri.ru/'),

        'test_email' => env('CALLIBRI_API_TEST_EMAIL'),
        'test_token' => env('CALLIBRI_API_TEST_TOKEN'),
        'test_site_id' => env('CALLIBRI_API_TEST_SITE_ID'),

        'retries' => 3,
        'timeout' => 15,
    ],

    'google_sheets' => [
        'service_account_json' => env('GOOGLE_SHEETS_SERVICE_ACCOUNT_JSON'),
    ],

    'yandex' => [
        'smartcaptcha' => [
            'enabled' => (bool) env('YANDEX_SMARTCAPTCHA_ENABLED', false),
            'client_key' => env('YANDEX_SMARTCAPTCHA_CLIENT_KEY'),
            'server_key' => env('YANDEX_SMARTCAPTCHA_SERVER_KEY'),
        ],
    ],

    /*
    | Общий секрет двери OAuth для стендов prN.test.casini.ru.
    | Нужен только на test и на стендах. На прод не задаём.
    */
    'oauth_bridge' => [
        'secret' => env('OAUTH_BRIDGE_SECRET'),
        'relay_host' => env('OAUTH_BRIDGE_RELAY_HOST', 'test.casini.ru'),
        'host_pattern' => env('OAUTH_BRIDGE_HOST_PATTERN', '/^pr[0-9]+\.test\.casini\.ru$/'),
        'allowed_callback_paths' => [
            '/yandex-direct/callback',
            '/yandex-metrika/callback',
        ],
    ],
];
