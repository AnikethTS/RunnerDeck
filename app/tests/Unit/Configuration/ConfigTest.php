<?php

declare(strict_types=1);

namespace Tests\Unit\Configuration;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConfigTest extends TestCase
{
    private const ENV_KEYS = [
        'RUNNERDECK_ORG', 'RUNNERDECK_REPO', 'RUNNERDECK_TARGETS', 'RUNNERDECK_LABEL', 'RUNNERDECK_EXTRA_LABELS',
        'RUNNERDECK_POOL_DIR', 'RUNNERDECK_SCOPE', 'RUNNERDECK_CHECK_UPDATES',
        'RUNNERDECK_AUTH_TOTP_SECRET', 'RUNNERDECK_AUTO_RESTART', 'RUNNERDECK_SCALE_TO_QUEUE',
        'RUNNERDECK_AUTOSCALE', 'RUNNERDECK_AUTOSCALE_MIN', 'RUNNERDECK_AUTOSCALE_MAX',
        'RUNNERDECK_AUTOSCALE_WAIT_SECONDS', 'RUNNERDECK_AUTOSCALE_IDLE_MINUTES',
        'RUNNERDECK_POOL_CAP', 'RUNNERDECK_IDLE_STOP_MINUTES', 'RUNNERDECK_AUTO_CLEAR_WORK',
        'RUNNERDECK_QUEUE_WAIT_MINUTES',
        'RUNNERDECK_LONG_JOB_MINUTES',
        'RUNNERDECK_MIN_FREE_DISK_GIB', 'RUNNERDECK_MIN_FREE_RAM_MIB',
        'RUNNERDECK_CRASH_WEBHOOK_URL',
        'RUNNERDECK_CRASH_WEBHOOK_THRESHOLD', 'RUNNERDECK_DRAIN_TIMEOUT',
        'RUNNERDECK_DISK_WEBHOOK_THRESHOLD', 'RUNNERDECK_SESSION_IDLE_MINUTES',
        'RUNNERDECK_TRUST_PROXY',
        'RUNNERDECK_IP_ALLOWLIST', 'RUNNERDECK_REQUIRE_MTLS',
        'RUNNERDECK_SYSLOG', 'RUNNERDECK_SYSLOG_SOCKET',
        'RUNNERDECK_SLOT_CPU_PERCENT', 'RUNNERDECK_SLOT_MEMORY_MAX_MIB',
        'RUNNERDECK_GITHUB_APP_ID', 'RUNNERDECK_GITHUB_APP_INSTALLATION_ID',
        'RUNNERDECK_GITHUB_APP_KEY_FILE',
        'RUNNERDECK_BUNDLE_SNAPSHOT', 'RUNNERDECK_BUNDLE_SNAPSHOT_SECRETS',
        'RUNNERDECK_LOG_RETENTION_DAYS', 'RUNNERDECK_AGENT_SHA',
        'RUNNERDECK_RUN_SCHEDULE', 'RUNNERDECK_SMTP_HOST', 'RUNNERDECK_SMTP_PORT',
        'RUNNERDECK_SMTP_TLS', 'RUNNERDECK_SMTP_USER', 'RUNNERDECK_SMTP_PASSWORD',
        'RUNNERDECK_SMTP_FROM', 'RUNNERDECK_SMTP_TO',
    ];

    protected function tearDown(): void
    {
        foreach (self::ENV_KEYS as $key) {
            putenv($key);
        }
    }

    #[RunInSeparateProcess]
    public function testOrgThrowsWhenUnset(): void
    {
        $this->expectException(RuntimeException::class);
        \RunnerDeck\Configuration\Config::org();
    }

    #[RunInSeparateProcess]
    public function testOrgReturnsEnvValue(): void
    {
        putenv('RUNNERDECK_ORG=my-org');
        $this->assertSame('my-org', \RunnerDeck\Configuration\Config::org());
    }

