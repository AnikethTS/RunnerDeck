<?php

declare(strict_types=1);

namespace Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use RunnerDeck\Cli\Dashboard;

final class DashboardTest extends TestCase
{
    public function testOpenAndPortAreDashboardStarts(): void
    {
        $this->assertTrue(Dashboard::wants(['--open']));
        $this->assertTrue(Dashboard::wants(['run', '--open']));
        $this->assertTrue(Dashboard::wants(['run', '8091']));
        $this->assertTrue(Dashboard::wants(['8091']));
        $this->assertFalse(Dashboard::wants([]));
        $this->assertFalse(Dashboard::wants(['list']));
        $this->assertFalse(Dashboard::wants(['--help']));
    }

    public function testParseReadsOpenAndPort(): void
    {
        $this->assertSame(['open' => true, 'port' => '8090'], Dashboard::parse(['--open']));
        $this->assertSame(['open' => true, 'port' => '8091'], Dashboard::parse(['run', '--open', '8091']));
        $this->assertSame(['open' => false, 'port' => '9000'], Dashboard::parse(['run', '9000']));
        $this->assertSame(['open' => false, 'port' => '8090'], Dashboard::parse(['run']));
        $this->assertSame('unknown option --json', Dashboard::parse(['--open', '--json']));
    }
}
