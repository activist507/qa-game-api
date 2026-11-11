<?php

namespace App\Support;

use InvalidArgumentException;

/** Base58 (Bitcoin alphabet), which is how Solana writes wallet addresses and keys. */
class Base58
{
    private const ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    public static function decode(string $input): string
    {
        if ($input === '') {
            return '';
        }

        $bytes = [0];
        $length = strlen($input);

        for ($i = 0; $i < $length; $i++) {
            $carry = strpos(self::ALPHABET, $input[$i]);
            if ($carry === false) {
                throw new InvalidArgumentException('Invalid base58 character.');
            }
            foreach ($bytes as $j => $byte) {
                $carry += $byte * 58;
                $bytes[$j] = $carry & 0xFF;
                $carry >>= 8;
            }
            while ($carry > 0) {
                $bytes[] = $carry & 0xFF;
                $carry >>= 8;
            }
        }

        // Drop the high-order zero we started with (and any other), then restore one zero byte per leading "1".
        while (count($bytes) > 0 && end($bytes) === 0) {
            array_pop($bytes);
        }
        for ($i = 0; $i < $length && $input[$i] === '1'; $i++) {
            $bytes[] = 0;
        }

        return pack('C*', ...array_reverse($bytes));
    }

    public static function encode(string $data): string
    {
        if ($data === '') {
            return '';
        }

        $digits = [0];
        $length = strlen($data);

        for ($i = 0; $i < $length; $i++) {
            $carry = ord($data[$i]);
            foreach ($digits as $j => $digit) {
                $carry += $digit << 8;
                $digits[$j] = $carry % 58;
                $carry = intdiv($carry, 58);
            }
            while ($carry > 0) {
                $digits[] = $carry % 58;
                $carry = intdiv($carry, 58);
            }
        }

        $out = '';
        for ($i = 0; $i < $length && $data[$i] === "\0"; $i++) {
            $out .= '1';
        }
        foreach (array_reverse($digits) as $digit) {
            $out .= self::ALPHABET[$digit];
        }

        return $out;
    }
}
