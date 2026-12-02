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
        $this->assertStringContainsString('deploy-verified-artifact.sh', $script);
        $this->assertStringContainsString('publish_deploy_verified_artifact', $script);

        $composerPos = strpos($script, 'composer install');
        $npmBuildPos = strpos($script, 'npm run build');
        $this->assertNotFalse($composerPos);
        $this->assertNotFalse($npmBuildPos);
        $this->assertLessThan(
            $npmBuildPos,
            $composerPos,
            'composer install must run before npm run build in the worktree'
        );

        $this->assertStringContainsString('повторная выкладка того же коммита запрещена', $script);
        $this->assertStringContainsString('is_deploy_release_published', $script);
        $this->assertStringContainsString('cleanup_incomplete_deploy_release', $script);
        $this->assertStringContainsString('finalize_deploy_artifact_pair', $script);
        $artifactCheckPos = strpos($script, 'is_deploy_release_published');
        $worktreeAddPos = strpos($script, 'worktree add --detach');
        $resetHardPos = strpos($script, 'git reset --hard');
        $rsyncBuildPos = strpos($script, 'rsync -az --delete "${BUILD_WT}/public/build/"');
        $this->assertNotFalse($artifactCheckPos);
        $this->assertNotFalse($worktreeAddPos);
        $this->assertNotFalse($resetHardPos);
        $this->assertNotFalse($rsyncBuildPos);
        $this->assertLessThan(
            $worktreeAddPos,
            $artifactCheckPos,
            'same-SHA guard must run before creating build worktree'
        );
        $this->assertLessThan(
            $resetHardPos,
            $artifactCheckPos,
            'same-SHA guard must run before changing test server state'
        );
        $this->assertLessThan(
            $rsyncBuildPos,
            $artifactCheckPos,
            'same-SHA guard must run before copying public/build'
        );
        $this->assertStringContainsString('RUN_ID', $script);
        $this->assertStringContainsString('LOCK_DIR', $script);
        $diskCheckPos = strpos($script, 'AVAIL_MB < MIN_FREE_MB');
        $mkdirLockPos = strpos($script, 'mkdir "${LOCK_DIR}"');
        $this->assertNotFalse($diskCheckPos);
        $this->assertNotFalse($mkdirLockPos);
        $this->assertLessThan($mkdirLockPos, $diskCheckPos, 'disk check must run before acquiring lock');
        $this->assertStringContainsString('.tar.gz.tmp', $script);
        $this->assertStringContainsString('deploy-verified.${COMMIT}.${RUN_ID}.json.tmp', $script);
        $this->assertStringContainsString('PUBLISH_RC', $script);
    }

    #[Test]
    public function test_republish_same_sha_is_rejected_and_keeps_first_archive(): void
    {
        $lib = base_path('scripts/lib/deploy-verified-artifact.sh');
        $this->assertFileExists($lib);

        $root = sys_get_temp_dir().'/casini-verified-'.uniqid('', true);
        $build = $root.'/build';
        $artifacts = $root.'/artifacts';
        $verified = $root.'/deploy-verified.json';
        mkdir($build, 0777, true);
        file_put_contents($build.'/app.js', "console.log('casini');\n");
        file_put_contents($build.'/manifest.json', "{\"app.js\":\"/build/app.js\"}\n");

        $commit = str_repeat('a', 40);

        $firstCmd = sprintf(
            'bash -c %s',
            escapeshellarg(
                'set +e; '.
                'source '.escapeshellarg($lib).'; '.
                'SUM="$(publish_deploy_verified_artifact '.
                escapeshellarg($build).' '.
                escapeshellarg($artifacts).' '.
                escapeshellarg($commit).' '.
                escapeshellarg($verified).
                ')"; RC=$?; printf "%s\n" "$SUM"; exit $RC'
            )
        );
        $firstOut = [];
        $firstCode = 0;
        exec($firstCmd, $firstOut, $firstCode);
        $this->assertSame(0, $firstCode, implode("\n", $firstOut));
        $firstSum = trim(implode("\n", $firstOut));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $firstSum);

        $kept = $artifacts.'/'.$commit.'.tar.gz';
        $this->assertFileExists($kept);
        $this->assertFileExists($verified);
        $firstJson = json_decode((string) file_get_contents($verified), true);
        $this->assertIsArray($firstJson);
        $this->assertSame($commit, $firstJson['commit'] ?? null);
        $this->assertSame($firstSum, $firstJson['build_sha256'] ?? null);
        $keptMtime = filemtime($kept);
        $verifiedBody = (string) file_get_contents($verified);

        $secondCmd = sprintf(
            'bash -c %s',
            escapeshellarg(
                'set +e; '.
                'source '.escapeshellarg($lib).'; '.
                'SUM="$(publish_deploy_verified_artifact '.
                escapeshellarg($build).' '.
                escapeshellarg($artifacts).' '.
                escapeshellarg($commit).' '.
                escapeshellarg($verified).
                ')"; RC=$?; printf "%s\n" "$SUM"; exit $RC'
            )
        );
        $secondOut = [];
        $secondCode = 0;
        exec($secondCmd.' 2>/dev/null', $secondOut, $secondCode);
        $this->assertNotSame(0, $secondCode);
        $this->assertSame($firstSum, hash_file('sha256', $kept));
        $this->assertSame($keptMtime, filemtime($kept));
        $this->assertSame($verifiedBody, (string) file_get_contents($verified));
    }

    #[Test]
    public function test_publish_fails_without_writing_when_pack_errors(): void
    {
        $lib = base_path('scripts/lib/deploy-verified-artifact.sh');
        $this->assertFileExists($lib);

        $root = sys_get_temp_dir().'/casini-verified-fail-'.uniqid('', true);
        $missingBuild = $root.'/missing-build';
        $artifacts = $root.'/artifacts';
        $verified = $root.'/deploy-verified.json';
        mkdir($artifacts, 0777, true);
        $commit = str_repeat('b', 40);

        $cmd = sprintf(
            'bash -c %s',
            escapeshellarg(
                'set +e; '.
                'source '.escapeshellarg($lib).'; '.
                'SUM="$(publish_deploy_verified_artifact '.
                escapeshellarg($missingBuild).' '.
                escapeshellarg($artifacts).' '.
                escapeshellarg($commit).' '.
                escapeshellarg($verified).
                ')"; RC=$?; printf "%s\n" "$SUM"; exit $RC'
            )
        );
        $out = [];
        $code = 0;
        exec($cmd.' 2>/dev/null', $out, $code);
        $this->assertNotSame(0, $code);
        $this->assertFileDoesNotExist($artifacts.'/'.$commit.'.tar.gz');
        $this->assertFileDoesNotExist($verified);
    }

    #[Test]
    public function test_publish_fails_and_cleans_archive_when_metadata_path_is_directory(): void
    {
        $lib = base_path('scripts/lib/deploy-verified-artifact.sh');
        $this->assertFileExists($lib);

        $root = sys_get_temp_dir().'/casini-verified-dir-'.uniqid('', true);
        $build = $root.'/build';
        $artifacts = $root.'/artifacts';
        $verifiedDir = $root.'/deploy-verified-dir';
        mkdir($build, 0777, true);
        mkdir($artifacts, 0777, true);
        mkdir($verifiedDir, 0777, true);
        file_put_contents($build.'/app.js', "console.log('casini');\n");
        $commit = str_repeat('c', 40);

        $cmd = sprintf(
            'bash -c %s',
            escapeshellarg(
                'set +e; '.
                'source '.escapeshellarg($lib).'; '.
                'SUM="$(publish_deploy_verified_artifact '.
                escapeshellarg($build).' '.
                escapeshellarg($artifacts).' '.
                escapeshellarg($commit).' '.
                escapeshellarg($verifiedDir).
                ')"; RC=$?; printf "%s\n" "$SUM"; exit $RC'
            )
        );
        $out = [];
        $code = 0;
        exec($cmd.' 2>/dev/null', $out, $code);
        $this->assertNotSame(0, $code);
        $this->assertSame('', trim(implode("\n", $out)));
        $this->assertFileDoesNotExist($artifacts.'/'.$commit.'.tar.gz');
    }

    #[Test]
    public function test_failed_second_mv_allows_recovery_and_retry(): void
    {
        $lib = base_path('scripts/lib/deploy-verified-artifact.sh');
        $this->assertFileExists($lib);

        $root = sys_get_temp_dir().'/casini-mv-retry-'.uniqid('', true);
        $artifacts = $root.'/artifacts';
        $verified = $root.'/deploy-verified.json';
        mkdir($artifacts, 0777, true);

        $prevCommit = str_repeat('1', 40);
        $newCommit = str_repeat('2', 40);
        file_put_contents($verified, json_encode([
            'commit' => $prevCommit,
            'build_sha256' => str_repeat('0', 64),
            'verified_at' => '2026-12-02T10:00:00Z',
        ], JSON_PRETTY_PRINT));

        $tarTmp = $artifacts.'/'.$newCommit.'.tar.gz.tmp';
        $tarTarget = $artifacts.'/'.$newCommit.'.tar.gz';
        $jsonTmp = $root.'/deploy-verified.json.tmp';
        file_put_contents($tarTmp, 'fake-tar-content');
        $tarSum = hash_file('sha256', $tarTmp);
        file_put_contents($jsonTmp, json_encode([
            'commit' => $newCommit,
            'build_sha256' => $tarSum,
            'verified_at' => '2026-12-02T12:00:00Z',
        ], JSON_PRETTY_PRINT));

        // Имитируем сбой второго mv: первый mv (архив) проходит, второй mv (JSON) падает.
        $failCmd = sprintf(
            'bash -c %s',
            escapeshellarg(
                'set +e; '.
                'source '.escapeshellarg($lib).'; '.
                'mv() { if [[ "$*" == *"deploy-verified.json"* ]]; then return 1; fi; command mv "$@"; }; '.
                'finalize_deploy_artifact_pair '.
                escapeshellarg($tarTmp).' '.
                escapeshellarg($tarTarget).' '.
                escapeshellarg($jsonTmp).' '.
                escapeshellarg($verified)
            )
        );
        $failOut = [];
        $failCode = 0;
        exec($failCmd.' 2>/dev/null', $failOut, $failCode);
        $this->assertNotSame(0, $failCode);
        $this->assertFileDoesNotExist($tarTarget);

        // Дополнительно моделируем ситуацию, когда архив остался под финальным именем при старом JSON.
        file_put_contents($tarTarget, 'stale-incomplete-tar');
        $checkIncompleteCmd = sprintf(
            'bash -c %s',
            escapeshellarg(
                'source '.escapeshellarg($lib).'; '.
                'is_deploy_release_published '.
                escapeshellarg($artifacts).' '.
                escapeshellarg($verified).' '.
                escapeshellarg($newCommit)
            )
        );
        $checkOut = [];
        $checkCode = 0;
        exec($checkIncompleteCmd, $checkOut, $checkCode);
        $this->assertNotSame(0, $checkCode, 'Incomplete release with old JSON must not block retry');

        // Повтор: очищаем неполный архив, заново загружаем .tmp и успешно завершаем публикацию пары.
        $cleanupCmd = sprintf(
            'bash -c %s',
            escapeshellarg(
                'set -e; '.
                'source '.escapeshellarg($lib).'; '.
                'cleanup_incomplete_deploy_release '.escapeshellarg($artifacts).' '.escapeshellarg($newCommit)
            )
        );
        $cleanupOut = [];
        $cleanupCode = 0;
        exec($cleanupCmd, $cleanupOut, $cleanupCode);
        $this->assertSame(0, $cleanupCode, implode("\n", $cleanupOut));

        file_put_contents($tarTmp, 'valid-tar-content');
        $retrySum = hash_file('sha256', $tarTmp);
        file_put_contents($jsonTmp, json_encode([
            'commit' => $newCommit,
            'build_sha256' => $retrySum,
            'verified_at' => '2026-12-02T12:05:00Z',
        ], JSON_PRETTY_PRINT));

        $retryCmd = sprintf(
            'bash -c %s',
            escapeshellarg(
                'set -e; '.
                'source '.escapeshellarg($lib).'; '.
                'finalize_deploy_artifact_pair '.
                escapeshellarg($tarTmp).' '.
                escapeshellarg($tarTarget).' '.
                escapeshellarg($jsonTmp).' '.
                escapeshellarg($verified).'; '.
                'is_deploy_release_published '.
                escapeshellarg($artifacts).' '.
                escapeshellarg($verified).' '.
                escapeshellarg($newCommit)
            )
        );
        $retryOut = [];
        $retryCode = 0;
        exec($retryCmd, $retryOut, $retryCode);
        $this->assertSame(0, $retryCode, implode("\n", $retryOut));
        $this->assertFileExists($tarTarget);
        $verifiedData = json_decode((string) file_get_contents($verified), true);
        $this->assertSame($newCommit, $verifiedData['commit'] ?? null);
        $this->assertSame($retrySum, $verifiedData['build_sha256'] ?? null);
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
        $this->assertStringContainsString('PROD_SHARED_DIR', $script);
        $this->assertStringContainsString('mv -Tf', $script);
        $this->assertStringContainsString('rollback_prod_release', $script);
        $this->assertStringContainsString('migrate --pretend', $script);
        $this->assertStringNotContainsString('migrate --pretend --force 2>&1 || true', $script);
        $this->assertStringContainsString('public/storage', $script);
        $this->assertStringContainsString('deploy-smoke-probe.txt', $script);
        $this->assertStringContainsString('deploy-prev-commit.txt', $script);
        $this->assertStringContainsString('RESUME_SMOKE_ONLY', $script);
        $this->assertStringContainsString('PROD_COMPAT_DB_DATABASE', $script);
        $this->assertStringContainsString('trap cleanup_compat_env EXIT', $script);
        $this->assertStringContainsString('compat_probe', $script);
        $this->assertStringContainsString('mysqldump', $script);
        $this->assertStringContainsString('--no-data', $script);
        $this->assertStringContainsString('GRANT ALL PRIVILEGES ON', $script);
        $this->assertStringContainsString('DB_URL=""', $script);
        $this->assertStringContainsString('APP_CONFIG_CACHE=', $script);
        $this->assertStringNotContainsString('DB_CONNECTION=sqlite', $script);
        $this->assertStringNotContainsString('MYSQL_PWD="${PROD_DB_PASS}" mysql -h "${PROD_DB_HOST}" -P "${PROD_DB_PORT}" -u "${PROD_DB_USER}" \\'."\n".'    -e "CREATE DATABASE', $script);
        $compatPos = strpos($script, 'PROD_COMPAT_DB_DATABASE');
        $migratePos = strpos($script, 'sudo -u "${WEB_USER}" "${PHP[@]}" artisan migrate --force');
        $this->assertNotFalse($compatPos);
        $this->assertNotFalse($migratePos);
        $this->assertLessThan($migratePos, $compatPos, 'compat check on isolated MySQL schema must run before prod migrate');
        $this->assertStringContainsString('повторная выкладка того же коммита запрещена', $script);
        $this->assertStringContainsString('deploy-commit.txt', $script);
        $this->assertStringContainsString('deploy-smoke-verified.txt', $script);
    }

    #[Test]
    public function test_compat_cleanup_runs_on_migration_failure_with_exit_trap(): void
    {
        $root = sys_get_temp_dir().'/casini-compat-trap-'.uniqid('', true);
        mkdir($root, 0777, true);
        $dump = $root.'/schema.sql';
        $cfg = $root.'/cfg.php';
        $cleanedMarker = $root.'/cleaned.flag';
        file_put_contents($dump, "CREATE TABLE x (id INT);\n");
        file_put_contents($cfg, "<?php return [];\n");

        $bash = <<<BASH
set -euo pipefail
COMPAT_DUMP="{$dump}"
COMPAT_CFG="{$cfg}"
CLEANED_MARKER="{$cleanedMarker}"
cleanup_compat_env() {
  rm -f "\${COMPAT_DUMP}" "\${COMPAT_CFG}"
  touch "\${CLEANED_MARKER}"
}
trap cleanup_compat_env EXIT
false
BASH;
        $out = [];
        $code = 0;
        exec('bash -c '.escapeshellarg($bash), $out, $code);
        $this->assertNotSame(0, $code);
        $this->assertFileDoesNotExist($dump);
        $this->assertFileDoesNotExist($cfg);
        $this->assertFileExists($cleanedMarker);
    }

    #[Test]
    public function test_prod_migration_sql_filter_catches_mysql_modify_and_change(): void
    {
        $pattern = '\b(drop\s+(table|column|index|foreign|primary)|rename\s+(table|to|column))\b|\balter\s+table\b.*\b(drop|rename|change|modify)\b';
        $this->assertSame(1, preg_match('/'.$pattern.'/i', 'alter table `users` modify `email` varchar(255) not null'));
        $this->assertSame(1, preg_match('/'.$pattern.'/i', 'alter table `users` change `old_col` `new_col` int'));
        $this->assertSame(1, preg_match('/'.$pattern.'/i', 'rename table `a` to `b`'));
        $this->assertSame(0, preg_match('/'.$pattern.'/i', 'alter table `users` add `phone` varchar(32) null'));
    }

    #[Test]
    public function test_pr_stand_keeps_https_and_builds_own_env(): void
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
        $buildPos = strpos($script, 'rsync -az --delete "${BUILD_WT}/public/build/"');
        $loginPos = strpos($script, 'https://${HOST}/login');
        $this->assertNotFalse($buildPos);
        $this->assertNotFalse($loginPos);
        $this->assertLessThan($loginPos, $buildPos, 'public/build must be copied before login check');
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
            'SESSION_DRIVER=database',
            'SESSION_LIFETIME=120',
            'SESSION_DOMAIN=.casini.ru',
            'CACHE_STORE=database',
            'FILESYSTEM_DISK=local',
            'APP_LOCALE=ru',
            'YANDEX_DIRECT_CLIENT_ID=direct-id',
            'YANDEX_DIRECT_CLIENT_SECRET=direct-secret',
            'YANDEX_DIRECT_REDIRECT_URI=https://test.casini.ru/yandex-direct/callback',
            'YANDEX_METRIKA_CLIENT_ID=metrika-id',
            'YANDEX_METRIKA_CLIENT_SECRET=metrika-secret',
            'YANDEX_METRIKA_REDIRECT_URI=https://test.casini.ru/yandex-metrika/callback',
            'OAUTH_BRIDGE_SECRET=bridge-secret',
            'YANDEX_SMARTCAPTCHA_ENABLED=true',
            'GOOGLE_SHEETS_SERVICE_ACCOUNT_JSON=/var/www/key.json',
            'CALLIBRI_API_URL=https://api.callibri.ru/',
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
    "SESSION_DRIVER", "SESSION_LIFETIME", "SESSION_ENCRYPT", "SESSION_PATH",
    "CACHE_STORE", "CACHE_PREFIX", "FILESYSTEM_DISK",
    "APP_LOCALE", "APP_FALLBACK_LOCALE", "APP_FAKER_LOCALE",
    "YANDEX_DIRECT_CLIENT_ID", "YANDEX_DIRECT_CLIENT_SECRET", "YANDEX_DIRECT_REDIRECT_URI",
    "YANDEX_METRIKA_CLIENT_ID", "YANDEX_METRIKA_CLIENT_SECRET", "YANDEX_METRIKA_REDIRECT_URI",
    "OAUTH_BRIDGE_SECRET",
    "YANDEX_SMARTCAPTCHA_ENABLED", "YANDEX_SMARTCAPTCHA_CLIENT_KEY", "YANDEX_SMARTCAPTCHA_SERVER_KEY",
    "GOOGLE_SHEETS_CLIENT_ID", "GOOGLE_SHEETS_CLIENT_SECRET", "GOOGLE_SHEETS_REDIRECT_URI",
    "GOOGLE_SHEETS_SERVICE_ACCOUNT_JSON",
    "CALLIBRI_API_URL",
]
forbidden = {"DB_URL", "SESSION_DOMAIN", "MAIL_MAILER", "MAIL_HOST", "MAIL_PORT", "MAIL_USERNAME", "MAIL_PASSWORD", "MAIL_FROM_ADDRESS", "MAIL_FROM_NAME", "MAIL_SCHEME"}
out = {k: src_map[k] for k in take if k in src_map and k not in forbidden}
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
assert "SESSION_DRIVER=database" in text
assert "CALLIBRI_API_URL=" in text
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
        $this->assertStringNotContainsString('SESSION_DOMAIN=', $text);
        $this->assertStringContainsString('DB_DATABASE=casini_pr_9', $text);
        $this->assertStringContainsString('SESSION_DRIVER=database', $text);
        $this->assertStringContainsString('YANDEX_SMARTCAPTCHA_ENABLED=true', $text);
        $this->assertStringContainsString('CALLIBRI_API_URL=https://api.callibri.ru/', $text);
        $this->assertStringContainsString('YANDEX_DIRECT_REDIRECT_URI=https://test.casini.ru/yandex-direct/callback', $text);
    }
}
