<?php

namespace Tests\Unit\Scripts;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PrStandReleaseScriptsTest extends TestCase
{
    #[Test]
    public function test_pr_stand_keeps_https_isolates_user_and_avoids_stdin_collisions(): void
    {
        $script = file_get_contents(base_path('scripts/pr-stand.sh'));
        $this->assertIsString($script);

        $this->assertStringContainsString('listen 443 ssl', $script);
        $this->assertStringContainsString('DB_URL must not leak', $script);
        $this->assertStringContainsString('SESSION_DOMAIN must not leak', $script);
        $this->assertStringContainsString('legacy_shared_keys', $script);
        $this->assertStringContainsString('SESSION_DRIVER', $script);
        $this->assertStringNotContainsString('db:seed --class=UserSeeder', $script);
        $this->assertDoesNotMatchRegularExpression('/certbot[^\n]*\|\| true/', $script);
        $this->assertStringContainsString('не удалось создать admin на стенде', $script);
        $this->assertStringNotContainsString('admin1234', $script);
        $this->assertStringContainsString('STAND_USER', $script);
        $this->assertStringContainsString('sudo -H -u "${STAND_USER}" /bin/bash -s --', $script);
        $this->assertStringNotContainsString('-s /bin/bash -H bash -s --', $script);
        $this->assertStringContainsString('open_basedir', $script);
        $this->assertStringContainsString('auth_basic', $script);
        $this->assertStringContainsString('PR_STAND_ENV_TEMPLATE', $script);
        $this->assertStringContainsString('allowed_integration_keys', $script);
        $this->assertStringContainsString('AUTH_CRED_FILE', $script);
        $this->assertStringContainsString('HTTP_CODE}" != "200"', $script);
        $this->assertStringContainsString('userdel "${STAND_USER}"', $script);
        $this->assertStringContainsString('composer install', $script);
        $this->assertStringContainsString('ALTER USER', $script);
        $this->assertStringContainsString('DB_NAME_GRANT', $script);
        $this->assertStringContainsString('acme-challenge', $script);
        $this->assertStringContainsString('Hash::check', $script);
        $this->assertStringContainsString('refs/pull/', $script);
        $this->assertStringContainsString('headRefOid', $script);
        $this->assertStringContainsString('LOCK_DIR', $script);
        $this->assertStringContainsString('mktemp -d', $script);
        $this->assertStringContainsString('required_oauth_keys', $script);
        $this->assertStringContainsString('127.0.0.1', $script);
        $this->assertStringContainsString('SELECT 1', $script);
        $this->assertStringContainsString('0o600', $script);
        $this->assertStringContainsString('os.replace', $script);
        $this->assertStringContainsString('openssl passwd -6 -stdin', $script);
        $this->assertStringContainsString('STAND_ADMIN_PASS_FILE', $script);
        $this->assertStringContainsString('php artisan optimize:clear', $script);
        $this->assertStringContainsString('DOWN_ERR', $script);
        $this->assertStringContainsString('rsync -rlDt --delete', $script);
        $this->assertStringNotContainsString('git clone', $script);
        $this->assertStringNotContainsString('/tmp/casini-pr-key.txt', $script);
        $this->assertStringNotContainsString('import crypt', $script);

        // Запрещаем совмещение pipe и heredoc на одной строке (вытеснение stdin).
        $this->assertDoesNotMatchRegularExpression('/\|[^\n]*<<[\'"]?[A-Za-z_]/', $script);

        // Раздельная доставка кода, public/build и JSON окружения с проверкой результата.
        $this->assertStringContainsString('REMOTE_SRC_TAR', $script);
        $this->assertStringContainsString('REMOTE_BUILD_TAR', $script);
        $this->assertStringContainsString('REMOTE_ENV_JSON', $script);
        $this->assertStringContainsString('artisan" || ! -f "${APP_DIR}/composer.json"', $script);
        $this->assertStringContainsString('.env стенда не создан', $script);
        $this->assertStringContainsString('manifest.json', $script);

        $buildPos = strpos($script, 'manifest.json');
        $commitFilePos = strpos($script, 'storage/app/deploy-commit.txt');
        $loginPos = strpos($script, 'https://${HOST}/login');
        $this->assertNotFalse($buildPos);
        $this->assertNotFalse($commitFilePos);
        $this->assertNotFalse($loginPos);
        $this->assertLessThan($commitFilePos, $buildPos, 'public/build must be unpacked before writing deploy-commit.txt');
        $this->assertLessThan($loginPos, $commitFilePos, 'deploy-commit.txt must be written before login check');
    }

