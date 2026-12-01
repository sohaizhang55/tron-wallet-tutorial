<?php

namespace App;

use Elliptic\EC;
use kornrunner\Keccak;

/**
 * 钱包 = 一对 secp256k1 密钥 + 从公钥推出来的地址。
 *
 * 和以太坊用的是同一条曲线、同一种哈希，所以前半段一模一样；
 * 只是最后多了「加 41 前缀 + Base58Check」这一步（见 Address.php）。
 *
 *   私钥(随机 32 字节) --EC--> 公钥 --keccak256 取后20字节--> 地址主体
 *                                                          ├─ 0x + 主体        以太坊地址
 *                                                          └─ 41 + 主体 → Base58  Tron 地址 T…
 *
 * 建钱包是纯本地离线计算，不连节点；地址在链上第一次收到 TRX 时才「激活」。
 */
class Wallet
{
    public string $privateKey; // 64 位 16 进制，不带 0x
    public string $address;    // T… Base58 地址（给人看、给钱包用）
    public string $hex;        // 41… hex 地址（节点 API 常用）

    private function __construct(string $priv, string $hex)
    {
        $this->privateKey = $priv;
        $this->hex        = $hex;
        $this->address    = Address::hexToBase58($hex);
    }

    /** 随机生成一个新钱包 */
    public static function create(): self
    {
        $priv = (new EC('secp256k1'))->genKeyPair()->getPrivate('hex');
        return self::fromPrivateKey(str_pad($priv, 64, '0', STR_PAD_LEFT));
    }

    /** 用已有私钥还原钱包 */
    public static function fromPrivateKey(string $priv): self
    {
        $priv = Num::strip0x($priv);
        // 未压缩公钥 = 04 + X(32 字节) + Y(32 字节)
        $pub = (new EC('secp256k1'))->keyFromPrivate($priv)->getPublic(false, 'hex');
        return new self($priv, self::pubToHex($pub));
    }

    /** 未压缩公钥(hex，04 开头) -> 41… hex 地址 */
    public static function pubToHex(string $pub): string
    {
        $hash = Keccak::hash(hex2bin(substr($pub, 2)), 256); // 去掉 04 再哈希
        return Address::bodyToHex(substr($hash, -40));       // 取后 20 字节
    }

    /** 同一个私钥对应的以太坊地址（用来对照：和 Tron 地址是同 20 个字节） */
    public function evmAddress(): string
    {
        return Address::hexToEvm($this->hex);
    }
}