    #[RunInSeparateProcess]
    public function testLabelDefaultsWhenUnset(): void
    {
        $this->assertSame('self-hosted-runnerdeck', \RunnerDeck\Configuration\Config::label());
    }

    #[RunInSeparateProcess]
    public function testLabelReturnsEnvValue(): void
    {
        putenv('RUNNERDECK_LABEL=custom-label');
        $this->assertSame('custom-label', \RunnerDeck\Configuration\Config::label());
    }

    #[RunInSeparateProcess]
    public function testProvisionLabelsMergesExtrasAndIgnoresInvalidEnv(): void
    {
        $this->assertSame('self-hosted-runnerdeck', \RunnerDeck\Configuration\Config::provisionLabels());
        $this->assertSame(['gpu', 'linux'], \RunnerDeck\Configuration\Config::parseLabels(' gpu, linux,gpu '));
        $this->assertNull(\RunnerDeck\Configuration\Config::parseLabels('not a label'));
        putenv('RUNNERDECK_EXTRA_LABELS=gpu, linux');
        $this->assertSame(['gpu', 'linux'], \RunnerDeck\Configuration\Config::extraLabels());
        $this->assertSame('self-hosted-runnerdeck,gpu,linux', \RunnerDeck\Configuration\Config::provisionLabels());
        putenv('RUNNERDECK_EXTRA_LABELS=bad label');
        $this->assertSame([], \RunnerDeck\Configuration\Config::extraLabels());
        $this->assertSame('self-hosted-runnerdeck', \RunnerDeck\Configuration\Config::provisionLabels());
    }

    #[RunInSeparateProcess]
    public function testPoolDirStripsTrailingSlash(): void
    {
        putenv('RUNNERDECK_POOL_DIR=/tmp/runners/');
        $this->assertSame('/tmp/runners', \RunnerDeck\Configuration\Config::poolDir());
    }

    #[RunInSeparateProcess]
    public function testPoolDirDefaultsNextToRepoCheckout(): void
    {
        putenv('XDG_CONFIG_HOME=' . sys_get_temp_dir() . '/runnerdeck-no-launcher-' . uniqid());
        $expected = dirname(__DIR__, 5) . '/runners';
        $this->assertSame($expected, \RunnerDeck\Configuration\Config::poolDir());
    }

    #[RunInSeparateProcess]
    public function testPoolDirReadsTheLauncherFileWhenTheEnvIsUnset(): void
    {
        $config = sys_get_temp_dir() . '/runnerdeck-launcher-' . uniqid();
        mkdir($config . '/runnerdeck', 0700, true);
        file_put_contents($config . '/runnerdeck/pool-dir', "/tmp/saved-pool/\n");
        putenv('XDG_CONFIG_HOME=' . $config);
        $this->assertSame('/tmp/saved-pool', \RunnerDeck\Configuration\Config::poolDir());
    }

    #[RunInSeparateProcess]
    public function testScopeDefaultsToOrg(): void
    {
        $this->assertSame('org', \RunnerDeck\Configuration\Config::scope());
    }

    #[RunInSeparateProcess]
    public function testScopeAcceptsRepo(): void
    {
        putenv('RUNNERDECK_SCOPE=repo');
        $this->assertSame('repo', \RunnerDeck\Configuration\Config::scope());
    }

    #[RunInSeparateProcess]
    public function testScopeRejectsInvalidValue(): void
    {
        putenv('RUNNERDECK_SCOPE=user');
        $this->expectException(RuntimeException::class);
        \RunnerDeck\Configuration\Config::scope();
    }

    #[RunInSeparateProcess]
    public function testRepoThrowsWhenUnset(): void
    {
        $this->expectException(RuntimeException::class);
        \RunnerDeck\Configuration\Config::repo();
    }

    #[RunInSeparateProcess]
    public function testRepoReturnsEnvValue(): void
    {
        putenv('RUNNERDECK_REPO=AnikethTS/RunnerDeck');
        $this->assertSame('AnikethTS/RunnerDeck', \RunnerDeck\Configuration\Config::repo());
    }

