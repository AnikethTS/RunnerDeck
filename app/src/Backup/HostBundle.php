<?php

declare(strict_types=1);

namespace RunnerDeck\Backup;

use RunnerDeck\Configuration\Config;
use RunnerDeck\Configuration\Settings;
use RunnerDeck\Configuration\SettingsMigrations;
use RunnerDeck\Configuration\SettingsPortable;
use RunnerDeck\GitHub\AgentRoster;
use RunnerDeck\Host\HostMode;
use RunnerDeck\Lifecycle\CrashHistory;
use RunnerDeck\Lifecycle\CrashState;
use RunnerDeck\Logging\AppLog;
use RunnerDeck\Pool\RunnerPool;
use RunnerDeck\Pool\SlotFlags;

final class HostBundle
{
    public const KIND = 'runnerdeck-host-bundle';
    public const VERSION = 1;
    public const MAX_BYTES = 2_097_152;

    /** @return array<string, mixed> */
    public static function export(bool $includeSecrets = false): array
    {
        $settings = SettingsPortable::export();
        $secrets = [];
        if ($includeSecrets) {
            $url = Config::crashWebhookUrl()
                ?? (string) (Settings::load()['RUNNERDECK_CRASH_WEBHOOK_URL'] ?? '');
            if ($url !== '') {
                $secrets['RUNNERDECK_CRASH_WEBHOOK_URL'] = $url;
            }
            $webhookSecret = Config::crashWebhookSecret()
                ?? (string) (Settings::load()['RUNNERDECK_CRASH_WEBHOOK_SECRET'] ?? '');
            if ($webhookSecret !== '') {
                $secrets['RUNNERDECK_CRASH_WEBHOOK_SECRET'] = $webhookSecret;
            }
            $smtpPassword = Config::smtpPassword()
                ?? (string) (Settings::load()['RUNNERDECK_SMTP_PASSWORD'] ?? '');
            if ($smtpPassword !== '') {
                $secrets['RUNNERDECK_SMTP_PASSWORD'] = $smtpPassword;
            }
        }

        $bundle = [
            'kind' => self::KIND,
            'version' => self::VERSION,
            'settings_version' => Settings::VERSION,
            'exported_at' => gmdate('c'),
            'settings' => $settings,
            'host_mode' => [
                'maintenance' => HostMode::isMaintenance(),
                'reboot_ready' => HostMode::isRebootReady(),
            ],
            'crash_state' => CrashState::export(),
            'agent_roster' => AgentRoster::names(),
            'slots' => self::exportSlots(),
            'crash_events' => CrashHistory::exportEvents(),
        ];
        if ($secrets !== []) {
            $bundle['secrets'] = $secrets;
        }
        return $bundle;
    }

    /**
     * The file to send as a download: the bundle as JSON, or, with a passphrase,
     * that JSON encrypted into a BundleCrypto envelope.
     *
     * @throws \RuntimeException when it cannot be encoded or encrypted
     */
    public static function exportJson(bool $includeSecrets = false, string $passphrase = ''): string
    {
        $json = json_encode(self::export($includeSecrets), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) { // @codeCoverageIgnore
            throw new \RuntimeException('failed to encode host bundle'); // @codeCoverageIgnore
        }
        return $passphrase === '' ? $json : BundleCrypto::encrypt($json, $passphrase);
    }

    /**
     * Imports a decoded upload: a plain bundle, or an encrypted one that is
     * opened with $passphrase first. A wrong passphrase, a damaged file or a
     * changed file stops here, before anything is written.
     *
     * @param array<mixed, mixed> $decoded
     * @return array{ok: bool, message: string}
     */
    public static function importUpload(array $decoded, string $passphrase = ''): array
    {
        if (BundleCrypto::isEncrypted($decoded)) {
            $opened = BundleCrypto::decrypt($decoded, $passphrase);
            if (!$opened['ok']) {
                return ['ok' => false, 'message' => $opened['message']];
            }
            $inner = json_decode($opened['plaintext'], true);
            if (!is_array($inner) || !self::isBundle($inner)) {
                return ['ok' => false, 'message' => 'the decrypted file is not a RunnerDeck host bundle'];
            }
            $decoded = $inner;
        }
        return self::import($decoded);
    }

    public static function isBundle(array $decoded): bool
    {
        return ($decoded['kind'] ?? '') === self::KIND;
    }

