<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class HostBundleTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/runnerdeck-bundle-' . uniqid();
        mkdir($this->root . '/storage', 0700, true);
        mkdir($this->root . '/pool/runner-1', 0755, true);
        putenv('RUNNERDECK_SETTINGS_FILE=' . $this->root . '/storage/settings.json');
        putenv('RUNNERDECK_HISTORY_FILE=' . $this->root . '/storage/db/history.sqlite');
        putenv('RUNNERDECK_POOL_DIR=' . $this->root . '/pool');
        putenv('RUNNERDECK_ORG=acme');
        putenv('RUNNERDECK_SCOPE=org');
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL');
        \RunnerDeck\Pool\RunnerPool::fakeLiveListeners([]);
        \RunnerDeck\Pool\RunnerPool::fakeCheckProcess(fn () => [false, null]);
    }

    protected function tearDown(): void
    {
        \RunnerDeck\System\Shell::fake(null);
        \RunnerDeck\Pool\RunnerPool::fakeLiveListeners(null);
        \RunnerDeck\Pool\RunnerPool::fakeCheckProcess(null);
        putenv('RUNNERDECK_SETTINGS_FILE');
        putenv('RUNNERDECK_HISTORY_FILE');
        putenv('RUNNERDECK_POOL_DIR');
        putenv('RUNNERDECK_ORG');
        putenv('RUNNERDECK_SCOPE');
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL');
        putenv('RUNNERDECK_CRASH_WEBHOOK_SECRET');
        putenv('RUNNERDECK_SMTP_PASSWORD');
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[RunInSeparateProcess]
    public function testExportOmitsTotpAndWebhookByDefault(): void
    {
        \RunnerDeck\Configuration\Settings::save([
            'RUNNERDECK_SCOPE' => 'org',
            'RUNNERDECK_ORG' => 'acme',
            'RUNNERDECK_AUTH_TOTP_SECRET' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',
            'RUNNERDECK_CRASH_WEBHOOK_URL' => 'https://example.com/hook',
        ]);
        \RunnerDeck\Pool\SlotFlags::setEphemeral($this->root . '/pool/runner-1', true);
        \RunnerDeck\Pool\SlotFlags::setExtraLabels($this->root . '/pool/runner-1', ['gpu']);
        \RunnerDeck\Host\HostMode::restore(true, false);
        \RunnerDeck\Lifecycle\CrashHistory::record('runner-1', 'acme-1');

        $bundle = \RunnerDeck\Backup\HostBundle::export();
        $this->assertTrue(\RunnerDeck\Backup\HostBundle::isBundle($bundle));
        $this->assertSame('acme', $bundle['settings']['RUNNERDECK_ORG']);
        $this->assertArrayNotHasKey('RUNNERDECK_AUTH_TOTP_SECRET', $bundle['settings']);
        $this->assertArrayNotHasKey('RUNNERDECK_CRASH_WEBHOOK_URL', $bundle['settings']);
        $this->assertArrayNotHasKey('secrets', $bundle);
        $this->assertTrue($bundle['host_mode']['maintenance']);
        $this->assertNotSame([], $bundle['crash_events']);
        $this->assertTrue($bundle['slots'][0]['ephemeral']);
        $this->assertSame(['gpu'], $bundle['slots'][0]['extra_labels']);
        $encoded = json_encode($bundle);
        $this->assertIsString($encoded);
        $this->assertStringNotContainsString('example.com/hook', $encoded);
        $this->assertStringNotContainsString('GEZDGNBVGY3TQOJQ', $encoded);
    }

    #[RunInSeparateProcess]
    public function testExportWithSecretsIncludesWebhookNotTotp(): void
    {
        \RunnerDeck\Configuration\Settings::save([
            'RUNNERDECK_SCOPE' => 'org',
            'RUNNERDECK_ORG' => 'acme',
            'RUNNERDECK_AUTH_TOTP_SECRET' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',
            'RUNNERDECK_CRASH_WEBHOOK_URL' => 'https://example.com/hook',
        ]);
        $bundle = \RunnerDeck\Backup\HostBundle::export(true);
        $this->assertSame(
            'https://example.com/hook',
            $bundle['secrets']['RUNNERDECK_CRASH_WEBHOOK_URL']
        );
        $this->assertArrayNotHasKey('RUNNERDECK_AUTH_TOTP_SECRET', $bundle['settings']);
        $json = json_encode($bundle);
        $this->assertIsString($json);
        $this->assertStringNotContainsString('GEZDGNBVGY3TQOJQ', $json);
    }

    #[RunInSeparateProcess]
    public function testExportAndImportCarryTheWebhookSecret(): void
    {
        \RunnerDeck\Configuration\Settings::save([
            'RUNNERDECK_SCOPE' => 'org',
            'RUNNERDECK_ORG' => 'acme',
            'RUNNERDECK_CRASH_WEBHOOK_SECRET' => 'hook-secret',
        ]);
        putenv('RUNNERDECK_CRASH_WEBHOOK_SECRET');

        $bundle = \RunnerDeck\Backup\HostBundle::export(true);
        $this->assertSame('hook-secret', $bundle['secrets']['RUNNERDECK_CRASH_WEBHOOK_SECRET']);
        $this->assertArrayNotHasKey('RUNNERDECK_CRASH_WEBHOOK_SECRET', $bundle['settings']);

        \RunnerDeck\Configuration\Settings::save([
            'RUNNERDECK_SCOPE' => 'org',
            'RUNNERDECK_ORG' => 'acme',
            'RUNNERDECK_CRASH_WEBHOOK_SECRET' => '',
        ]);
        putenv('RUNNERDECK_CRASH_WEBHOOK_SECRET');
        $result = \RunnerDeck\Backup\HostBundle::import($bundle);
        $this->assertTrue($result['ok']);
        $this->assertSame(
            'hook-secret',
            \RunnerDeck\Configuration\Settings::load()['RUNNERDECK_CRASH_WEBHOOK_SECRET']
        );
    }

    #[RunInSeparateProcess]
    public function testExportAndImportCarryTheSmtpPassword(): void
    {
        \RunnerDeck\Configuration\Settings::save([
            'RUNNERDECK_SCOPE' => 'org',
            'RUNNERDECK_ORG' => 'acme',
            'RUNNERDECK_SMTP_PASSWORD' => 'smtp-secret',
        ]);
        putenv('RUNNERDECK_SMTP_PASSWORD');

        $bundle = \RunnerDeck\Backup\HostBundle::export(true);
        $this->assertSame('smtp-secret', $bundle['secrets']['RUNNERDECK_SMTP_PASSWORD']);
        $this->assertArrayNotHasKey('RUNNERDECK_SMTP_PASSWORD', $bundle['settings']);

        \RunnerDeck\Configuration\Settings::save([
            'RUNNERDECK_SCOPE' => 'org',
            'RUNNERDECK_ORG' => 'acme',
            'RUNNERDECK_SMTP_PASSWORD' => '',
        ]);
        putenv('RUNNERDECK_SMTP_PASSWORD');
        $result = \RunnerDeck\Backup\HostBundle::import($bundle);
        $this->assertTrue($result['ok']);
        $this->assertSame(
            'smtp-secret',
            \RunnerDeck\Configuration\Settings::load()['RUNNERDECK_SMTP_PASSWORD']
        );
    }

    #[RunInSeparateProcess]
    public function testImportRestoresHostWithoutWebhookAndKeepsLogin(): void
    {
        \RunnerDeck\Configuration\Settings::save([
            'RUNNERDECK_SCOPE' => 'org',
            'RUNNERDECK_ORG' => 'old',
            'RUNNERDECK_AUTH_TOTP_SECRET' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',
            'RUNNERDECK_CRASH_WEBHOOK_URL' => 'https://keep.example/hook',
        ]);
        $posts = 0;
        \RunnerDeck\System\Shell::fake(function () use (&$posts): array {
            $posts++;
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        $result = \RunnerDeck\Backup\HostBundle::import([
            'kind' => \RunnerDeck\Backup\HostBundle::KIND,
            'version' => 1,
            'settings' => [
                'RUNNERDECK_SCOPE' => 'org',
                'RUNNERDECK_ORG' => 'neworg',
                'RUNNERDECK_AUTH_TOTP_SECRET' => 'should-not-apply',
            ],
            'host_mode' => ['maintenance' => true, 'reboot_ready' => true],
            'crash_state' => [
                'runner-1' => [
                    'autoRestartPaused' => true,
                    'flagged' => true,
                    'wasRunning' => true,
                    'attempts' => 2,
                ],
            ],
            'agent_roster' => ['ghost-runner'],
            'slots' => [
                [
                    'id' => 'runner-2',
                    'ephemeral' => true,
                    'extra_labels' => ['linux'],
                ],
            ],
            'crash_events' => [
                ['ts' => time() - 60, 'runner_id' => 'runner-1', 'agent_name' => 'acme-1'],
            ],
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame(0, $posts);
        $loaded = \RunnerDeck\Configuration\Settings::load();
        $this->assertSame('neworg', $loaded['RUNNERDECK_ORG']);
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $loaded['RUNNERDECK_AUTH_TOTP_SECRET']);
        $this->assertSame('https://keep.example/hook', $loaded['RUNNERDECK_CRASH_WEBHOOK_URL']);
        $this->assertTrue(\RunnerDeck\Host\HostMode::isMaintenance());
        $this->assertFalse(\RunnerDeck\Host\HostMode::isRebootReady());
        $state = \RunnerDeck\Lifecycle\CrashState::export();
        $this->assertTrue($state['runner-1']['autoRestartPaused']);
        $this->assertTrue($state['runner-1']['flagged']);
        $this->assertFalse($state['runner-1']['wasRunning']);
        $this->assertSame(['ghost-runner'], \RunnerDeck\GitHub\AgentRoster::names());
        $this->assertTrue(\RunnerDeck\Pool\SlotFlags::isEphemeral($this->root . '/pool/runner-2'));
        $this->assertSame(['linux'], \RunnerDeck\Pool\SlotFlags::extraLabels($this->root . '/pool/runner-2'));
        $this->assertSame(1, \RunnerDeck\Lifecycle\CrashHistory::countsByRunner()['runner-1']);
        $this->assertStringNotContainsString('keep.example', $result['message']);
    }

    #[RunInSeparateProcess]
    public function testImportRejectsUnknownVersion(): void
    {
        $result = \RunnerDeck\Backup\HostBundle::import([
            'kind' => \RunnerDeck\Backup\HostBundle::KIND,
            'version' => 99,
        ]);
        $this->assertFalse($result['ok']);
    }

    #[RunInSeparateProcess]
    public function testExportRecordsTheSettingsFormat(): void
    {
        $this->assertSame(
            \RunnerDeck\Configuration\Settings::VERSION,
            \RunnerDeck\Backup\HostBundle::export()['settings_version']
        );
    }

    #[RunInSeparateProcess]
    public function testImportRefusesABundleFromANewerSettingsFormat(): void
    {
        $result = \RunnerDeck\Backup\HostBundle::import([
            'kind' => \RunnerDeck\Backup\HostBundle::KIND,
            'version' => \RunnerDeck\Backup\HostBundle::VERSION,
            'settings_version' => \RunnerDeck\Configuration\Settings::VERSION + 1,
            'settings' => ['RUNNERDECK_ORG' => 'changed'],
        ]);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('newer RunnerDeck', $result['message']);
        $this->assertSame('', $this->savedOrg(), 'nothing is written from a bundle we cannot read');
    }

    #[RunInSeparateProcess]
    public function testImportAcceptsABundleMadeBeforeSettingsHadAFormat(): void
    {
        $result = \RunnerDeck\Backup\HostBundle::import([
            'kind' => \RunnerDeck\Backup\HostBundle::KIND,
            'version' => \RunnerDeck\Backup\HostBundle::VERSION,
            'settings' => ['RUNNERDECK_SCOPE' => 'org', 'RUNNERDECK_ORG' => 'from-old-bundle'],
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame('from-old-bundle', $this->savedOrg());
    }

    /** @return array<mixed, mixed> */
    private function decodedUpload(string $json): array
    {
        $decoded = json_decode($json, true);
        $this->assertIsArray($decoded);
        return $decoded;
    }

    private function savedOrg(): string
    {
        return (string) (\RunnerDeck\Configuration\Settings::load()['RUNNERDECK_ORG'] ?? '');
    }

    private function saveHost(string $org, string $webhook = ''): void
    {
        \RunnerDeck\Configuration\Settings::save([
            'RUNNERDECK_SCOPE' => 'org',
            'RUNNERDECK_ORG' => $org,
            'RUNNERDECK_CRASH_WEBHOOK_URL' => $webhook,
        ]);
        putenv('RUNNERDECK_ORG');
    }

    #[RunInSeparateProcess]
    public function testExportJsonIsPlainWithoutAPassphrase(): void
    {
        $this->saveHost('acme');
        $decoded = $this->decodedUpload(\RunnerDeck\Backup\HostBundle::exportJson());

        $this->assertTrue(\RunnerDeck\Backup\HostBundle::isBundle($decoded));
        $this->assertFalse(\RunnerDeck\Backup\BundleCrypto::isEncrypted($decoded));
    }

    #[RunInSeparateProcess]
    public function testAnEncryptedBundleRoundTripsAndKeepsThePlainTextOut(): void
    {
        if (!\RunnerDeck\Backup\BundleCrypto::available()) {
            $this->markTestSkipped('openssl aes-256-gcm is not available');
        }
        $this->saveHost('acme', 'https://example.com/private-hook');
        $file = \RunnerDeck\Backup\HostBundle::exportJson(true, 'a long passphrase');

        $this->assertStringNotContainsString('acme', $file);
        $this->assertStringNotContainsString('private-hook', $file);
        $this->assertTrue(\RunnerDeck\Backup\BundleCrypto::isEncrypted($this->decodedUpload($file)));

        $this->saveHost('changed');
        $result = \RunnerDeck\Backup\HostBundle::importUpload($this->decodedUpload($file), 'a long passphrase');

        $this->assertTrue($result['ok'], $result['message']);
        $this->assertSame('acme', $this->savedOrg());
        $this->assertSame(
            'https://example.com/private-hook',
            \RunnerDeck\Configuration\Settings::load()['RUNNERDECK_CRASH_WEBHOOK_URL']
        );
    }

    #[RunInSeparateProcess]
    public function testAnEncryptedBundleThatCannotBeOpenedWritesNothing(): void
    {
        if (!\RunnerDeck\Backup\BundleCrypto::available()) {
            $this->markTestSkipped('openssl aes-256-gcm is not available');
        }
        $this->saveHost('acme');
        $file = \RunnerDeck\Backup\HostBundle::exportJson(false, 'a long passphrase');
        $this->saveHost('changed');
        $envelope = $this->decodedUpload($file);

        $tampered = $envelope;
        $raw = (string) base64_decode((string) $tampered['ciphertext'], true);
        $raw[0] = chr(ord($raw[0]) ^ 0x01);
        $tampered['ciphertext'] = base64_encode($raw);

        $truncated = $envelope;
        $truncated['ciphertext'] = base64_encode(
            substr((string) base64_decode((string) $envelope['ciphertext'], true), 0, 20)
        );

        $cases = [
            'wrong passphrase' => [$envelope, 'not the passphrase', 'wrong passphrase'],
            'no passphrase' => [$envelope, '', 'enter its passphrase'],
            'tampered' => [$tampered, 'a long passphrase', 'wrong passphrase, or the file was changed'],
            'truncated' => [$truncated, 'a long passphrase', 'wrong passphrase, or the file was changed'],
            'missing tag' => [array_diff_key($envelope, ['tag' => 1]), 'a long passphrase', 'damaged or incomplete'],
        ];
        foreach ($cases as $name => [$upload, $passphrase, $expected]) {
            $result = \RunnerDeck\Backup\HostBundle::importUpload($upload, $passphrase);
            $this->assertFalse($result['ok'], $name);
            $this->assertStringContainsString($expected, $result['message'], $name);
            $this->assertSame('changed', $this->savedOrg(), $name);
        }
    }

    #[RunInSeparateProcess]
    public function testAnEncryptedFileThatIsNotAHostBundleIsRefused(): void
    {
        if (!\RunnerDeck\Backup\BundleCrypto::available()) {
            $this->markTestSkipped('openssl aes-256-gcm is not available');
        }
        $this->saveHost('changed');
        $envelope = $this->decodedUpload(
            \RunnerDeck\Backup\BundleCrypto::encrypt('{"kind":"something-else"}', 'a long passphrase', 100_000)
        );
        $notJson = $this->decodedUpload(
            \RunnerDeck\Backup\BundleCrypto::encrypt('not json at all', 'a long passphrase', 100_000)
        );

        foreach ([$envelope, $notJson] as $upload) {
            $result = \RunnerDeck\Backup\HostBundle::importUpload($upload, 'a long passphrase');
            $this->assertFalse($result['ok']);
            $this->assertSame('the decrypted file is not a RunnerDeck host bundle', $result['message']);
            $this->assertSame('changed', $this->savedOrg());
        }
    }

    #[RunInSeparateProcess]
    public function testAPlainBundleStillImportsThroughImportUpload(): void
    {
        $this->saveHost('acme');
        $plain = $this->decodedUpload(\RunnerDeck\Backup\HostBundle::exportJson());
        $this->saveHost('changed');

        $result = \RunnerDeck\Backup\HostBundle::importUpload($plain);

        $this->assertTrue($result['ok'], $result['message']);
        $this->assertSame('acme', $this->savedOrg());
    }
}
