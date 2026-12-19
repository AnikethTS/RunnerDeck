<?php

declare(strict_types=1);

namespace Tests\Unit\Configuration;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SettingsTest extends TestCase
{
    private string $settingsFile;

    protected function setUp(): void
    {
        $this->settingsFile = sys_get_temp_dir() . '/runnerdeck-settings-test-' . uniqid() . '/settings.json';
        putenv('RUNNERDECK_SETTINGS_FILE=' . $this->settingsFile);
    }

    protected function tearDown(): void
    {
        putenv('RUNNERDECK_SETTINGS_FILE');
        putenv('RUNNERDECK_SCOPE');
        putenv('RUNNERDECK_ORG');
        putenv('RUNNERDECK_REPO');
        putenv('RUNNERDECK_LABEL');
        putenv('RUNNERDECK_EXTRA_LABELS');
        putenv('RUNNERDECK_CHECK_UPDATES');
        putenv('RUNNERDECK_POOL_CAP');
        putenv('RUNNERDECK_IDLE_STOP_MINUTES');
        putenv('RUNNERDECK_AUTO_CLEAR_WORK');
        putenv('RUNNERDECK_QUEUE_WAIT_MINUTES');
        putenv('RUNNERDECK_LONG_JOB_MINUTES');
        putenv('RUNNERDECK_MIN_FREE_DISK_GIB');
        putenv('RUNNERDECK_MIN_FREE_RAM_MIB');
        putenv('RUNNERDECK_GITHUB_APP_ID');
        putenv('RUNNERDECK_GITHUB_APP_INSTALLATION_ID');
        @unlink($this->settingsFile);
        @rmdir(dirname($this->settingsFile));
    }

    #[RunInSeparateProcess]
    public function testLoadReturnsEmptyArrayWhenFileMissing(): void
    {
        $this->assertSame([], \RunnerDeck\Configuration\Settings::load());
    }

    #[RunInSeparateProcess]
    public function testIsConfiguredFalseWhenUnset(): void
    {
        $this->assertFalse(\RunnerDeck\Configuration\Settings::isConfigured());
    }

    #[RunInSeparateProcess]
    public function testSaveThenLoadRoundTrips(): void
    {
        \RunnerDeck\Configuration\Settings::save([
            'RUNNERDECK_SCOPE' => 'repo',
            'RUNNERDECK_REPO' => 'AnikethTS/RunnerDeck',
            'RUNNERDECK_ORG' => '',
            'RUNNERDECK_LABEL' => 'my-label',
        ]);

        $loaded = \RunnerDeck\Configuration\Settings::load();

        $this->assertSame('repo', $loaded['RUNNERDECK_SCOPE']);
        $this->assertSame('AnikethTS/RunnerDeck', $loaded['RUNNERDECK_REPO']);
        $this->assertSame('my-label', $loaded['RUNNERDECK_LABEL']);
        $this->assertArrayNotHasKey('RUNNERDECK_ORG', $loaded, 'empty values should be dropped, not saved as blanks');
        $this->assertSame(0600, fileperms($this->settingsFile) & 0777);
    }

    #[RunInSeparateProcess]
    public function testIsConfiguredTrueAfterSavingOrgScope(): void
    {
        \RunnerDeck\Configuration\Settings::save(['RUNNERDECK_SCOPE' => 'org', 'RUNNERDECK_ORG' => 'my-org']);
        $this->assertTrue(\RunnerDeck\Configuration\Settings::isConfigured());
    }

    #[RunInSeparateProcess]
    public function testIsConfiguredFalseWhenRepoScopeMissingRepo(): void
    {
        \RunnerDeck\Configuration\Settings::save(['RUNNERDECK_SCOPE' => 'repo']);
        $this->assertFalse(\RunnerDeck\Configuration\Settings::isConfigured());
    }

    #[RunInSeparateProcess]
    public function testApplyToEnvDoesNotOverrideRealEnvVar(): void
    {
        \RunnerDeck\Configuration\Settings::save([
            'RUNNERDECK_SCOPE' => 'org',
            'RUNNERDECK_ORG' => 'from-settings-file',
        ]);
        putenv('RUNNERDECK_ORG=from-real-env');

        \RunnerDeck\Configuration\Settings::applyToEnv();

        $this->assertSame('from-real-env', getenv('RUNNERDECK_ORG'));
    }