    #[RunInSeparateProcess]
    public function testCheckUpdatesEnabledDefaultsToFalse(): void
    {
        $this->assertFalse(\RunnerDeck\Configuration\Config::checkUpdatesEnabled());
    }

    #[RunInSeparateProcess]
    public function testCheckUpdatesEnabledTrueWhenSetTo1(): void
    {
        putenv('RUNNERDECK_CHECK_UPDATES=1');
        $this->assertTrue(\RunnerDeck\Configuration\Config::checkUpdatesEnabled());
    }

    #[RunInSeparateProcess]
    public function testAutoRestartEnabledDefaultsToFalse(): void
    {
        $this->assertFalse(\RunnerDeck\Configuration\Config::autoRestartEnabled());
    }

    #[RunInSeparateProcess]
    public function testAutoRestartEnabledTrueWhenSetTo1(): void
    {
        putenv('RUNNERDECK_AUTO_RESTART=1');
        $this->assertTrue(\RunnerDeck\Configuration\Config::autoRestartEnabled());
    }

    #[RunInSeparateProcess]
    public function testScaleToQueueEnabledTrueWhenSetTo1(): void
    {
        putenv('RUNNERDECK_SCALE_TO_QUEUE=1');
        $this->assertTrue(\RunnerDeck\Configuration\Config::scaleToQueueEnabled());
    }

    #[RunInSeparateProcess]
    public function testAutoscaleDefaultsAndBounds(): void
    {
        $this->assertFalse(\RunnerDeck\Configuration\Config::autoscaleEnabled());
        $this->assertSame(1, \RunnerDeck\Configuration\Config::autoscaleMin());
        $this->assertSame(4, \RunnerDeck\Configuration\Config::autoscaleMax());
        $this->assertSame(60, \RunnerDeck\Configuration\Config::autoscaleWaitSeconds());
        $this->assertSame(10, \RunnerDeck\Configuration\Config::autoscaleIdleMinutes());
        putenv('RUNNERDECK_AUTOSCALE=1');
        putenv('RUNNERDECK_AUTOSCALE_MIN=3');
        putenv('RUNNERDECK_AUTOSCALE_MAX=2');
        putenv('RUNNERDECK_AUTOSCALE_WAIT_SECONDS=90');
        putenv('RUNNERDECK_AUTOSCALE_IDLE_MINUTES=15');
        $this->assertTrue(\RunnerDeck\Configuration\Config::autoscaleEnabled());
        $this->assertSame(3, \RunnerDeck\Configuration\Config::autoscaleMin());
        $this->assertSame(3, \RunnerDeck\Configuration\Config::autoscaleMax());
        $this->assertSame(90, \RunnerDeck\Configuration\Config::autoscaleWaitSeconds());
        $this->assertSame(15, \RunnerDeck\Configuration\Config::autoscaleIdleMinutes());
        putenv('RUNNERDECK_AUTOSCALE_MIN=0');
        $this->assertSame(1, \RunnerDeck\Configuration\Config::autoscaleMin());
        putenv('RUNNERDECK_AUTOSCALE_MAX=99');
        $this->assertSame(30, \RunnerDeck\Configuration\Config::autoscaleMax());
    }

