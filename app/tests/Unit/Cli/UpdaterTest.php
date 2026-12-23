<?php

declare(strict_types=1);

namespace Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use RunnerDeck\Cli\Updater;
use RunnerDeck\Configuration\Config;
use RunnerDeck\System\Shell;

final class UpdaterTest extends TestCase
{
    private const NO_FACTS = ['windows' => false, 'docker' => false, 'git' => false];

    /** @var list<list<string>> */
    private array $ran = [];

    protected function tearDown(): void
    {
        Shell::fake(null);
        putenv('RUNNERDECK_UPDATE_ASSETS');
        putenv('RUNNERDECK_BREW_FORMULA');
    }

    public function testDetectMethodFromTheInstallPath(): void
    {
        $this->assertSame('deb', Updater::detectMethod('/usr/share/runnerdeck', self::NO_FACTS));
        $this->assertSame(
            'brew',
            Updater::detectMethod('/opt/homebrew/Cellar/runnerdeck/1.16.0/libexec', self::NO_FACTS)
        );
        $this->assertSame(
            'brew',
            Updater::detectMethod('/home/u/.linuxbrew/Cellar/runnerdeck/1/libexec', self::NO_FACTS)
        );
        $this->assertSame('git', Updater::detectMethod('/home/u/RunnerDeck', ['git' => true] + self::NO_FACTS));
        $this->assertSame('unknown', Updater::detectMethod('/srv/rd', self::NO_FACTS));
    }

    public function testAnRpmOwnedInstallIsToldApartFromADebOne(): void
    {
        $this->assertSame('rpm', Updater::detectMethod('/usr/share/runnerdeck', ['rpm' => true] + self::NO_FACTS));
        $this->assertSame('deb', Updater::detectMethod('/usr/share/runnerdeck', ['rpm' => false] + self::NO_FACTS));
        $this->assertSame('unknown', Updater::detectMethod('/srv/rd', ['rpm' => true] + self::NO_FACTS));
        $this->assertSame('rpm', Updater::detectMethod('/srv/rd', self::NO_FACTS, 'rpm'));
    }

    public function testRpmOwnershipIsAskedOfTheRpmDatabaseOnlyForThePackagePath(): void
    {
        $fakeRpm = $this->tmp() . '/rpm';
        file_put_contents($fakeRpm, '');
        $asked = [];
        $answer = 0;
        Shell::fake(function (array $cmd) use (&$asked, &$answer): array {
            $asked[] = $cmd;
            return ['code' => $answer, 'stdout' => '', 'stderr' => ''];
        });

        $this->assertTrue(Updater::ownedByRpm('/usr/share/runnerdeck', $fakeRpm));
        $this->assertSame([$fakeRpm, '-qf', '/usr/share/runnerdeck/VERSION'], $asked[0]);

        $answer = 1;
        $this->assertFalse(Updater::ownedByRpm('/usr/share/runnerdeck', $fakeRpm));
        $this->assertFalse(Updater::ownedByRpm('/usr/share/runnerdeck', $this->tmp() . '/no-rpm'));
        $count = count($asked);
        $answer = 0;
        $this->assertFalse(Updater::ownedByRpm('/home/u/runnerdeck', $fakeRpm));
        $this->assertCount($count, $asked);
    }

    public function testWindowsAndDockerWinOverThePath(): void
    {
        $windows = ['windows' => true] + self::NO_FACTS;
        $this->assertSame('windows', Updater::detectMethod('C:\\Users\\me\\rt', $windows));
        $this->assertSame('docker', Updater::detectMethod('/app', ['docker' => true, 'git' => true] + self::NO_FACTS));
    }

    public function testTheOverrideWinsButOnlyForKnownMethods(): void
    {
        $this->assertSame('brew', Updater::detectMethod('/srv/rd', self::NO_FACTS, 'brew'));
        $this->assertSame('unknown', Updater::detectMethod('/srv/rd', self::NO_FACTS, 'rm -rf'));
    }

    public function testAssetNamesFollowTheReleaseLayout(): void
    {
        $this->assertSame(
            ['asset' => 'RunnerDeck-1.2.3-linux-all.deb', 'sums' => 'SHA256SUMS-linux-all'],
            Updater::assetsFor('deb', '1.2.3')
        );
        $this->assertSame(
            ['asset' => 'RunnerDeck-1.2.3-linux-all.rpm', 'sums' => 'SHA256SUMS-linux-all'],
            Updater::assetsFor('rpm', '1.2.3')
        );
        $this->assertSame(
            ['asset' => 'RunnerDeck-1.2.3-windows-x64-setup.exe', 'sums' => 'SHA256SUMS-windows-x64'],
            Updater::assetsFor('windows', '1.2.3')
        );
        $this->assertSame(
            ['asset' => 'runnerdeck-v1.2.3.zip', 'sums' => 'runnerdeck-v1.2.3.zip.sha256'],
            Updater::assetsFor('zip', '1.2.3')
        );
        $this->assertNull(Updater::assetsFor('brew', '1.2.3'));
    }

    public function testChecksumMatchesOnlyTheNamedFile(): void
    {
        $dir = $this->tmp();
        file_put_contents("$dir/a.deb", 'payload');
        $hash = hash('sha256', 'payload');

        $this->assertTrue(Updater::checksumMatches("$dir/a.deb", "$hash  a.deb\n"));
        $this->assertTrue(Updater::checksumMatches("$dir/a.deb", strtoupper($hash) . " *a.deb\n"));
        $this->assertFalse(Updater::checksumMatches("$dir/a.deb", str_repeat('0', 64) . "  a.deb\n"));
        $this->assertFalse(Updater::checksumMatches("$dir/a.deb", "$hash  other.deb\n"));
        $this->assertFalse(Updater::checksumMatches("$dir/a.deb", ''));
        $this->assertFalse(Updater::checksumMatches("$dir/missing.deb", "$hash  missing.deb\n"));
    }