    #[RunInSeparateProcess]
    public function testApplyToEnvSetsUnsetKeysFromSavedSettings(): void
    {
        \RunnerDeck\Configuration\Settings::save(['RUNNERDECK_SCOPE' => 'repo', 'RUNNERDECK_REPO' => 'owner/repo']);

        \RunnerDeck\Configuration\Settings::applyToEnv();

        $this->assertSame('repo', getenv('RUNNERDECK_SCOPE'));
        $this->assertSame('owner/repo', getenv('RUNNERDECK_REPO'));
    }

    #[RunInSeparateProcess]
    public function testSaveThenLoadRoundTripsCheckUpdates(): void
    {
        \RunnerDeck\Configuration\Settings::save([
            'RUNNERDECK_SCOPE' => 'org',
            'RUNNERDECK_ORG' => 'my-org',
            'RUNNERDECK_CHECK_UPDATES' => '1',
        ]);

        $loaded = \RunnerDeck\Configuration\Settings::load();

        $this->assertSame('1', $loaded['RUNNERDECK_CHECK_UPDATES']);
    }

    #[RunInSeparateProcess]
    public function testSaveSettingsActionLogsWithoutWebhookUrl(): void
    {
        $result = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'crash_webhook_url' => 'https://example.com/secret-hook',
            'auto_restart' => '1',
        ]);
        $this->assertTrue($result['ok']);

        $raw = (string) file_get_contents(dirname($this->settingsFile) . '/runnerdeck.log');
        $this->assertStringContainsString('settings.save', $raw);
        $this->assertStringContainsString('webhook=set', $raw);
        $this->assertStringNotContainsString('secret-hook', $raw);
        $this->assertStringNotContainsString('https://example.com', $raw);
    }

    #[RunInSeparateProcess]
    public function testSaveSettingsActionStoresTheWebhookSecretFromTheForm(): void
    {
        $result = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'crash_webhook_secret' => 'hook-secret',
        ]);
        $this->assertTrue($result['ok']);
        $loaded = \RunnerDeck\Configuration\Settings::load();
        $this->assertSame('hook-secret', $loaded['RUNNERDECK_CRASH_WEBHOOK_SECRET']);
        putenv('RUNNERDECK_CRASH_WEBHOOK_SECRET');
    }

    #[RunInSeparateProcess]
    public function testSaveSettingsActionRejectsInvalidExtraLabels(): void
    {
        $result = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'extra_labels' => 'not a label',
        ]);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('extra labels', $result['message']);
    }

    #[RunInSeparateProcess]
    public function testSaveSettingsActionStoresNormalizedExtraLabels(): void
    {
        $result = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'extra_labels' => 'gpu, linux,gpu',
        ]);
        $this->assertTrue($result['ok']);
        $loaded = \RunnerDeck\Configuration\Settings::load();
        $this->assertSame('gpu,linux', $loaded['RUNNERDECK_EXTRA_LABELS']);
    }

    public function testSaveSettingsActionRejectsABadScheduleAndSmtpSetup(): void
    {
        $badSchedule = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'run_schedule' => 'whenever',
        ]);
        $this->assertFalse($badSchedule['ok']);
        $badPort = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'smtp_port' => '70000',
        ]);
        $this->assertFalse($badPort['ok']);
        $badTls = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'smtp_tls' => 'maybe',
        ]);
        $this->assertFalse($badTls['ok']);
        $plainAuth = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'smtp_user' => 'deck',
            'smtp_tls' => 'none',
        ]);
        $this->assertFalse($plainAuth['ok']);
        $badFrom = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'smtp_from' => 'not-an-address',
        ]);
        $this->assertFalse($badFrom['ok']);
        $saved = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'run_schedule' => 'mon-fri 09:00 18:00 UTC',
            'smtp_host' => 'smtp.example.test',
            'smtp_from' => 'deck@example.test',
            'smtp_to' => 'ops@example.test',
            'smtp_password' => 'secret-password',
        ]);
        $this->assertTrue($saved['ok'], $saved['message']);
        $kept = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'run_schedule' => 'mon-fri 09:00 18:00 UTC',
            'smtp_host' => 'smtp.example.test',
            'smtp_from' => 'deck@example.test',
            'smtp_to' => 'ops@example.test',
            'smtp_password' => '',
        ]);
        $this->assertTrue($kept['ok'], $kept['message']);
        $this->assertSame('secret-password', \RunnerDeck\Configuration\Settings::load()['RUNNERDECK_SMTP_PASSWORD']);
        $cleared = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'run_schedule' => 'mon-fri 09:00 18:00 UTC',
            'smtp_host' => 'smtp.example.test',
            'smtp_from' => 'deck@example.test',
            'smtp_to' => 'ops@example.test',
            'smtp_password' => 'secret-password',
            'smtp_password_clear' => '1',
        ]);
        $this->assertTrue($cleared['ok'], $cleared['message']);
        $this->assertArrayNotHasKey('RUNNERDECK_SMTP_PASSWORD', \RunnerDeck\Configuration\Settings::load());
    }

    #[RunInSeparateProcess]
    public function testSaveSettingsActionStoresPoolCapAndIdleStop(): void
    {
        $result = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'pool_cap' => '4',
            'idle_stop_minutes' => '10',
            'queue_wait_minutes' => '15',
            'long_job_minutes' => '90',
            'auto_clear_work' => '1',
            'syslog' => '1',
            'slot_cpu_percent' => '50',
            'slot_memory_max_mib' => '1024',
            'github_app_id' => '99',
            'github_app_installation_id' => '1001',
            'bundle_snapshot' => '1',
            'bundle_snapshot_secrets' => '1',
            'log_retention_days' => '14',
            'agent_sha' => str_repeat('AB', 32),
        ]);
        $this->assertTrue($result['ok']);
        $loaded = \RunnerDeck\Configuration\Settings::load();
        $this->assertSame('4', $loaded['RUNNERDECK_POOL_CAP']);
        $this->assertSame('10', $loaded['RUNNERDECK_IDLE_STOP_MINUTES']);
        $this->assertSame('15', $loaded['RUNNERDECK_QUEUE_WAIT_MINUTES']);
        $this->assertSame('90', $loaded['RUNNERDECK_LONG_JOB_MINUTES']);
        $this->assertSame('1', $loaded['RUNNERDECK_AUTO_CLEAR_WORK']);
        $this->assertSame('1', $loaded['RUNNERDECK_SYSLOG']);
        $this->assertSame('50', $loaded['RUNNERDECK_SLOT_CPU_PERCENT']);
        $this->assertSame('1024', $loaded['RUNNERDECK_SLOT_MEMORY_MAX_MIB']);
        $this->assertSame('99', $loaded['RUNNERDECK_GITHUB_APP_ID']);
        $this->assertSame('1001', $loaded['RUNNERDECK_GITHUB_APP_INSTALLATION_ID']);
        $this->assertSame('1', $loaded['RUNNERDECK_BUNDLE_SNAPSHOT']);
        $this->assertSame('1', $loaded['RUNNERDECK_BUNDLE_SNAPSHOT_SECRETS']);
        $this->assertSame('14', $loaded['RUNNERDECK_LOG_RETENTION_DAYS']);
        $this->assertSame(str_repeat('ab', 32), $loaded['RUNNERDECK_AGENT_SHA']);
    }

    #[RunInSeparateProcess]
    public function testSaveSettingsActionStoresIpAllowlistAndMtls(): void
    {
        $result = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'ip_allowlist' => "203.0.113.9\n192.168.0.0/16",
            'require_mtls' => '1',
        ]);
        $this->assertTrue($result['ok']);
        $loaded = \RunnerDeck\Configuration\Settings::load();
        $this->assertSame('203.0.113.9,192.168.0.0/16', $loaded['RUNNERDECK_IP_ALLOWLIST']);
        $this->assertSame('1', $loaded['RUNNERDECK_REQUIRE_MTLS']);
    }

    #[RunInSeparateProcess]
    public function testSaveSettingsActionRejectsBadIpAllowlist(): void
    {
        $result = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'ip_allowlist' => 'not-an-ip',
        ]);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('IP allowlist', $result['message']);
    }

    #[RunInSeparateProcess]
    public function testSaveSettingsActionRejectsBadLogRetentionAndAgentSha(): void
    {
        $days = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'log_retention_days' => '0',
        ]);
        $this->assertFalse($days['ok']);
        $this->assertStringContainsString('log retention', $days['message']);
        $sha = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'agent_sha' => 'deadbeef',
        ]);
        $this->assertFalse($sha['ok']);
        $this->assertStringContainsString('agent SHA', $sha['message']);
    }

    #[RunInSeparateProcess]
    public function testSaveSettingsActionStoresMinFreeHeadroom(): void
    {
        $result = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'min_free_disk_gib' => '2',
            'min_free_ram_mib' => '512',
        ]);
        $this->assertTrue($result['ok']);
        $loaded = \RunnerDeck\Configuration\Settings::load();
        $this->assertSame('2', $loaded['RUNNERDECK_MIN_FREE_DISK_GIB']);
        $this->assertSame('512', $loaded['RUNNERDECK_MIN_FREE_RAM_MIB']);
    }

    #[RunInSeparateProcess]
    public function testSaveThrowsWhenPathIsUnwritable(): void
    {
        putenv('RUNNERDECK_SETTINGS_FILE=/dev/null/runnerdeck-unwritable/settings.json');

        $this->expectException(RuntimeException::class);
        \RunnerDeck\Configuration\Settings::save(['RUNNERDECK_SCOPE' => 'org', 'RUNNERDECK_ORG' => 'my-org']);
    }

    #[RunInSeparateProcess]
    public function testEnvironmentAndDotEnvOverrideTheSavedFile(): void
    {
        $dir = sys_get_temp_dir() . '/runnerdeck-env-override-' . uniqid();
        mkdir($dir);
        $settings = $dir . '/settings.json';
        $envFile = $dir . '/.env';
        putenv('RUNNERDECK_SETTINGS_FILE=' . $settings);
        \RunnerDeck\Configuration\Settings::save([
            'RUNNERDECK_POOL_CAP' => '4',
            'RUNNERDECK_IDLE_STOP_MINUTES' => '9',
            'RUNNERDECK_CRASH_WEBHOOK_URL' => 'https://saved.example/hook',
        ]);
        file_put_contents(
            $envFile,
            "# comment\n"
            . "   \n"
            . "NOEQUALS\n"
            . "=novalue\n"
            . "OTHER_KEY=1\n"
            . "RUNNERDECK_LABEL=from-dotenv\n"
            . "RUNNERDECK_POOL_CAP=2\n"
            . "RUNNERDECK_CRASH_WEBHOOK_URL=https://secret.example/hook\n"
        );
        putenv('RUNNERDECK_POOL_CAP');
        putenv('RUNNERDECK_IDLE_STOP_MINUTES');
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL');
        putenv('RUNNERDECK_LABEL=from-process');

        \RunnerDeck\Configuration\Config::fakeEnvFile($envFile);
        \RunnerDeck\Configuration\Config::bootstrapEnv();

        $this->assertSame(2, \RunnerDeck\Configuration\Config::poolCap());
        $this->assertSame(9, \RunnerDeck\Configuration\Config::idleStopMinutes());
        $this->assertSame('from-process', \RunnerDeck\Configuration\Config::label());
        $this->assertTrue(\RunnerDeck\Configuration\Config::overriddenByEnv('RUNNERDECK_POOL_CAP'));
        $this->assertTrue(\RunnerDeck\Configuration\Config::overriddenByEnv('RUNNERDECK_LABEL'));
        $this->assertTrue(\RunnerDeck\Configuration\Config::overriddenByEnv('RUNNERDECK_CRASH_WEBHOOK_URL'));
        $this->assertFalse(\RunnerDeck\Configuration\Config::overriddenByEnv('RUNNERDECK_IDLE_STOP_MINUTES'));

        $note = \RunnerDeck\Presentation\SettingsOverride::note('RUNNERDECK_POOL_CAP');
        $this->assertStringContainsString('Overridden by the environment', $note);
        $this->assertStringContainsString('RUNNERDECK_POOL_CAP', $note);
        $this->assertSame('', \RunnerDeck\Presentation\SettingsOverride::note('RUNNERDECK_IDLE_STOP_MINUTES'));
        $secret = \RunnerDeck\Presentation\SettingsOverride::note('RUNNERDECK_CRASH_WEBHOOK_URL');
        $this->assertStringNotContainsString('secret.example', $secret);
        $shown = \RunnerDeck\Presentation\SettingsOverride::fieldValue(
            'RUNNERDECK_CRASH_WEBHOOK_URL',
            'https://hooks.example/secret'
        );
        $this->assertSame('', $shown);
        $this->assertSame('4', \RunnerDeck\Presentation\SettingsOverride::fieldValue('RUNNERDECK_POOL_CAP', '4'));
        $this->assertSame('', \RunnerDeck\Presentation\SettingsOverride::fieldValue('RUNNERDECK_AUTH_TOTP_SECRET', ''));

        @unlink($settings);
        @unlink($envFile);
        @rmdir($dir);
    }

    #[RunInSeparateProcess]
    public function testAMissingEnvFileDoesNotOverrideSavedSettings(): void
    {
        putenv('RUNNERDECK_POOL_CAP');
        \RunnerDeck\Configuration\Config::fakeEnvFile($this->settingsFile . '.missing');
        \RunnerDeck\Configuration\Config::bootstrapEnv();
        \RunnerDeck\Configuration\Config::bootstrapEnv();
        $this->assertFalse(\RunnerDeck\Configuration\Config::overriddenByEnv('RUNNERDECK_POOL_CAP'));
    }
}