    #[RunInSeparateProcess]
    public function testPoolCapAndIdleStopParseEnv(): void
    {
        $this->assertNull(\RunnerDeck\Configuration\Config::poolCap());
        $this->assertNull(\RunnerDeck\Configuration\Config::idleStopMinutes());
        $this->assertFalse(\RunnerDeck\Configuration\Config::autoClearWork());
        $this->assertNull(\RunnerDeck\Configuration\Config::queueWaitMinutes());
        putenv('RUNNERDECK_POOL_CAP=8');
        putenv('RUNNERDECK_IDLE_STOP_MINUTES=15');
        putenv('RUNNERDECK_QUEUE_WAIT_MINUTES=20');
        $this->assertSame(8, \RunnerDeck\Configuration\Config::poolCap());
        $this->assertSame(15, \RunnerDeck\Configuration\Config::idleStopMinutes());
        $this->assertSame(20, \RunnerDeck\Configuration\Config::queueWaitMinutes());
        putenv('RUNNERDECK_LONG_JOB_MINUTES=45');
        putenv('RUNNERDECK_AUTO_CLEAR_WORK=1');
        $this->assertSame(45, \RunnerDeck\Configuration\Config::longJobMinutes());
        $this->assertTrue(\RunnerDeck\Configuration\Config::autoClearWork());
    }

    #[RunInSeparateProcess]
    public function testMinFreeDiskAndRamDefaultsAndZeroOff(): void
    {
        $this->assertSame(1, \RunnerDeck\Configuration\Config::minFreeDiskGib());
        $this->assertSame(256, \RunnerDeck\Configuration\Config::minFreeRamMib());
        putenv('RUNNERDECK_MIN_FREE_DISK_GIB=0');
        putenv('RUNNERDECK_MIN_FREE_RAM_MIB=0');
        $this->assertSame(0, \RunnerDeck\Configuration\Config::minFreeDiskGib());
        $this->assertSame(0, \RunnerDeck\Configuration\Config::minFreeRamMib());
        putenv('RUNNERDECK_MIN_FREE_DISK_GIB=4');
        $this->assertSame(4, \RunnerDeck\Configuration\Config::minFreeDiskGib());
    }

    #[RunInSeparateProcess]
    public function testCrashWebhookUrlDefaultsToNull(): void
    {
        $this->assertNull(\RunnerDeck\Configuration\Config::crashWebhookUrl());
    }

    #[RunInSeparateProcess]
    public function testCrashWebhookUrlReturnsEnvValue(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://hooks.slack.com/services/x');
        $this->assertSame('https://hooks.slack.com/services/x', \RunnerDeck\Configuration\Config::crashWebhookUrl());
    }

    #[RunInSeparateProcess]
    public function testCrashWebhookThresholdDefaultsToNull(): void
    {
        $this->assertNull(\RunnerDeck\Configuration\Config::crashWebhookThreshold());
    }

    #[RunInSeparateProcess]
    public function testCrashWebhookThresholdParsesPositiveInt(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_THRESHOLD=5');
        $this->assertSame(5, \RunnerDeck\Configuration\Config::crashWebhookThreshold());
    }

    #[RunInSeparateProcess]
    public function testCrashWebhookThresholdRejectsZeroAndGarbage(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_THRESHOLD=0');
        $this->assertNull(\RunnerDeck\Configuration\Config::crashWebhookThreshold());
        putenv('RUNNERDECK_CRASH_WEBHOOK_THRESHOLD=nope');
        $this->assertNull(\RunnerDeck\Configuration\Config::crashWebhookThreshold());
    }

    #[RunInSeparateProcess]
    public function testDrainTimeoutSecondsDefaultsTo600(): void
    {
        $this->assertSame(600, \RunnerDeck\Configuration\Config::drainTimeoutSeconds());
    }

    #[RunInSeparateProcess]
    public function testDrainTimeoutSecondsCapsAt3600(): void
    {
        putenv('RUNNERDECK_DRAIN_TIMEOUT=99999');
        $this->assertSame(3600, \RunnerDeck\Configuration\Config::drainTimeoutSeconds());
    }

    #[RunInSeparateProcess]
    public function testDiskWebhookThresholdDefaultsToNull(): void
    {
        $this->assertNull(\RunnerDeck\Configuration\Config::diskWebhookThresholdGb());
    }

    #[RunInSeparateProcess]
    public function testDiskWebhookThresholdParsesPositiveInt(): void
    {
        putenv('RUNNERDECK_DISK_WEBHOOK_THRESHOLD=10');
        $this->assertSame(10, \RunnerDeck\Configuration\Config::diskWebhookThresholdGb());
    }

