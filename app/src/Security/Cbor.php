<?php

declare(strict_types=1);

namespace RunnerDeck\Security;

/** Minimal CBOR decoder for WebAuthn attestation objects and COSE keys. */
final class Cbor
{
    /**
     * @return mixed
     */
    public static function decode(string $bin)
    {
        $offset = 0;
        $value = self::read($bin, $offset);
        return $value;
    }

    /**
     * @return mixed
     */
    private static function read(string $bin, int &$offset)
    {
        if ($offset >= strlen($bin)) {
            throw new \RuntimeException('truncated CBOR');
        }
        $byte = ord($bin[$offset]);
        $offset++;
        $major = $byte >> 5;
        $info = $byte & 31;
        $len = self::length($bin, $offset, $info);
        return match ($major) {
            0 => $len,
            1 => -1 - $len,
            2 => self::bytes($bin, $offset, $len),
            3 => self::bytes($bin, $offset, $len),
            4 => self::list($bin, $offset, $len),
            5 => self::map($bin, $offset, $len),
            7 => self::simple($info, $len),
            default => throw new \RuntimeException('unsupported CBOR type'),
        };
    }

    private static function length(string $bin, int &$offset, int $info): int
    {
        if ($info < 24) {
            return $info;
        }
        $size = match ($info) {
            24 => 1,
            25 => 2,
            26 => 4,
            27 => 8,
            default => throw new \RuntimeException('unsupported CBOR length'),
        };
        if ($offset + $size > strlen($bin)) {
            throw new \RuntimeException('truncated CBOR length');
        }
        $chunk = substr($bin, $offset, $size);
        $offset += $size;
        $value = 0;
        for ($i = 0; $i < $size; $i++) {
            $value = ($value << 8) | ord($chunk[$i]);
        }
        return $value;
    }

    private static function bytes(string $bin, int &$offset, int $len): string
    {
        if ($len < 0 || $offset + $len > strlen($bin)) {
            throw new \RuntimeException('truncated CBOR bytes');
        }
        $out = substr($bin, $offset, $len);
        $offset += $len;
        return $out;
    }

    /** @return list<mixed> */
    private static function list(string $bin, int &$offset, int $len): array
    {
        $out = [];
        for ($i = 0; $i < $len; $i++) {
            $out[] = self::read($bin, $offset);
        }
        return $out;
    }

    /** @return array<int|string, mixed> */
    private static function map(string $bin, int &$offset, int $len): array
    {
        $out = [];
        for ($i = 0; $i < $len; $i++) {
            $key = self::read($bin, $offset);
            if (!is_int($key) && !is_string($key)) {
                throw new \RuntimeException('unsupported CBOR map key');
            }
            $out[$key] = self::read($bin, $offset);
        }
        return $out;
    }

    private static function simple(int $info, int $len): mixed
    {
        if ($info < 24) {
            return match ($info) {
                20 => false,
                21 => true,
                22 => null,
                default => throw new \RuntimeException('unsupported CBOR simple value'),
            };
        }
        return match ($len) {
            20 => false,
            21 => true,
            22 => null,
            default => throw new \RuntimeException('unsupported CBOR simple value'),
        };
    }
}
