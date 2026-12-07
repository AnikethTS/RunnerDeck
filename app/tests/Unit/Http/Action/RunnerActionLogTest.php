<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Action;

use PHPUnit\Framework\TestCase;
use RunnerDeck\Http\Action\Runners as A;
use Tests\Support\HttpActionHarness;

final class RunnerActionLogTest extends TestCase
{
    use HttpActionHarness;

    protected function setUp(): void
    {
        $this->setUpHttp();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_X_RUNNERDECK_SOURCE']);
        $this->tearDownHttp();
    }

    public function testStopWritesOneLineWithTheRunnerAndTheApiSource(): void
    {
        $this->slot('runner-1');

        $res = $this->call(A\StopAction::class, [
            'runner' => 'runner-1',
            'force' => '1',
            'token' => 'session-token-value',
        ]);

        $this->assertSame(200, $res['status']);
        $log = $this->logText();
        $this->assertStringContainsString('runner.stop', $log);
        $this->assertStringContainsString('runner-1 stop (api)', $log);
        $this->assertStringNotContainsString('session-token-value', $log);
    }

    public function testStartFromTheDashboardNamesThatSource(): void
    {
        $this->slot('runner-1');
        $_SERVER['HTTP_X_RUNNERDECK_SOURCE'] = 'dashboard';

        $this->call(A\StartAction::class, ['runner' => 'runner-1']);

        $this->assertStringContainsString('runner-1 start (dashboard)', $this->logText());
    }

    public function testABulkStopIsOneLineWithTheCountAndTheIds(): void
    {
        $this->slot('runner-1');
        $this->slot('runner-2');

        $this->call(A\BulkStopAction::class, ['runners' => 'runner-1,runner-2', 'force' => '1']);

        $log = $this->logText();
        $this->assertSame(1, substr_count($log, 'runner.stop'));
        $this->assertStringContainsString('2 stop: runner-1, runner-2 (api)', $log);
    }

    public function testARefusedStopIsNotLogged(): void
    {
        $this->slot('runner-1');
        $this->ghRunners([['id' => 1, 'name' => 'acme-1', 'busy' => true]]);

        $res = $this->call(A\StopAction::class, ['runner' => 'runner-1']);

        $this->assertSame(409, $res['status']);
        $this->assertStringNotContainsString('runner.stop', $this->logText());
    }

    private function logText(): string
    {
        $file = dirname((string) getenv('RUNNERDECK_SETTINGS_FILE')) . '/runnerdeck.log';
        return is_file($file) ? (string) file_get_contents($file) : '';
    }
}
