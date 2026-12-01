<?php

namespace App;

/**
 * Base58Check 编码（和比特币地址同一套）。
 *
 * Base58 = 去掉了容易看错的 0 O I l 四个字符的 58 进制，适合人手抄。
 * Check  = 末尾再接 4 字节校验和：sha256(sha256(数据)) 的前 4 字节。
 *          抄错一位，校验和就对不上，钱包能当场发现，不会转到一个错地址。
 *
 *   T 地址 = Base58( 0x41 + 20 字节 + 校验和 4 字节 )   共 25 字节 → 34 个字符
 */
class Base58
{
    private const ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    /** 二进制 -> Base58 */
    public static function encode(string $bin): string
    {
        $num = gmp_init(bin2hex($bin) ?: '0', 16);
        $out = '';
        while (gmp_cmp($num, 0) > 0) {
            [$num, $rem] = gmp_div_qr($num, 58);
            $out = self::ALPHABET[gmp_intval($rem)] . $out;
        }
        // 开头每个 0x00 字节写成一个 '1'（不然转成大数时会丢掉）
        for ($i = 0; $i < strlen($bin) && $bin[$i] === "\x00"; $i++) {
            $out = '1' . $out;
        }
        return $out;
    }

    /** Base58 -> 二进制 */
    public static function decode(string $str): string
    {
        $num = gmp_init(0);
        for ($i = 0; $i < strlen($str); $i++) {
            $p = strpos(self::ALPHABET, $str[$i]);
            if ($p === false) {
                throw new \InvalidArgumentException("Base58 里不该出现的字符: {$str[$i]}");
            }
            $num = gmp_add(gmp_mul($num, 58), $p);
        }
        $hex = gmp_cmp($num, 0) > 0 ? gmp_strval($num, 16) : '';
        if (strlen($hex) % 2) {
            $hex = '0' . $hex;
        }
        $lead = strspn($str, '1');
        return str_repeat("\x00", $lead) . hex2bin($hex);
    }

    /** 校验和：sha256(sha256(数据)) 前 4 字节 */
    public static function checksum(string $bin): string
    {
        return substr(hash('sha256', hash('sha256', $bin, true), true), 0, 4);
    }

    public static function checkEncode(string $bin): string
    {
        return self::encode($bin . self::checksum($bin));
    }

    public static function checkDecode(string $str): string
    {
        $bin = self::decode($str);
        if (strlen($bin) < 5) {
            throw new \InvalidArgumentException("太短，不是 Base58Check: {$str}");
        }
        $data = substr($bin, 0, -4);
        if (!hash_equals(self::checksum($data), substr($bin, -4))) {
            throw new \InvalidArgumentException("校验和不对（可能抄错了一位）: {$str}");
        }
        return $data;
    }
}
