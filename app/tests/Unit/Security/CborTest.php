<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use RunnerDeck\Security\Cbor;

final class CborTest extends TestCase
{
    public function testDecodesTheTypesWebAuthnUses(): void
    {
        $this->assertSame(0, Cbor::decode("\x00"));
        $this->assertSame(23, Cbor::decode("\x17"));
        $this->assertSame(24, Cbor::decode("\x18\x18"));
        $this->assertSame(256, Cbor::decode("\x19\x01\x00"));
        $this->assertSame(-1, Cbor::decode("\x20"));
        $this->assertSame(-7, Cbor::decode("\x26"));
        $this->assertSame('ab', Cbor::decode("\x42ab"));
        $this->assertSame('fmt', Cbor::decode("\x63fmt"));
        $this->assertSame([1, 2], Cbor::decode("\x82\x01\x02"));
        $this->assertSame(['fmt' => 'none'], Cbor::decode("\xa1\x63fmt\x64none"));
        $this->assertSame([1 => 2, -1 => 1], Cbor::decode("\xa2\x01\x02\x20\x01"));
        $this->assertFalse(Cbor::decode("\xf4"));
        $this->assertTrue(Cbor::decode("\xf5"));
        $this->assertNull(Cbor::decode("\xf6"));
    }

    public function testRejectsTruncatedAndUnsupportedInput(): void
    {
        $this->expectException(\RuntimeException::class);
        Cbor::decode('');
    }

    public function testRejectsAnUnsupportedMajorType(): void
    {
        $this->expectException(\RuntimeException::class);
        Cbor::decode("\xc0");
    }

    public function testRejectsATruncatedLength(): void
    {
        $this->expectException(\RuntimeException::class);
        Cbor::decode("\x18");
    }

    public function testRejectsTruncatedBytes(): void
    {
        $this->expectException(\RuntimeException::class);
        Cbor::decode("\x42a");
    }

    public function testDecodesFourAndEightByteLengths(): void
    {
        $this->assertSame(256, Cbor::decode("\x1a\x00\x00\x01\x00"));
        $this->assertSame(1, Cbor::decode("\x1b\x00\x00\x00\x00\x00\x00\x00\x01"));
    }

    public function testRejectsAnUnsupportedLength(): void
    {
        $this->expectException(\RuntimeException::class);
        Cbor::decode("\x1c");
    }

    public function testRejectsANonScalarMapKey(): void
    {
        $this->expectException(\RuntimeException::class);
        Cbor::decode("\xa1\x80\x00");
    }

    public function testDecodesSimpleValuesWithAnExtraByte(): void
    {
        $this->assertFalse(Cbor::decode("\xf8\x14"));
        $this->assertTrue(Cbor::decode("\xf8\x15"));
        $this->assertNull(Cbor::decode("\xf8\x16"));
    }

    public function testRejectsAnUnsupportedSimpleValueWithAnExtraByte(): void
    {
        $this->expectException(\RuntimeException::class);
        Cbor::decode("\xf8\x00");
    }
}