    #[RunInSeparateProcess]
    public function testSessionIdleMinutesDefaultsToNull(): void
    {
        $this->assertNull(\RunnerDeck\Configuration\Config::sessionIdleMinutes());
    }

    #[RunInSeparateProcess]
    public function testSessionIdleMinutesCapsAt1440(): void
    {
        putenv('RUNNERDECK_SESSION_IDLE_MINUTES=9999');
        $this->assertSame(1440, \RunnerDeck\Configuration\Config::sessionIdleMinutes());
    }

    #[RunInSeparateProcess]
    public function testAuthEnabledDefaultsToFalse(): void
    {
        $this->assertFalse(\RunnerDeck\Configuration\Config::authEnabled());
        $this->assertNull(\RunnerDeck\Configuration\Config::authTotpSecret());
    }

    #[RunInSeparateProcess]
    public function testAuthEnabledTrueWhenSecretSet(): void
    {
        putenv('RUNNERDECK_AUTH_TOTP_SECRET=GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');
        $this->assertTrue(\RunnerDeck\Configuration\Config::authEnabled());
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', \RunnerDeck\Configuration\Config::authTotpSecret());
    }

    #[RunInSeparateProcess]
    public function testVersionReadsFromVersionFile(): void
    {
        $expected = trim((string) file_get_contents(dirname(__DIR__, 4) . '/VERSION'));
        $this->assertSame($expected, \RunnerDeck\Configuration\Config::version());
    }

    #[RunInSeparateProcess]
    public function testTrustProxyDefaultsOff(): void
    {
        $this->assertFalse(\RunnerDeck\Configuration\Config::trustProxy());
    }

    #[RunInSeparateProcess]
    public function testTrustProxyEnabledWhenSet(): void
    {
        putenv('RUNNERDECK_TRUST_PROXY=1');
        $this->assertTrue(\RunnerDeck\Configuration\Config::trustProxy());
    }

    #[RunInSeparateProcess]
    public function testSlotCapsAndSyslogParse(): void
    {
        $this->assertNull(\RunnerDeck\Configuration\Config::slotCpuPercent());
        $this->assertNull(\RunnerDeck\Configuration\Config::slotMemoryMaxMib());
        $this->assertFalse(\RunnerDeck\Configuration\Config::syslogEnabled());
        putenv('RUNNERDECK_SLOT_CPU_PERCENT=40');
        putenv('RUNNERDECK_SLOT_MEMORY_MAX_MIB=512');
        putenv('RUNNERDECK_SYSLOG=1');
        $this->assertSame(40, \RunnerDeck\Configuration\Config::slotCpuPercent());
        $this->assertSame(512, \RunnerDeck\Configuration\Config::slotMemoryMaxMib());
        $this->assertTrue(\RunnerDeck\Configuration\Config::syslogEnabled());
        putenv('RUNNERDECK_SLOT_MEMORY_MAX_MIB=8');
        $this->assertNull(\RunnerDeck\Configuration\Config::slotMemoryMaxMib());
    }

    #[RunInSeparateProcess]
    public function testBundleSnapshotFlags(): void
    {
        $this->assertFalse(\RunnerDeck\Configuration\Config::bundleSnapshotEnabled());
        $this->assertFalse(\RunnerDeck\Configuration\Config::bundleSnapshotSecrets());
        putenv('RUNNERDECK_BUNDLE_SNAPSHOT_SECRETS=1');
        $this->assertFalse(\RunnerDeck\Configuration\Config::bundleSnapshotSecrets());
        putenv('RUNNERDECK_BUNDLE_SNAPSHOT=1');
        $this->assertTrue(\RunnerDeck\Configuration\Config::bundleSnapshotEnabled());
        $this->assertTrue(\RunnerDeck\Configuration\Config::bundleSnapshotSecrets());
    }

