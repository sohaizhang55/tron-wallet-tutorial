<?php

namespace App;

use Elliptic\EC;
use kornrunner\Keccak;

/**
 * Tron 消息签名与验签（TIP-191，对应 TronWeb 的 signMessageV2 / verifyMessageV2）。
 *
 * 原理和以太坊的 personal_sign 完全一样，只是前缀换了：
 *     以太坊  keccak256("\x19Ethereum Signed Message:\n" + 长度 + 消息)
 *     Tron    keccak256("\x19TRON Signed Message:\n"     + 长度 + 消息)
 * 加前缀是为了让「登录签名」永远不可能被当成一笔交易拿去广播。
 *
 * 签名 = r(32) + s(32) + v(1)，v = 27 / 28。
 * 验签 = 从「消息 + 签名」反推公钥 → 算出地址 → 和声称的地址比。
 */
class Signature
{
    public const PREFIX = "\x19TRON Signed Message:\n";

    private EC $ec;

    public function __construct()
    {
        $this->ec = new EC('secp256k1');
    }

    /** 加前缀后的 keccak256（hex） */
    public static function hashMessage(string $message): string
    {
        return Keccak::hash(self::PREFIX . strlen($message) . $message, 256);
    }

    /** 用私钥对消息签名，返回 0x + r + s + v */
    public function sign(string $message, string $privateKey): string
    {
        $sig = $this->ec->keyFromPrivate(Num::strip0x($privateKey))
                        ->sign(self::hashMessage($message), ['canonical' => true]);

        $r = str_pad($sig->r->toString(16), 64, '0', STR_PAD_LEFT);
        $s = str_pad($sig->s->toString(16), 64, '0', STR_PAD_LEFT);
        $v = dechex($sig->recoveryParam + 27);

        return '0x' . $r . $s . $v;
    }

    /** 从「消息 + 签名」反推出签名者的 T… 地址（不需要知道公钥） */
    public function recover(string $message, string $signature): string
    {
        $sig = Num::strip0x($signature);
        if (!preg_match('/^[0-9a-fA-F]{130}$/', $sig)) {
            throw new \InvalidArgumentException('签名应为 65 字节（130 位 hex）');
        }
        $v = hexdec(substr($sig, 128, 2));
        if ($v >= 27) {
            $v -= 27; // 还原成 recoveryParam 0/1
        }

        $pub = $this->ec->recoverPubKey(
            self::hashMessage($message),
            ['r' => substr($sig, 0, 64), 's' => substr($sig, 64, 64)],
            $v
        )->encode('hex', false);

        return Address::hexToBase58(Wallet::pubToHex($pub));
    }

    /** 验签：签名是否确实出自 claimedAddress */
    public function verify(string $message, string $signature, string $claimedAddress): bool
    {
        try {
            return $this->recover($message, $signature) === $claimedAddress;
        } catch (\Throwable) {
            return false;
        }
    }
}