    /**
     * @param array<mixed, mixed> $incoming
     * @return array{ok: bool, message: string}
     */
    public static function import(array $incoming): array
    {
        if (!self::isBundle($incoming)) {
            return ['ok' => false, 'message' => 'file is not a RunnerDeck host bundle'];
        }
        $version = (int) ($incoming['version'] ?? 0);
        if ($version !== self::VERSION) {
            return ['ok' => false, 'message' => 'unsupported host bundle version'];
        }
        // A bundle from before settings had a format number has none, which counts as 0.
        $settingsVersion = is_int($incoming['settings_version'] ?? null) ? $incoming['settings_version'] : 0;
        if ($settingsVersion > Settings::VERSION) {
            return ['ok' => false, 'message' => 'this bundle was made by a newer RunnerDeck (settings format '
                . $settingsVersion . ', this one reads format ' . Settings::VERSION
                . '); update RunnerDeck and import it again'];
        }

        $bits = [];
        $settings = is_array($incoming['settings'] ?? null) ? $incoming['settings'] : [];
        $settings = SettingsMigrations::run($settings, $settingsVersion, Settings::VERSION);
        unset($settings[Settings::VERSION_KEY]);
        $secrets = is_array($incoming['secrets'] ?? null) ? $incoming['secrets'] : [];
        $webhook = $secrets['RUNNERDECK_CRASH_WEBHOOK_URL'] ?? null;
        if (is_string($webhook) && $webhook !== '') {
            $settings['RUNNERDECK_CRASH_WEBHOOK_URL'] = $webhook;
        }
        $webhookSecret = $secrets['RUNNERDECK_CRASH_WEBHOOK_SECRET'] ?? null;
        if (is_string($webhookSecret) && $webhookSecret !== '') {
            $settings['RUNNERDECK_CRASH_WEBHOOK_SECRET'] = $webhookSecret;
        }
        $smtpPassword = $secrets['RUNNERDECK_SMTP_PASSWORD'] ?? null;
        if (is_string($smtpPassword) && $smtpPassword !== '') {
            $settings['RUNNERDECK_SMTP_PASSWORD'] = $smtpPassword;
        }
        if ($settings !== []) {
            $saved = SettingsPortable::import($settings);
            if ($saved['ok']) {
                $bits[] = $saved['message'];
            }
        }

        if (isset($incoming['host_mode']) && is_array($incoming['host_mode'])) {
            HostMode::restore(
                !empty($incoming['host_mode']['maintenance']),
                !empty($incoming['host_mode']['reboot_ready'])
            );
            $bits[] = 'host mode';
        }

        if (isset($incoming['crash_state']) && is_array($incoming['crash_state'])) {
            CrashState::restore($incoming['crash_state']);
            $bits[] = 'crash flags';
        }

        if (isset($incoming['agent_roster']) && is_array($incoming['agent_roster'])) {
            $names = [];
            foreach ($incoming['agent_roster'] as $name) {
                if (is_string($name)) {
                    $names[] = $name;
                }
            }
            AgentRoster::replace($names);
            $bits[] = 'roster';
        }

        if (isset($incoming['slots']) && is_array($incoming['slots'])) {
            $slotCount = self::restoreSlots($incoming['slots']);
            $bits[] = $slotCount . ' slot(s)';
        }

        if (isset($incoming['crash_events']) && is_array($incoming['crash_events'])) {
            $eventRows = [];
            foreach ($incoming['crash_events'] as $row) {
                if (is_array($row)) {
                    $eventRows[] = $row;
                }
            }
            $nEvents = CrashHistory::replaceEvents($eventRows);
            $bits[] = $nEvents . ' crash event(s)';
        }

        if ($bits === []) {
            return ['ok' => false, 'message' => 'host bundle had no sections to apply'];
        }

        AppLog::info('host.bundle.import', 'imported host bundle (' . implode(', ', $bits) . ')');
        return ['ok' => true, 'message' => 'imported host bundle (' . implode(', ', $bits) . ')'];
    }

    /**
     * @return list<array{id: string, agent_name: string, ephemeral: bool, extra_labels: list<string>}>
     */
    private static function exportSlots(): array
    {
        $out = [];
        foreach (RunnerPool::discover(0) as $info) {
            $out[] = [
                'id' => $info->id,
                'agent_name' => $info->agentName,
                'ephemeral' => $info->ephemeral,
                'extra_labels' => $info->extraLabels,
            ];
        }
        return $out;
    }

    /** @param array<mixed, mixed> $slots */
    private static function restoreSlots(array $slots): int
    {
        $n = 0;
        foreach ($slots as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (string) ($row['id'] ?? '');
            if (!RunnerPool::isValidId($id)) {
                continue;
            }
            $dir = RunnerPool::dirFor($id);
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                continue;
            }
            SlotFlags::setEphemeral($dir, !empty($row['ephemeral']));
            $labels = [];
            foreach (is_array($row['extra_labels'] ?? null) ? $row['extra_labels'] : [] as $label) {
                if (is_string($label) && $label !== '') {
                    $labels[] = $label;
                }
            }
            $parsed = Config::parseLabels(implode(',', $labels));
            SlotFlags::setExtraLabels($dir, $parsed ?? []);
            $n++;
        }
        return $n;
    }
}