    public function testUpToDateExitsZeroAndRunsNothing(): void
    {
        $this->latest(Config::version());
        [$code, $out] = $this->update(['yes' => true]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('is up to date', $out);
        $this->assertSame([], $this->ran);
    }

    public function testCheckOnlyReportsButInstallsNothing(): void
    {
        $this->latest('99.0.0');
        [$code, $out] = $this->update(['check' => true], 'brew');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('RunnerDeck 99.0.0 is available', $out);
        $this->assertSame([], $this->ran);
    }

    public function testJsonCheckCarriesTheMethodAndVersions(): void
    {
        $this->latest('99.0.0');
        [$code, $out] = $this->update(['check' => true, 'json' => true], 'deb');
        $data = json_decode($out, true);
        $this->assertSame(0, $code);
        $this->assertTrue($data['update_available']);
        $this->assertSame('99.0.0', $data['latest']);
        $this->assertSame('deb', $data['method']);
    }

    public function testAReleaseMissingThisPackageFallsBackToThePreviousOne(): void
    {
        $downloaded = null;
        Shell::fake(function (array $cmd) use (&$downloaded): array {
            $joined = implode(' ', $cmd);
            if (str_contains($joined, 'releases/latest')) {
                return ['code' => 0, 'stdout' => '{"tag_name":"v99.1.0"}', 'stderr' => ''];
            }
            if (str_contains($joined, 'releases?per_page')) {
                return ['code' => 0, 'stdout' => json_encode([
                    ['tag' => 'v99.1.0', 'assets' => ['runnerdeck-v99.1.0.zip', 'runnerdeck-v99.1.0.zip.sha256']],
                    [
                        'tag' => 'v99.0.0',
                        'assets' => [
                            'RunnerDeck-99.0.0-linux-all.deb',
                            'SHA256SUMS-linux-all',
                            'runnerdeck.rb',
                        ],
                    ],
                ]), 'stderr' => ''];
            }
            if (in_array('download', $cmd, true)) {
                $downloaded = $joined;
                $dir = $cmd[array_search('--dir', $cmd, true) + 1];
                $name = 'RunnerDeck-99.0.0-linux-all.deb';
                file_put_contents("$dir/$name", 'deb-bytes');
                file_put_contents("$dir/SHA256SUMS-linux-all", hash('sha256', 'deb-bytes') . "  $name\n");
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            return ['code' => 0, 'stdout' => 'verified', 'stderr' => ''];
        });

        [$code, $out] = $this->update(['check' => true, 'json' => true], 'deb');
        $data = json_decode($out, true);
        $this->assertSame(0, $code);
        $this->assertSame('99.0.0', $data['latest']);
        $this->assertSame('99.1.0', $data['published']);

        [$code, $out] = $this->update(['yes' => true], 'deb');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('does not include the Debian package yet', $out);
        $this->assertStringContainsString('Updating to 99.0.0', $out);
        $this->assertIsString($downloaded);
        $this->assertStringContainsString('v99.0.0', $downloaded);
        $this->assertStringNotContainsString('v99.1.0', $downloaded);
        $this->assertStringContainsString('RunnerDeck-99.0.0-linux-all.deb', implode(' ', $this->ran[0]));
    }

    public function testANewerTagWithNoPackageForThisInstallChangesNothing(): void
    {
        Shell::fake(function (array $cmd): array {
            $joined = implode(' ', $cmd);
            if (str_contains($joined, 'releases/latest')) {
                return ['code' => 0, 'stdout' => '{"tag_name":"v99.1.0"}', 'stderr' => ''];
            }
            if (str_contains($joined, 'releases?per_page')) {
                return ['code' => 0, 'stdout' => json_encode([
                    ['tag' => 'v99.1.0', 'assets' => ['runnerdeck-v99.1.0.zip']],
                    ['tag' => 'v99.0.0', 'assets' => ['runnerdeck.rb']],
                ]), 'stderr' => ''];
            }
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });
        [$code, $out, $err] = $this->update(['yes' => true], 'windows');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('does not include the Windows installer yet', $out . $err);
        $this->assertStringContainsString('stays on', $out . $err);
        $this->assertSame([], $this->ran);
    }

    public function testHomebrewSkipsAReleaseThatHasNoFormula(): void
    {
        Shell::fake(function (array $cmd): array {
            $joined = implode(' ', $cmd);
            if (str_contains($joined, 'releases/latest')) {
                return ['code' => 0, 'stdout' => '{"tag_name":"v99.1.0"}', 'stderr' => ''];
            }
            if (str_contains($joined, 'releases?per_page')) {
                return ['code' => 0, 'stdout' => json_encode([
                    ['tag' => 'v99.1.0', 'assets' => ['runnerdeck-v99.1.0.zip']],
                    ['tag' => 'v99.0.0', 'assets' => ['runnerdeck.rb']],
                ]), 'stderr' => ''];
            }
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });
        [$code, $out] = $this->update(['yes' => true], 'brew');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('does not include the Homebrew formula yet', $out);
        $this->assertStringContainsString('Updating to 99.0.0', $out);
        $this->assertSame(['brew', 'upgrade', 'anikethts/runnerdeck/runnerdeck'], $this->ran[0]);
    }

    public function testHomebrewUpgradeUsesTheConfiguredFormula(): void
    {
        putenv('RUNNERDECK_BREW_FORMULA=runnerdeck-ci/local/runnerdeck');
        $this->latest('99.0.0');
        [$code] = $this->update(['yes' => true], 'brew');
        $this->assertSame(0, $code);
        $this->assertSame(['brew', 'upgrade', 'runnerdeck-ci/local/runnerdeck'], $this->ran[0]);
    }

    public function testHomebrewUpgradeRefusesAFormulaNameWithShellCharacters(): void
    {
        putenv('RUNNERDECK_BREW_FORMULA=runnerdeck;id');
        $this->latest('99.0.0');
        [$code, , $err] = $this->update(['yes' => true], 'brew');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('RUNNERDECK_BREW_FORMULA is not a formula name', $err);
        $this->assertSame([], $this->ran);
    }

    public function testAFailedReleaseListingKeepsThePublishedTag(): void
    {
        $downloaded = null;
        Shell::fake(function (array $cmd) use (&$downloaded): array {
            $joined = implode(' ', $cmd);
            if (str_contains($joined, 'releases/latest')) {
                return ['code' => 0, 'stdout' => '{"tag_name":"v99.0.0"}', 'stderr' => ''];
            }
            if (str_contains($joined, 'releases?per_page')) {
                return ['code' => 1, 'stdout' => '', 'stderr' => 'temporary failure'];
            }
            if (in_array('download', $cmd, true)) {
                $downloaded = $joined;
                $dir = $cmd[array_search('--dir', $cmd, true) + 1];
                $name = 'RunnerDeck-99.0.0-linux-all.deb';
                file_put_contents("$dir/$name", 'deb-bytes');
                file_put_contents("$dir/SHA256SUMS-linux-all", hash('sha256', 'deb-bytes') . "  $name\n");
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            return ['code' => 0, 'stdout' => 'verified', 'stderr' => ''];
        });
        [$code, $out] = $this->update(['yes' => true], 'deb');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('RunnerDeck 99.0.0 is available', $out);
        $this->assertStringNotContainsString('does not include', $out);
        $this->assertIsString($downloaded);
        $this->assertStringContainsString('v99.0.0', $downloaded);
    }

    public function testTheReleaseListingSkipsRowsThatAreNotInstallableVersions(): void
    {
        Shell::fake(function (array $cmd): array {
            $joined = implode(' ', $cmd);
            if (str_contains($joined, 'releases/latest')) {
                return ['code' => 0, 'stdout' => '{"tag_name":"v99.1.0"}', 'stderr' => ''];
            }
            if (str_contains($joined, 'releases?per_page')) {
                return ['code' => 0, 'stdout' => json_encode([
                    'not-a-release',
                    ['tag' => 'v99.2.0-RC1', 'assets' => ['runnerdeck.rb']],
                    ['tag' => 'v1.0.0', 'assets' => 'not-a-list'],
                    [
                        'tag' => 'v99.0.0',
                        'assets' => [99, 'runnerdeck-v99.0.0.zip', 'runnerdeck-v99.0.0.zip.sha256'],
                    ],
                ]), 'stderr' => ''];
            }
            if (in_array('download', $cmd, true)) {
                $dir = $cmd[array_search('--dir', $cmd, true) + 1];
                $name = 'runnerdeck-v99.0.0.zip';
                file_put_contents("$dir/$name", 'zip-bytes');
                file_put_contents("$dir/$name.sha256", hash('sha256', 'zip-bytes') . "  $name\n");
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            if (($cmd[0] ?? '') === 'unzip') {
                $dest = $cmd[array_search('-d', $cmd, true) + 1] . '/runnerdeck-v99.0.0';
                mkdir($dest, 0755, true);
                file_put_contents($dest . '/runnerdeck', "#!/bin/sh\n");
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            return ['code' => 0, 'stdout' => 'verified', 'stderr' => ''];
        });
        $root = $this->tmp() . '/share';
        mkdir($root, 0755, true);
        [$code, $out] = $this->update(['yes' => true], 'zip', '', 0, $root);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('does not include the release zip yet', $out);
        $this->assertStringContainsString('Updating to 99.0.0', $out);
    }

    public function testPackageGuardsRejectAnInstallTypeWithNoFiles(): void
    {
        $updater = new Updater(fopen('php://memory', 'w+'), fopen('php://memory', 'w+'), fopen('php://memory', 'r'));
        $hasPackage = new \ReflectionMethod($updater, 'hasPackage');
        $this->assertFalse($hasPackage->invoke(null, 'git', '1.2.3', ['runnerdeck.rb']));
        $gap = new \ReflectionMethod($updater, 'packageGap');
        $text = $gap->invoke($updater, 'git', '9.9.9', null, '1.0.0');
        $this->assertSame('RunnerDeck 9.9.9 does not include the package yet, so this copy stays on 1.0.0.', $text);
    }

    public function testJsonUpdateWithoutYesIsRefused(): void
    {
        $this->latest('99.0.0');
        [$code, $out] = $this->update(['json' => true], 'brew');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('--yes', json_decode($out, true)['message']);
        $this->assertSame([], $this->ran);
    }

    public function testACheckFailureIsReported(): void
    {
        Shell::fake(fn (array $cmd): array => ['code' => 1, 'stdout' => '', 'stderr' => 'offline']);
        [$code, , $err] = $this->update([]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('could not check for updates: offline', $err);
    }

    public function testDecliningThePromptChangesNothing(): void
    {
        $this->latest('99.0.0');
        [$code, $out] = $this->update([], 'brew', "n\n");
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Not updated.', $out);
        $this->assertSame([], $this->ran);
    }

    public function testNoAnswerCountsAsNo(): void
    {
        $this->latest('99.0.0');
        [, $out] = $this->update([], 'brew', '');
        $this->assertStringContainsString('Not updated.', $out);
        $this->assertSame([], $this->ran);
    }

    public function testBrewUpgradeRunsAfterYes(): void
    {
        $this->latest('99.0.0');
        [$code, $out] = $this->update([], 'brew', "y\n");
        $this->assertSame(0, $code);
        $this->assertSame([['brew', 'upgrade', 'anikethts/runnerdeck/runnerdeck']], $this->ran);
        $this->assertStringContainsString('Updated to RunnerDeck 99.0.0', $out);
    }

    public function testGitUpdateIsAFastForwardPullInTheCheckout(): void
    {
        $this->latest('99.0.0');
        $this->update(['yes' => true], 'git');
        $this->assertSame([['git', '-C', '/srv/rd', 'pull', '--ff-only']], $this->ran);
    }

    public function testAFailingCommandFailsTheUpdate(): void
    {
        $this->latest('99.0.0');
        [$code, $out, $err] = $this->update(['yes' => true], 'brew', '', 3);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('brew exited with 3', $err);
        $this->assertStringNotContainsString('Updated to', $out);
    }

    public function testDockerAndUnknownInstallsGetAdviceNotCommands(): void
    {
        $this->latest('99.0.0');
        [, $out] = $this->update(['yes' => true], 'docker');
        $this->assertStringContainsString('docker compose pull', $out);
        [, $out] = $this->update(['yes' => true], 'unknown');
        $this->assertStringContainsString('RUNNERDECK_INSTALL_METHOD', $out);
        $this->assertSame([], $this->ran);
    }

    public function testDebIsDownloadedVerifiedThenInstalled(): void
    {
        $this->latest('99.0.0', function (array $cmd): void {
            $dir = $cmd[array_search('--dir', $cmd, true) + 1];
            file_put_contents("$dir/RunnerDeck-99.0.0-linux-all.deb", 'deb-bytes');
            file_put_contents(
                "$dir/SHA256SUMS-linux-all",
                hash('sha256', 'deb-bytes') . "  RunnerDeck-99.0.0-linux-all.deb\n"
            );
        });
        [$code, $out] = $this->update(['yes' => true], 'deb');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Checksum matches.', $out);
        $this->assertSame(['sudo', 'apt-get', 'install', '-y'], array_slice($this->ran[0], 0, 4));
        $this->assertStringEndsWith('RunnerDeck-99.0.0-linux-all.deb', $this->ran[0][4]);
    }

    public function testRpmIsDownloadedVerifiedThenInstalledWithDnf(): void
    {
        $this->latest('99.0.0', function (array $cmd): void {
            $dir = $cmd[array_search('--dir', $cmd, true) + 1];
            file_put_contents("$dir/RunnerDeck-99.0.0-linux-all.rpm", 'rpm-bytes');
            file_put_contents(
                "$dir/SHA256SUMS-linux-all",
                hash('sha256', 'rpm-bytes') . "  RunnerDeck-99.0.0-linux-all.rpm\n"
                . str_repeat('0', 64) . "  RunnerDeck-99.0.0-linux-all.deb\n"
            );
        });
        [$code, $out] = $this->update(['yes' => true], 'rpm');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Checksum matches.', $out);
        $this->assertStringContainsString('then installs it with sudo dnf', $out);
        $this->assertSame(['sudo', 'dnf', 'install', '-y'], array_slice($this->ran[0], 0, 4));
        $this->assertStringEndsWith('RunnerDeck-99.0.0-linux-all.rpm', $this->ran[0][4]);
    }

    public function testRpmChecksumMismatchInstallsNothing(): void
    {
        $this->latest('99.0.0', function (array $cmd): void {
            $dir = $cmd[array_search('--dir', $cmd, true) + 1];
            file_put_contents("$dir/RunnerDeck-99.0.0-linux-all.rpm", 'tampered');
            file_put_contents(
                "$dir/SHA256SUMS-linux-all",
                hash('sha256', 'rpm-bytes') . "  RunnerDeck-99.0.0-linux-all.rpm\n"
            );
        });
        [$code, , $err] = $this->update(['yes' => true], 'rpm');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('nothing was installed', $err);
        $this->assertSame([], $this->ran);
    }

    public function testAReleaseWithOnlyADebStillSaysTheRpmIsMissing(): void
    {
        Shell::fake(function (array $cmd): array {
            $joined = implode(' ', $cmd);
            if (str_contains($joined, 'releases/latest')) {
                return ['code' => 0, 'stdout' => '{"tag_name":"v99.0.0"}', 'stderr' => ''];
            }
            if (str_contains($joined, 'releases?per_page')) {
                return ['code' => 0, 'stdout' => json_encode([
                    ['tag' => 'v99.0.0', 'assets' => ['RunnerDeck-99.0.0-linux-all.deb', 'SHA256SUMS-linux-all']],
                ]), 'stderr' => ''];
            }
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });
        [$code, $out] = $this->update(['yes' => true], 'rpm');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('does not include the RPM package yet', $out);
        $this->assertSame([], $this->ran);
    }

    public function testALocalAssetFolderIsCopiedAndDoesNotDownloadTheRelease(): void
    {
        $assets = $this->tmp();
        file_put_contents("$assets/RunnerDeck-99.0.0-linux-all.deb", 'deb-bytes');
        file_put_contents(
            "$assets/SHA256SUMS-linux-all",
            hash('sha256', 'deb-bytes') . "  RunnerDeck-99.0.0-linux-all.deb\n"
        );
        putenv('RUNNERDECK_UPDATE_ASSETS=' . $assets);
        $downloaded = false;
        Shell::fake(function (array $cmd) use (&$downloaded): array {
            if (in_array('download', $cmd, true)) {
                $downloaded = true;
            }
            return ['code' => 0, 'stdout' => json_encode(['tag_name' => 'v99.0.0']), 'stderr' => ''];
        });
        [$code, $out] = $this->update(['yes' => true], 'deb');
        $this->assertSame(0, $code);
        $this->assertFalse($downloaded);
        $this->assertStringContainsString('Copying RunnerDeck-99.0.0-linux-all.deb', $out);
        $this->assertStringContainsString('package came from a local folder', $out);
        $this->assertSame(['sudo', 'apt-get', 'install', '-y'], array_slice($this->ran[0], 0, 4));
    }

    public function testAMissingLocalAssetInstallsNothing(): void
    {
        $assets = $this->tmp();
        putenv('RUNNERDECK_UPDATE_ASSETS=' . $assets);
        $this->latest('99.0.0');
        [$code, , $err] = $this->update(['yes' => true], 'deb');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('is not in', $err);
        $this->assertSame([], $this->ran);
    }

    public function testRequireAttestationRefusesALocalAsset(): void
    {
        $assets = $this->tmp();
        file_put_contents("$assets/RunnerDeck-99.0.0-linux-all.deb", 'deb-bytes');
        file_put_contents(
            "$assets/SHA256SUMS-linux-all",
            hash('sha256', 'deb-bytes') . "  RunnerDeck-99.0.0-linux-all.deb\n"
        );
        putenv('RUNNERDECK_UPDATE_ASSETS=' . $assets);
        $this->latest('99.0.0');
        [$code, , $err] = $this->update(['yes' => true, 'require-attestation' => true], 'deb');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('package came from a local folder', $err);
        $this->assertSame([], $this->ran);
    }

    public function testAttestationIsVerifiedBeforeInstall(): void
    {
        Shell::fake(function (array $cmd): array {
            if (in_array('download', $cmd, true)) {
                $dir = $cmd[array_search('--dir', $cmd, true) + 1];
                file_put_contents("$dir/RunnerDeck-99.0.0-linux-all.deb", 'deb-bytes');
                file_put_contents(
                    "$dir/SHA256SUMS-linux-all",
                    hash('sha256', 'deb-bytes') . "  RunnerDeck-99.0.0-linux-all.deb\n"
                );
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            if (($cmd[0] ?? '') === 'which') {
                return ['code' => 0, 'stdout' => '/usr/bin/gh', 'stderr' => ''];
            }
            if (in_array('attestation', $cmd, true)) {
                return ['code' => 0, 'stdout' => "verified AnikethTS\n", 'stderr' => ''];
            }
            return ['code' => 0, 'stdout' => json_encode(['tag_name' => 'v99.0.0']), 'stderr' => ''];
        });
        [$code, $out] = $this->update(['yes' => true], 'deb');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('verified AnikethTS', $out);
        $this->assertSame(['sudo', 'apt-get', 'install', '-y'], array_slice($this->ran[0], 0, 4));
    }

    public function testAFailedAttestationInstallsNothing(): void
    {
        Shell::fake(function (array $cmd): array {
            if (in_array('download', $cmd, true)) {
                $dir = $cmd[array_search('--dir', $cmd, true) + 1];
                file_put_contents("$dir/RunnerDeck-99.0.0-linux-all.deb", 'deb-bytes');
                file_put_contents(
                    "$dir/SHA256SUMS-linux-all",
                    hash('sha256', 'deb-bytes') . "  RunnerDeck-99.0.0-linux-all.deb\n"
                );
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            if (($cmd[0] ?? '') === 'which') {
                return ['code' => 0, 'stdout' => '/usr/bin/gh', 'stderr' => ''];
            }
            if (in_array('attestation', $cmd, true)) {
                return ['code' => 1, 'stdout' => '', 'stderr' => 'no attestation'];
            }
            return ['code' => 0, 'stdout' => json_encode(['tag_name' => 'v99.0.0']), 'stderr' => ''];
        });
        [$code, , $err] = $this->update(['yes' => true], 'deb');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('attestation check failed', $err);
        $this->assertSame([], $this->ran);
    }

    public function testMissingGhSkipsTheAttestationCheck(): void
    {
        Shell::fake(function (array $cmd): array {
            if (in_array('download', $cmd, true)) {
                $dir = $cmd[array_search('--dir', $cmd, true) + 1];
                file_put_contents("$dir/RunnerDeck-99.0.0-linux-all.deb", 'deb-bytes');
                file_put_contents(
                    "$dir/SHA256SUMS-linux-all",
                    hash('sha256', 'deb-bytes') . "  RunnerDeck-99.0.0-linux-all.deb\n"
                );
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            if (($cmd[0] ?? '') === 'which') {
                return ['code' => 1, 'stdout' => '', 'stderr' => 'not found'];
            }
            return ['code' => 0, 'stdout' => json_encode(['tag_name' => 'v99.0.0']), 'stderr' => ''];
        });
        [$code, $out] = $this->update(['yes' => true], 'deb');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Attestation was not checked because gh is not installed.', $out);
        $this->assertCount(1, $this->ran);
    }

    public function testRequireAttestationFailsWhenGhIsMissing(): void
    {
        Shell::fake(function (array $cmd): array {
            if (in_array('download', $cmd, true)) {
                $dir = $cmd[array_search('--dir', $cmd, true) + 1];
                file_put_contents("$dir/RunnerDeck-99.0.0-linux-all.deb", 'deb-bytes');
                file_put_contents(
                    "$dir/SHA256SUMS-linux-all",
                    hash('sha256', 'deb-bytes') . "  RunnerDeck-99.0.0-linux-all.deb\n"
                );
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            if (($cmd[0] ?? '') === 'which') {
                return ['code' => 1, 'stdout' => '', 'stderr' => 'not found'];
            }
            return ['code' => 0, 'stdout' => json_encode(['tag_name' => 'v99.0.0']), 'stderr' => ''];
        });
        [$code, , $err] = $this->update(['yes' => true, 'require-attestation' => true], 'deb');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('gh is not installed', $err);
        $this->assertSame([], $this->ran);
    }

    public function testATamperedDownloadIsNeverInstalled(): void
    {
        $this->latest('99.0.0', function (array $cmd): void {
            $dir = $cmd[array_search('--dir', $cmd, true) + 1];
            file_put_contents("$dir/RunnerDeck-99.0.0-linux-all.deb", 'evil');
            file_put_contents(
                "$dir/SHA256SUMS-linux-all",
                hash('sha256', 'good') . "  RunnerDeck-99.0.0-linux-all.deb\n"
            );
        });
        [$code, , $err] = $this->update(['yes' => true], 'deb');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('nothing was installed', $err);
        $this->assertSame([], $this->ran);
    }

    public function testWindowsSetupOpensTheWizardAndCanInstallSilently(): void
    {
        $this->latest('99.0.0', function (array $cmd): void {
            $dir = $cmd[array_search('--dir', $cmd, true) + 1];
            $name = 'RunnerDeck-99.0.0-windows-x64-setup.exe';
            file_put_contents("$dir/$name", 'setup-bytes');
            file_put_contents("$dir/SHA256SUMS-windows-x64", hash('sha256', 'setup-bytes') . "  $name\n");
        });
        putenv('RUNNERDECK_UPDATE_SILENT');
        putenv('RUNNERDECK_UPDATE_DIR');
        try {
            [$code] = $this->update(['yes' => true], 'windows');
            $this->assertSame(0, $code);
            $this->assertCount(1, $this->ran[0]);
            $this->assertStringEndsWith('RunnerDeck-99.0.0-windows-x64-setup.exe', $this->ran[0][0]);

            putenv('RUNNERDECK_UPDATE_SILENT=1');
            putenv('RUNNERDECK_UPDATE_DIR=C:/RunnerDeck');
            [$code] = $this->update(['yes' => true], 'windows');
            $this->assertSame(0, $code);
            $this->assertContains('/VERYSILENT', $this->ran[0]);
            $this->assertContains('/SUPPRESSMSGBOXES', $this->ran[0]);
            $this->assertContains('/NORESTART', $this->ran[0]);
            $this->assertContains('/TASKS=', $this->ran[0]);
            $this->assertContains('/DIR=C:/RunnerDeck', $this->ran[0]);

            putenv('RUNNERDECK_UPDATE_DIR=C:/bad&dir');
            [$code] = $this->update(['yes' => true], 'windows');
            $this->assertSame(0, $code);
            $this->assertStringNotContainsString('/DIR=', implode(' ', $this->ran[0]));
        } finally {
            putenv('RUNNERDECK_UPDATE_SILENT');
            putenv('RUNNERDECK_UPDATE_DIR');
        }
    }

    public function testAFailedDownloadIsReported(): void
    {
        $this->latest('99.0.0', null, 1);
        [$code, , $err] = $this->update(['yes' => true], 'windows');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('download failed', $err);
        $this->assertSame([], $this->ran);
    }

    public function testWithoutAnInjectedRunnerCommandsRunOnTheRealTerminal(): void
    {
        $this->latest('99.0.0');
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $updater = new Updater($out, $err, fopen('php://memory', 'r'));
        $code = $updater->run(false, true, false, $this->tmp() . '/not-a-checkout', 'git');
        rewind($err);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('git exited with', (string) stream_get_contents($err));
    }

    public function testAShareFolderIsTheZipInstall(): void
    {
        $home = getenv('HOME');
        putenv('HOME=/home/someone');
        try {
            $this->assertSame(
                'zip',
                Updater::detectMethod('/home/someone/.local/share/runnerdeck', self::NO_FACTS)
            );
            $this->assertSame(
                'git',
                Updater::detectMethod('/home/someone/.local/share/runnerdeck', ['git' => true] + self::NO_FACTS)
            );
            $this->assertSame('unknown', Updater::detectMethod('/home/someone/src/RunnerDeck', self::NO_FACTS));
        } finally {
            putenv($home === false ? 'HOME' : 'HOME=' . $home);
        }
    }

    public function testZipUpdateCopiesTheReleaseAndKeepsLocalData(): void
    {
        $root = $this->tmp() . '/share';
        mkdir($root . '/storage', 0755, true);
        file_put_contents($root . '/.env', "KEEP=1\n");
        file_put_contents($root . '/storage/settings.json', '{"ok":true}');
        file_put_contents($root . '/VERSION', "2.1.0\n");

        Shell::fake(function (array $cmd): array {
            if (in_array('download', $cmd, true)) {
                $dir = $cmd[array_search('--dir', $cmd, true) + 1];
                $name = 'runnerdeck-v99.0.0.zip';
                file_put_contents($dir . '/' . $name, 'zip-bytes');
                file_put_contents(
                    $dir . '/' . $name . '.sha256',
                    hash('sha256', 'zip-bytes') . "  {$name}\n"
                );
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            if (($cmd[0] ?? '') === 'unzip') {
                $dest = $cmd[array_search('-d', $cmd, true) + 1] . '/runnerdeck-v99.0.0';
                mkdir($dest, 0755, true);
                file_put_contents($dest . '/runnerdeck', "#!/bin/sh\n");
                file_put_contents($dest . '/VERSION', "99.0.0\n");
                file_put_contents($dest . '/.env', "FROMZIP=1\n");
                mkdir($dest . '/storage', 0755, true);
                file_put_contents($dest . '/storage/settings.json', '{}');
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            return ['code' => 0, 'stdout' => '{"tag_name":"v99.0.0"}', 'stderr' => ''];
        });

        [$code, $out] = $this->update(['yes' => true], 'zip', '', 0, $root);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Checksum matches.', $out);
        $this->assertSame('99.0.0', trim((string) file_get_contents($root . '/VERSION')));
        $this->assertSame("KEEP=1\n", (string) file_get_contents($root . '/.env'));
        $this->assertSame('{"ok":true}', (string) file_get_contents($root . '/storage/settings.json'));
        $this->assertSame([$root . '/runnerdeck', 'install', '--force'], $this->ran[0]);
    }

    public function testAZipDownloadFailureInstallsNothing(): void
    {
        $this->latest('99.0.0', null, 1);
        [$code, , $err] = $this->update(['yes' => true], 'zip');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('download failed', $err);
        $this->assertSame([], $this->ran);
    }

    public function testAFailedUnzipInstallsNothing(): void
    {
        Shell::fake(function (array $cmd): array {
            if (in_array('download', $cmd, true)) {
                $dir = $cmd[array_search('--dir', $cmd, true) + 1];
                file_put_contents($dir . '/unpacked', 'not-a-directory');
                $name = 'runnerdeck-v99.0.0.zip';
                file_put_contents($dir . '/' . $name, 'zip-bytes');
                file_put_contents($dir . '/' . $name . '.sha256', hash('sha256', 'zip-bytes') . "  {$name}\n");
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            return ['code' => 0, 'stdout' => '{"tag_name":"v99.0.0"}', 'stderr' => ''];
        });
        [$code, , $err] = $this->update(['yes' => true], 'zip');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('could not unpack the release', $err);
        $this->assertSame([], $this->ran);

        Shell::fake(function (array $cmd): array {
            if (in_array('download', $cmd, true)) {
                $dir = $cmd[array_search('--dir', $cmd, true) + 1];
                $name = 'runnerdeck-v99.0.0.zip';
                file_put_contents($dir . '/' . $name, 'zip-bytes');
                file_put_contents($dir . '/' . $name . '.sha256', hash('sha256', 'zip-bytes') . "  {$name}\n");
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            if (($cmd[0] ?? '') === 'unzip') {
                return ['code' => 1, 'stdout' => '', 'stderr' => ''];
            }
            return ['code' => 0, 'stdout' => '{"tag_name":"v99.0.0"}', 'stderr' => ''];
        });
        [$code, , $err] = $this->update(['yes' => true], 'zip');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('unzip failed', $err);
    }

    public function testAZipThatCannotBeCopiedInstallsNothing(): void
    {
        $parent = $this->tmp();
        file_put_contents($parent . '/blocked', 'x');
        Shell::fake(function (array $cmd): array {
            if (in_array('download', $cmd, true)) {
                $dir = $cmd[array_search('--dir', $cmd, true) + 1];
                $name = 'runnerdeck-v99.0.0.zip';
                file_put_contents($dir . '/' . $name, 'zip-bytes');
                file_put_contents($dir . '/' . $name . '.sha256', hash('sha256', 'zip-bytes') . "  {$name}\n");
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            if (($cmd[0] ?? '') === 'unzip') {
                $src = $cmd[array_search('-d', $cmd, true) + 1] . '/runnerdeck-v99.0.0';
                mkdir($src, 0755, true);
                file_put_contents($src . '/runnerdeck', "#!/bin/sh\n");
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            return ['code' => 0, 'stdout' => '{"tag_name":"v99.0.0"}', 'stderr' => ''];
        });
        [$code, , $err] = $this->update(['yes' => true], 'zip', '', 0, $parent . '/blocked/runnerdeck');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('could not copy the new release', $err);
        $this->assertSame([], $this->ran);
    }

    public function testCopyOverKeepsNestedFilesAndReportsFailures(): void
    {
        $src = $this->tmp() . '/src';
        $dest = $this->tmp() . '/dest';
        mkdir($src . '/app', 0755, true);
        file_put_contents($src . '/app/cli.php', '<?php ');
        mkdir($dest, 0755, true);
        $this->assertTrue(Updater::copyOver($src, $dest));
        $this->assertSame('<?php ', (string) file_get_contents($dest . '/app/cli.php'));
        file_put_contents($src . '/run.sh', "#!/bin/sh\n");
        chmod($src . '/run.sh', 0755);
        file_put_contents($dest . '/run.sh', "old\n");
        chmod($dest . '/run.sh', 0644);
        $this->assertTrue(Updater::copyOver($src, $dest));
        $this->assertTrue(is_executable($dest . '/run.sh'));

        $this->assertFalse(Updater::copyOver($src . '/app/cli.php', $dest));

        $blocked = $this->tmp() . '/file';
        file_put_contents($blocked, 'x');
        $this->assertFalse(Updater::copyOver($src, $blocked . '/child'));

        $destFile = $this->tmp() . '/dest-file';
        mkdir($destFile, 0755, true);
        file_put_contents($destFile . '/app', 'was-a-file');
        $nested = $this->tmp() . '/nested-src';
        mkdir($nested . '/app', 0755, true);
        file_put_contents($nested . '/app/inside', 'y');
        $this->assertFalse(Updater::copyOver($nested, $destFile));

        mkdir($dest . '/app-file', 0755, true);
        file_put_contents($src . '/app-file', 'file');
        $this->assertFalse(Updater::copyOver($src, $dest));

        stream_wrapper_register('rdblock', BlockingPath::class);
        try {
            $this->assertFalse(Updater::copyOver('rdblock://src', $dest));

            $one = $this->tmp() . '/one';
            mkdir($one, 0755, true);
            file_put_contents($one . '/a.txt', 'new');
            BlockingPath::$mode = 'unlink';
            $this->assertFalse(Updater::copyOver($one, 'rdblock://dest'));

            BlockingPath::$mode = 'copy';
            $this->assertFalse(Updater::copyOver($one, 'rdblock://dest'));
        } finally {
            stream_wrapper_unregister('rdblock');
            BlockingPath::$mode = 'scandir';
        }
    }

    public function testAnEmptyHomeIsNotAZipInstall(): void
    {
        $home = getenv('HOME');
        putenv('HOME=');
        try {
            $this->assertSame('unknown', Updater::detectMethod('/.local/share/runnerdeck', self::NO_FACTS));
        } finally {
            putenv($home === false ? 'HOME' : 'HOME=' . $home);
        }
    }

    public function testRemoveDirIgnoresAMissingPath(): void
    {
        $file = $this->tmp() . '/plain-file';
        file_put_contents($file, 'keep');
        $updater = new Updater(fopen('php://memory', 'w+'), fopen('php://memory', 'w+'), fopen('php://memory', 'r'));
        $remove = new \ReflectionMethod($updater, 'removeDir');
        $remove->invoke($updater, $file);
        $this->assertSame('keep', (string) file_get_contents($file));
    }

    public function testAZipWithTheWrongLayoutInstallsNothing(): void
    {
        Shell::fake(function (array $cmd): array {
            if (in_array('download', $cmd, true)) {
                $dir = $cmd[array_search('--dir', $cmd, true) + 1];
                $name = 'runnerdeck-v99.0.0.zip';
                file_put_contents($dir . '/' . $name, 'zip-bytes');
                file_put_contents($dir . '/' . $name . '.sha256', hash('sha256', 'zip-bytes') . "  {$name}\n");
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            if (($cmd[0] ?? '') === 'unzip') {
                $dest = $cmd[array_search('-d', $cmd, true) + 1];
                mkdir($dest . '/other', 0755, true);
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            return ['code' => 0, 'stdout' => '{"tag_name":"v99.0.0"}', 'stderr' => ''];
        });

        [$code, , $err] = $this->update(['yes' => true], 'zip');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('unexpected archive layout', $err);
        $this->assertSame([], $this->ran);
    }

    public function testApplyRefusesInstallTypesWithoutADownload(): void
    {
        $err = fopen('php://memory', 'w+');
        $updater = new Updater(fopen('php://memory', 'w+'), $err, fopen('php://memory', 'r'));
        $apply = new \ReflectionMethod($updater, 'apply');
        $this->assertSame(1, $apply->invoke($updater, 'unknown', '9.9.9', '/srv/rd'));
        rewind($err);
        $text = (string) stream_get_contents($err);
        $this->assertStringContainsString('cannot update an install of type unknown', $text);
    }

    private function tmp(): string
    {
        $dir = sys_get_temp_dir() . '/runnerdeck-updater-' . uniqid();
        mkdir($dir, 0700, true);
        return $dir;
    }

    /** @param null|callable(list<string>): void $onDownload */
    private function latest(string $version, ?callable $onDownload = null, int $downloadCode = 0): void
    {
        Shell::fake(function (array $cmd) use ($version, $onDownload, $downloadCode): array {
            if (in_array('release', $cmd, true) && in_array('download', $cmd, true)) {
                if ($onDownload !== null && $downloadCode === 0) {
                    $onDownload($cmd);
                }
                return ['code' => $downloadCode, 'stdout' => '', 'stderr' => $downloadCode ? 'HTTP 404' : ''];
            }
            return ['code' => 0, 'stdout' => json_encode(['tag_name' => "v{$version}"]), 'stderr' => ''];
        });
    }

    /**
     * @param array<string, mixed> $flags check, yes, json
     * @return array{0: int, 1: string, 2: string}
     */
    private function update(
        array $flags,
        string $method = 'brew',
        string $input = '',
        int $commandCode = 0,
        string $root = '/srv/rd'
    ): array {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $in = fopen('php://memory', 'w+');
        fwrite($in, $input);
        rewind($in);
        $this->ran = [];
        $updater = new Updater($out, $err, $in, function (array $cmd) use ($commandCode): int {
            $this->ran[] = $cmd;
            return $commandCode;
        });
        $code = $updater->run(
            isset($flags['check']),
            isset($flags['yes']),
            isset($flags['json']),
            $root,
            $method,
            isset($flags['require-attestation'])
        );
        rewind($out);
        rewind($err);
        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }
}

/** A path whose directory listing, unlink, or copy always fails, including for root. */
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- stream-wrapper method names are fixed.
final class BlockingPath
{
    public $context;
    public static string $mode = 'scandir';

    public function url_stat(string $path, int $flags): array|false
    {
        $name = basename(str_replace('\\', '/', $path));
        $directory = $name === 'src' || $name === 'dest';
        if (!$directory && self::$mode === 'copy') {
            return false;
        }
        return [
            'mode' => $directory ? 040755 : 0100644,
            'size' => 0,
            'mtime' => 0,
            'atime' => 0,
            'ctime' => 0,
        ];
    }

    public function dir_opendir(string $path, int $options): bool
    {
        return false;
    }

    public function unlink(string $path): bool
    {
        return false;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        return false;
    }
}