    #[RunInSeparateProcess]
    public function testLogRetentionAndAgentSha(): void
    {
        $this->assertNull(\RunnerDeck\Configuration\Config::logRetentionDays());
        $this->assertNull(\RunnerDeck\Configuration\Config::agentSha());
        putenv('RUNNERDECK_LOG_RETENTION_DAYS=14');
        $this->assertSame(14, \RunnerDeck\Configuration\Config::logRetentionDays());
        putenv('RUNNERDECK_LOG_RETENTION_DAYS=999');
        $this->assertSame(365, \RunnerDeck\Configuration\Config::logRetentionDays());
        putenv('RUNNERDECK_LOG_RETENTION_DAYS=0');
        $this->assertNull(\RunnerDeck\Configuration\Config::logRetentionDays());
        $sha = str_repeat('ab', 32);
        putenv('RUNNERDECK_AGENT_SHA=' . strtoupper($sha));
        $this->assertSame($sha, \RunnerDeck\Configuration\Config::agentSha());
        putenv('RUNNERDECK_AGENT_SHA=not-a-sha');
        $this->assertNull(\RunnerDeck\Configuration\Config::agentSha());
    }

    #[RunInSeparateProcess]
    public function testIpAllowlistAndRequireMtls(): void
    {
        $this->assertSame('', \RunnerDeck\Configuration\Config::ipAllowlistRaw());
        $this->assertFalse(\RunnerDeck\Configuration\Config::requireMtls());
        putenv('RUNNERDECK_IP_ALLOWLIST=203.0.113.9,192.168.0.0/16');
        putenv('RUNNERDECK_REQUIRE_MTLS=1');
        $this->assertSame(['203.0.113.9', '192.168.0.0/16'], \RunnerDeck\Configuration\Config::ipAllowlistCidrs());
        $this->assertTrue(\RunnerDeck\Configuration\Config::requireMtls());
    }

    #[RunInSeparateProcess]
    public function testBoundsRejectOutOfRangeValues(): void
    {
        $this->assertNull(\RunnerDeck\Configuration\Config::parseLabels(implode(',', array_map(
            static fn (int $i): string => 'lab' . $i,
            range(1, 13)
        ))));
        putenv('RUNNERDECK_POOL_CAP=0');
        $this->assertNull(\RunnerDeck\Configuration\Config::poolCap());
        putenv('RUNNERDECK_POOL_CAP=40');
        $this->assertSame(30, \RunnerDeck\Configuration\Config::poolCap());
        putenv('RUNNERDECK_MIN_FREE_DISK_GIB=nope');
        $this->assertSame(1, \RunnerDeck\Configuration\Config::minFreeDiskGib());
        putenv('RUNNERDECK_MIN_FREE_DISK_GIB=0');
        $this->assertSame(0, \RunnerDeck\Configuration\Config::minFreeDiskGib());
        putenv('RUNNERDECK_MIN_FREE_RAM_MIB=nope');
        $this->assertSame(256, \RunnerDeck\Configuration\Config::minFreeRamMib());
        putenv('RUNNERDECK_IDLE_STOP_MINUTES=0');
        $this->assertNull(\RunnerDeck\Configuration\Config::idleStopMinutes());
        putenv('RUNNERDECK_IDLE_STOP_MINUTES=2000');
        $this->assertSame(1440, \RunnerDeck\Configuration\Config::idleStopMinutes());
        putenv('RUNNERDECK_QUEUE_WAIT_MINUTES=0');
        $this->assertNull(\RunnerDeck\Configuration\Config::queueWaitMinutes());
        putenv('RUNNERDECK_LONG_JOB_MINUTES=0');
        $this->assertNull(\RunnerDeck\Configuration\Config::longJobMinutes());
        putenv('RUNNERDECK_DRAIN_TIMEOUT=0');
        $this->assertSame(600, \RunnerDeck\Configuration\Config::drainTimeoutSeconds());
        putenv('RUNNERDECK_DRAIN_TIMEOUT=99999');
        $this->assertSame(3600, \RunnerDeck\Configuration\Config::drainTimeoutSeconds());
        putenv('RUNNERDECK_DISK_WEBHOOK_THRESHOLD=0');
        $this->assertNull(\RunnerDeck\Configuration\Config::diskWebhookThresholdGb());
        putenv('RUNNERDECK_SESSION_IDLE_MINUTES=0');
        $this->assertNull(\RunnerDeck\Configuration\Config::sessionIdleMinutes());
        putenv('RUNNERDECK_SESSION_IDLE_MINUTES=2000');
        $this->assertSame(1440, \RunnerDeck\Configuration\Config::sessionIdleMinutes());
        putenv('RUNNERDECK_SLOT_CPU_PERCENT=0');
        $this->assertNull(\RunnerDeck\Configuration\Config::slotCpuPercent());
        putenv('RUNNERDECK_SLOT_CPU_PERCENT=150');
        $this->assertSame(100, \RunnerDeck\Configuration\Config::slotCpuPercent());
        putenv('RUNNERDECK_SLOT_MEMORY_MAX_MIB=8');
        $this->assertNull(\RunnerDeck\Configuration\Config::slotMemoryMaxMib());
        putenv('RUNNERDECK_SCOPE=nope');
        putenv('RUNNERDECK_ORG=acme');
        $this->assertFalse(\RunnerDeck\Configuration\Config::isConfigured());
    }

