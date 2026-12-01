<?php

namespace App;

use kornrunner\Keccak;

/**
 * Tron 地址的几种写法，以及它们和以太坊地址的关系。
 *
 * 推导过程和以太坊前半段完全一样：
 *   公钥(去掉 04 前缀的 64 字节) --keccak256 取后 20 字节--> 地址主体
 *
 * 区别只在「怎么写出来」：
 *   以太坊：0x + 20 字节                                   0x928c9af0…4d21
 *   Tron  ：41 + 20 字节（hex 写法，节点 API 常用）           41928c9af0…4d21
 *           再做 Base58Check 编码（给人看的写法）             TPL66VK2gC…UZY
 *
 * 所以同一个私钥：Tron 地址和以太坊地址是「同 20 个字节，换了个写法」。
 */
class Address
{
    /** Tron 主网和测试网地址的版本字节都是 0x41，Base58 之后就是开头的 T */
    public const PREFIX = '41';

    /** 20 字节地址主体(hex) -> 41 开头的 hex 地址 */
    public static function bodyToHex(string $body): string
    {
        return self::PREFIX . strtolower(Num::strip0x($body));
    }

    /** 41… hex 地址 -> T… Base58 地址 */
    public static function hexToBase58(string $hex): string
    {
        $hex = strtolower(Num::strip0x($hex));
        if (!preg_match('/^41[0-9a-f]{40}$/', $hex)) {
            throw new \InvalidArgumentException("不是 41 开头的 21 字节 hex 地址: {$hex}");
        }
        return Base58::checkEncode(hex2bin($hex));
    }

    /** T… Base58 地址 -> 41… hex 地址（校验和不对会抛异常） */
    public static function base58ToHex(string $addr): string
    {
        $bin = Base58::checkDecode($addr);
        if (strlen($bin) !== 21 || $bin[0] !== "\x41") {
            throw new \InvalidArgumentException("不是 Tron 地址（应为 21 字节、0x41 开头）: {$addr}");
        }
        return bin2hex($bin);
    }

    /** 是不是合法的 T… 地址（格式 + 校验和） */
    public static function isValid(string $addr): bool
    {
        if (!preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $addr)) {
            return false;
        }
        try {
            self::base58ToHex($addr);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** 41… hex 地址 -> 同 20 字节的以太坊写法（EIP-55 大小写校验和） */
    public static function hexToEvm(string $hex): string
    {
        $body = substr(strtolower(Num::strip0x($hex)), 2);
        $hash = Keccak::hash($body, 256);
        $ret  = '0x';
        for ($i = 0; $i < 40; $i++) {
            $ret .= (hexdec($hash[$i]) >= 8) ? strtoupper($body[$i]) : $body[$i];
        }
        return $ret;
    }
}
