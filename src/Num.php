<?php

namespace App;

/**
 * 大数与单位换算。
 *
 * 链上金额可能超过 PHP 的 int，所以全程用字符串 + gmp/bcmath，
 * 绝不能用 (int) 或浮点，否则大额会算错。
 *
 *   最小单位（sun / 代币的原始整数） ←→ 人类可读（TRX / 代币面值）
 *   TRX 有 6 位小数：1 TRX = 1,000,000 sun（以太坊是 18 位：1 ETH = 10^18 wei）
 */
class Num
{
    /** 去掉 0x 前缀 */
    public static function strip0x(string $s): string
    {
        return (strlen($s) >= 2 && substr($s, 0, 2) === '0x') ? substr($s, 2) : $s;
    }

    /** 16 进制（可带 0x） -> 10 进制字符串 */
    public static function hexToDec(string $hex): string
    {
        $hex = self::strip0x($hex);
        if ($hex === '') {
            return '0';
        }
        return gmp_strval(gmp_init($hex, 16), 10);
    }

    /** 10 进制字符串 -> 16 进制（带 0x） */
    public static function decToHex(string $dec): string
    {
        return '0x' . gmp_strval(gmp_init($dec, 10), 16);
    }

    /** 原始整数 -> 人类可读，如 sun -> TRX（decimals=6） */
    public static function fromUnits(string $raw, int $decimals): string
    {
        $s = bcdiv($raw, bcpow('10', (string) $decimals), $decimals);
        if (strpos($s, '.') !== false) {
            $s = rtrim(rtrim($s, '0'), '.');
        }
        return $s;
    }

    /** 人类可读 -> 原始整数，如 "1.5" TRX -> "1500000" sun */
    public static function toUnits(string $human, int $decimals): string
    {
        return bcmul($human, bcpow('10', (string) $decimals), 0);
    }
}