    public function testEnvFileSettingReplacesTheRepositoryDotenv(): void
    {
        $missing = sys_get_temp_dir() . '/runnerdeck-missing-' . bin2hex(random_bytes(4)) . '.env';
        $clean = $this->launchConfig(['RUNNERDECK_ENV_FILE' => $missing]);
        $this->assertSame(0, $clean[0], $clean[2]);
        $decoded = json_decode($clean[1], true);
        $this->assertSame('self-hosted-runnerdeck', $decoded['label'] ?? null);
        $this->assertFalse($decoded['override'] ?? true);

        $file = sys_get_temp_dir() . '/runnerdeck-dotenv-' . bin2hex(random_bytes(4)) . '.env';
        file_put_contents($file, "RUNNERDECK_LABEL=from-dotenv\n");
        try {
            $loaded = $this->launchConfig(['RUNNERDECK_ENV_FILE' => $file]);
        } finally {
            unlink($file);
        }
        $this->assertSame(0, $loaded[0], $loaded[2]);
        $decoded = json_decode($loaded[1], true);
        $this->assertSame('from-dotenv', $decoded['label'] ?? null);
        $this->assertTrue($decoded['override'] ?? false);
    }

    /** @param array<string, string> $extra
     *  @return array{0: int, 1: string, 2: string}
     */
    private function launchConfig(array $extra): array
    {
        $env = getenv() ?: [];
        foreach (array_keys($env) as $key) {
            if (str_starts_with($key, 'RUNNERDECK_')) {
                unset($env[$key]);
            }
        }
        $env['RUNNERDECK_SETTINGS_FILE'] = sys_get_temp_dir() . '/runnerdeck-no-settings.json';
        foreach ($extra as $key => $value) {
            $env[$key] = $value;
        }
        $script = 'require ' . var_export(dirname(__DIR__, 3) . '/src/bootstrap.php', true) . ';'
            . 'echo json_encode(['
            . '"label"=>\\RunnerDeck\\Configuration\\Config::label(),'
            . '"override"=>\\RunnerDeck\\Configuration\\Config::overriddenByEnv("RUNNERDECK_LABEL")'
            . ']);';
        $proc = proc_open(
            [PHP_BINARY, '-r', $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env
        );
        $this->assertIsResource($proc);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), is_string($out) ? $out : '', is_string($err) ? $err : ''];
    }
}