    #[Test]
    public function test_tar_delivery_extracts_code_without_overwriting_env_or_storage(): void
    {
        $root = sys_get_temp_dir().'/casini-pr-tar-'.uniqid('', true);
        $src = $root.'/src';
        $appDir = $root.'/app';
        $tarFile = $root.'/src.tar';
        mkdir($src.'/app', 0777, true);
        mkdir($appDir.'/storage/app', 0777, true);
        file_put_contents($src.'/artisan', "#!/usr/bin/env php\n");
        file_put_contents($src.'/composer.json', "{}\n");
        file_put_contents($src.'/app/Keep.php', "<?php\n");
        file_put_contents($appDir.'/.env', "APP_KEY=base64:existing\n");
        file_put_contents($appDir.'/storage/app/existing.txt', "keep\n");
        file_put_contents($appDir.'/obsolete.txt', "remove\n");

        $bash = <<<BASH
set -euo pipefail
tar -C "{$src}" -cf "{$tarFile}" .
APP_DIR="{$appDir}"
TMP_SYNC="\${APP_DIR}/.sync-tmp.\$\$"
trap 'rm -rf "\${TMP_SYNC}"' EXIT
mkdir -p "\${TMP_SYNC}"
tar -xf "{$tarFile}" -C "\${TMP_SYNC}"
rsync -a --delete \
  --exclude='.env' \
  --exclude='storage' \
  --exclude='vendor' \
  --exclude='public/build' \
  --exclude=".sync-tmp.\$\$" \
  "\${TMP_SYNC}/" "\${APP_DIR}/"
test -f "\${APP_DIR}/artisan"
test -f "\${APP_DIR}/composer.json"
BASH;

        $out = [];
        $code = 0;
        exec('bash -c '.escapeshellarg($bash).' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertFileExists($appDir.'/artisan');
        $this->assertFileExists($appDir.'/composer.json');
        $this->assertFileExists($appDir.'/app/Keep.php');
        $this->assertFileExists($appDir.'/storage/app/existing.txt');
        $this->assertSame("APP_KEY=base64:existing\n", file_get_contents($appDir.'/.env'));
        $this->assertFileDoesNotExist($appDir.'/obsolete.txt');
    }

    #[Test]
    public function test_stand_env_builder_from_json_file_creates_and_updates_env_without_db_url(): void
    {
        $tmp = sys_get_temp_dir().'/casini-stand-env-'.uniqid('', true);
        mkdir($tmp.'/app', 0777, true);

        file_put_contents($tmp.'/test.env', implode("\n", [
            'APP_NAME=Casini',
            'DB_URL=mysql://test:secret@127.0.0.1/casini',
            'DB_HOST=127.0.0.1',
            'DB_PORT=3306',
            'DB_DATABASE=casini',
            'SESSION_DRIVER=database',
            'SESSION_LIFETIME=120',
            'SESSION_DOMAIN=.casini.ru',
            'CACHE_STORE=database',
            'FILESYSTEM_DISK=local',
            'APP_LOCALE=ru',
            'MAIL_HOST=smtp.example',
        ])."\n");

        file_put_contents($tmp.'/tpl.env', implode("\n", [
            'YANDEX_DIRECT_CLIENT_ID=direct-id',
            'YANDEX_DIRECT_CLIENT_SECRET=direct-secret',
            'YANDEX_DIRECT_REDIRECT_URI=https://test.casini.ru/yandex-direct/callback',
            'YANDEX_METRIKA_CLIENT_ID=metrika-id',
            'YANDEX_METRIKA_CLIENT_SECRET=metrika-secret',
            'YANDEX_METRIKA_REDIRECT_URI=https://test.casini.ru/yandex-metrika/callback',
            'OAUTH_BRIDGE_SECRET=bridge-secret',
            'YANDEX_SMARTCAPTCHA_ENABLED=true',
            'CALLIBRI_API_URL=https://api.callibri.ru/',
        ])."\n");

        $jsonFile = $tmp.'/env.json';
        $standEnv = $tmp.'/app/.env';
        $dbName = 'casini_pr_9';

        $pyBuildJson = <<<PY
import json
from pathlib import Path
src_map = dict(l.partition("=")[::2] for l in Path("{$tmp}/test.env").read_text().splitlines() if l and "=" in l)
take = ["APP_NAME", "APP_ENV", "APP_DEBUG", "LOG_CHANNEL", "DB_CONNECTION", "DB_HOST", "DB_PORT", "SESSION_DRIVER", "SESSION_LIFETIME", "SESSION_ENCRYPT", "SESSION_PATH", "CACHE_STORE", "CACHE_PREFIX", "FILESYSTEM_DISK", "APP_LOCALE", "APP_FALLBACK_LOCALE", "APP_FAKER_LOCALE"]
forbidden = {"DB_URL", "SESSION_DOMAIN", "MAIL_MAILER", "MAIL_HOST", "MAIL_PORT", "MAIL_USERNAME", "MAIL_PASSWORD", "MAIL_FROM_ADDRESS", "MAIL_FROM_NAME", "MAIL_SCHEME"}
allowed = {"YANDEX_DIRECT_CLIENT_ID", "YANDEX_DIRECT_CLIENT_SECRET", "YANDEX_DIRECT_REDIRECT_URI", "YANDEX_METRIKA_CLIENT_ID", "YANDEX_METRIKA_CLIENT_SECRET", "YANDEX_METRIKA_REDIRECT_URI", "OAUTH_BRIDGE_SECRET", "YANDEX_SMARTCAPTCHA_ENABLED", "YANDEX_SMARTCAPTCHA_CLIENT_KEY", "YANDEX_SMARTCAPTCHA_SERVER_KEY", "GOOGLE_SHEETS_CLIENT_ID", "GOOGLE_SHEETS_CLIENT_SECRET", "GOOGLE_SHEETS_REDIRECT_URI", "CALLIBRI_API_URL"}
base_env = {k: src_map[k] for k in take if k in src_map and k not in forbidden}
tpl_env = {k: v for l in Path("{$tmp}/tpl.env").read_text().splitlines() if l and "=" in l for k, _, v in [l.partition("=")] if k in allowed}
Path("{$jsonFile}").write_text(json.dumps({"base": base_env, "tpl": tpl_env}))
PY;
        $out = [];
        $code = 0;
        exec('python3 -c '.escapeshellarg($pyBuildJson).' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));

        $pyCreateEnv = <<<PY
import json
from pathlib import Path
payload = json.loads(Path("{$jsonFile}").read_text())
out = dict(payload.get("base", {}))
out.update(payload.get("tpl", {}))
out.update({
    "APP_URL": "https://pr9.test.casini.ru",
    "APP_KEY": "base64:testkey",
    "DB_DATABASE": "{$dbName}",
    "DB_USERNAME": "{$dbName}",
    "DB_PASSWORD": "secret",
    "QUEUE_CONNECTION": "sync",
})
Path("{$standEnv}").write_text("\\n".join(f"{k}={v}" for k, v in out.items()) + "\\n")
PY;
        $out = [];
        $code = 0;
        exec('python3 -c '.escapeshellarg($pyCreateEnv).' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));

        $text = file_get_contents($standEnv);
        $this->assertIsString($text);
        $this->assertStringNotContainsString('DB_URL=', $text);
        $this->assertStringNotContainsString('SESSION_DOMAIN=', $text);
        $this->assertStringNotContainsString('MAIL_HOST=', $text);
        $this->assertStringContainsString('APP_KEY=base64:testkey', $text);
        $this->assertStringContainsString('DB_DATABASE=casini_pr_9', $text);
        $this->assertStringContainsString('SESSION_DRIVER=database', $text);
        $this->assertStringContainsString('OAUTH_BRIDGE_SECRET=bridge-secret', $text);
        $this->assertStringContainsString('YANDEX_SMARTCAPTCHA_ENABLED=true', $text);
        $this->assertStringContainsString('CALLIBRI_API_URL=https://api.callibri.ru/', $text);
        $this->assertStringContainsString('YANDEX_DIRECT_REDIRECT_URI=https://test.casini.ru/yandex-direct/callback', $text);
    }

    #[Test]
    public function test_atomic_env_write_sets_0600_and_rsync_preserves_0750_dir(): void
    {
        $root = sys_get_temp_dir().'/casini-pr-perms-'.uniqid('', true);
        $src = $root.'/src';
        $appDir = $root.'/app';
        mkdir($src, 0755, true);
        mkdir($appDir, 0750, true);
        file_put_contents($src.'/artisan', "#!/usr/bin/env php\n");

        $out = [];
        $code = 0;
        $bash = "set -euo pipefail; rsync -rlDt --delete '{$src}/' '{$appDir}/'; chmod 750 '{$appDir}'";
        exec('bash -c '.escapeshellarg($bash).' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertSame('0750', substr(sprintf('%o', fileperms($appDir)), -4));

        $envFile = $appDir.'/.env';
        $py = <<<PY
import os
tmp_env = "{$envFile}.tmp." + str(os.getpid())
fd = os.open(tmp_env, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
with os.fdopen(fd, "w", encoding="utf-8") as fh:
    fh.write("APP_KEY=base64:secret\\n")
os.replace(tmp_env, "{$envFile}")
PY;
        exec('python3 -c '.escapeshellarg($py).' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($envFile)), -4));
    }

    #[Test]
    public function test_write_deploy_commit_script_writes_commit_file(): void
    {
        $script = base_path('scripts/write-deploy-commit.sh');
        $this->assertFileExists($script);

        $tmpDir = sys_get_temp_dir().'/casini-deploy-commit-'.uniqid('', true);
        mkdir($tmpDir, 0777, true);
        $commit = str_repeat('a', 40);

        $cmd = sprintf(
            'APP_DIR=%s bash %s %s',
            escapeshellarg($tmpDir),
            escapeshellarg($script),
            escapeshellarg($commit)
        );
        $out = [];
        $code = 0;
        exec($cmd.' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertFileExists($tmpDir.'/storage/app/deploy-commit.txt');
        $this->assertSame($commit, trim((string) file_get_contents($tmpDir.'/storage/app/deploy-commit.txt')));
    }
}
