<?php

declare(strict_types=1);

namespace Tests\Unit\Configuration;

use PHPUnit\Framework\TestCase;
use RunnerDeck\Configuration\Targets;

final class TargetsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/runnerdeck-targets-' . uniqid();
        mkdir($this->dir, 0700, true);
        putenv('RUNNERDECK_SCOPE=org');
        putenv('RUNNERDECK_ORG=acme');
        putenv('RUNNERDECK_REPO');
        putenv('RUNNERDECK_TARGETS');
    }

    protected function tearDown(): void
    {
        putenv('RUNNERDECK_SCOPE');
        putenv('RUNNERDECK_ORG');
        putenv('RUNNERDECK_REPO');
        putenv('RUNNERDECK_TARGETS');
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testTheDefaultTargetIsTheConfiguredOrgOrRepo(): void
    {
        $this->assertSame('acme', Targets::defaultId());
        $this->assertSame(['acme'], Targets::all());
        $this->assertSame('orgs/acme', Targets::accountBase('acme'));

        putenv('RUNNERDECK_SCOPE=repo');
        putenv('RUNNERDECK_REPO=acme/app');
        $this->assertSame('acme/app', Targets::defaultId());
        $this->assertSame('repos/acme/app', Targets::accountBase('acme/app'));
        $this->assertSame('https://github.com/acme/app', Targets::registrationUrl('acme/app'));
    }

    public function testExtraTargetsAreParsedAndASlotFallsBackToTheDefault(): void
    {
        $this->assertSame(['widgets', 'acme/app'], Targets::parse('widgets, acme/app, widgets'));
        $this->assertNull(Targets::parse('not a target'));
        putenv('RUNNERDECK_TARGETS=widgets,acme/app');
        $this->assertSame(['acme', 'widgets', 'acme/app'], Targets::all());
        $this->assertTrue(Targets::known('acme/app'));
        $this->assertFalse(Targets::known('other'));

        $this->assertSame('acme', Targets::forSlot($this->dir));
        Targets::setForSlot($this->dir, 'acme/app');
        $this->assertSame('acme/app', Targets::forSlot($this->dir));
    }

    public function testSavingSettingsKeepsExtraTargets(): void
    {
        putenv('RUNNERDECK_SETTINGS_FILE=' . $this->dir . '/settings.json');
        $saved = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'targets' => 'widgets, acme/app',
        ]);
        $this->assertTrue($saved['ok'], $saved['message']);
        $this->assertSame(
            'widgets,acme/app',
            \RunnerDeck\Configuration\Settings::load()['RUNNERDECK_TARGETS']
        );
        $bad = \RunnerDeck\Http\Action\Administration\SaveSettingsAction::save([
            'scope' => 'org',
            'org' => 'acme',
            'targets' => 'not a target',
        ]);
        $this->assertFalse($bad['ok']);
        putenv('RUNNERDECK_SETTINGS_FILE');
    }
}
