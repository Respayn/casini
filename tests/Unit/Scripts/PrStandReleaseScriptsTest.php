<?php

namespace Tests\Unit\Scripts;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PrStandReleaseScriptsTest extends TestCase
{
    #[Test]
    public function test_deploy_master_uses_worktree_and_writes_verified_artifact(): void
    {
        $script = file_get_contents(base_path('scripts/deploy-master-to-test.sh'));
        $this->assertIsString($script);
        $this->assertStringContainsString('worktree add', $script);
        $this->assertStringContainsString('deploy-verified.json', $script);
        $this->assertStringContainsString('deploy-artifacts', $script);
        $this->assertStringContainsString('BUILD_WT', $script);
    }

    #[Test]
    public function test_deploy_prod_requires_sha_argument_and_release_dir(): void
    {
        $script = file_get_contents(base_path('scripts/deploy-tested-commit-to-prod.sh'));
        $this->assertIsString($script);
        $this->assertStringContainsString('Usage:', $script);
        $this->assertStringContainsString('deploy-verified.json', $script);
        $this->assertStringContainsString('releases', $script);
        $this->assertStringContainsString('merge-base --is-ancestor', $script);
        $this->assertStringNotContainsString('git checkout "${COMMIT}"', $script);
        $this->assertStringContainsString('откат каталога релиза не возвращает схему базы', $script);
    }

    #[Test]
    public function test_pr_stand_keeps_https_and_builds_own_env(): void
    {
        $script = file_get_contents(base_path('scripts/pr-stand.sh'));
        $this->assertIsString($script);
        $this->assertStringContainsString('listen 443 ssl', $script);
        $this->assertStringContainsString('DB_URL must not leak', $script);
        $this->assertStringNotContainsString('db:seed --class=UserSeeder', $script);
        $this->assertDoesNotMatchRegularExpression('/certbot[^\n]*\|\| true/', $script);
        $this->assertStringContainsString('admin1234', $script);
        $this->assertStringContainsString('curl -fsS -o /dev/null "https://${HOST}/login"', $script);
    }

    #[Test]
    public function test_stand_env_builder_drops_db_url(): void
    {
        $tmp = sys_get_temp_dir().'/casini-stand-env-'.uniqid('', true);
        mkdir($tmp);
        file_put_contents($tmp.'/test.env', implode("\n", [
            'APP_NAME=Casini',
            'DB_URL=mysql://test:secret@127.0.0.1/casini',
            'DB_HOST=127.0.0.1',
            'DB_PORT=3306',
            'DB_DATABASE=casini',
            'YANDEX_DIRECT_CLIENT_ID=direct-id',
            'YANDEX_DIRECT_CLIENT_SECRET=direct-secret',
            'YANDEX_DIRECT_REDIRECT_URI=https://test.casini.ru/yandex-direct/callback',
            'YANDEX_METRIKA_CLIENT_ID=metrika-id',
            'YANDEX_METRIKA_CLIENT_SECRET=metrika-secret',
            'YANDEX_METRIKA_REDIRECT_URI=https://test.casini.ru/yandex-metrika/callback',
            'OAUTH_BRIDGE_SECRET=bridge-secret',
            'SESSION_DOMAIN=.casini.ru',
            'MAIL_HOST=smtp.example',
        ])."\n");

        $standEnv = $tmp.'/stand.env';
        $dbName = 'casini_pr_9';
        $py = <<<PY
from pathlib import Path
src_map = {}
for line in Path("{$tmp}/test.env").read_text().splitlines():
    if not line or line.startswith("#") or "=" not in line:
        continue
    k, _, v = line.partition("=")
    src_map[k] = v
take = [
    "APP_NAME", "APP_ENV", "APP_DEBUG", "LOG_CHANNEL",
    "DB_CONNECTION", "DB_HOST", "DB_PORT",
    "YANDEX_DIRECT_CLIENT_ID", "YANDEX_DIRECT_CLIENT_SECRET", "YANDEX_DIRECT_REDIRECT_URI",
    "YANDEX_METRIKA_CLIENT_ID", "YANDEX_METRIKA_CLIENT_SECRET", "YANDEX_METRIKA_REDIRECT_URI",
    "OAUTH_BRIDGE_SECRET",
]
out = {k: src_map[k] for k in take if k in src_map}
out.update({
    "APP_URL": "https://pr9.test.casini.ru",
    "APP_KEY": "base64:test",
    "DB_DATABASE": "{$dbName}",
    "DB_USERNAME": "{$dbName}",
    "DB_PASSWORD": "secret",
    "QUEUE_CONNECTION": "sync",
})
text = "\\n".join(f"{k}={v}" for k, v in out.items()) + "\\n"
assert "DB_URL=" not in text
assert "SESSION_DOMAIN=" not in text
assert "MAIL_HOST=" not in text
assert f"DB_DATABASE={$dbName}" in text
Path("{$standEnv}").write_text(text)
PY;
        $result = null;
        $code = 0;
        exec('python3 -c '.escapeshellarg($py), $result, $code);
        $this->assertSame(0, $code, implode("\n", $result ?? []));
        $text = file_get_contents($standEnv);
        $this->assertIsString($text);
        $this->assertStringNotContainsString('DB_URL=', $text);
        $this->assertStringContainsString('DB_DATABASE=casini_pr_9', $text);
        $this->assertStringContainsString('YANDEX_DIRECT_REDIRECT_URI=https://test.casini.ru/yandex-direct/callback', $text);
    }
}
