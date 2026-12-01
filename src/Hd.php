<?php

namespace App;

use Elliptic\EC;
use BN\BN;

/**
 * HD 钱包：BIP39 助记词 + BIP32 / BIP44 派生。
 *
 *   熵(随机) --BIP39--> 助记词 --PBKDF2--> 种子 --BIP32--> 主密钥 --派生路径--> 子密钥 → 地址
 *
 * 助记词 → 种子 → 主密钥这几步所有链都一样，分叉只在派生路径的 coin_type：
 *   Tron     m/44'/195'/0'/0/{index}
 *   以太坊   m/44'/60'/0'/0/{index}
 * 同一句助记词换了 coin_type，就是另一把私钥、另一个地址。
 *
 * 全程手写，为的是看清每一步算了什么；产出和 TronLink 等标准钱包一致。
 */
class Hd
{
    public const COIN_TRON = 195;
    public const COIN_ETH  = 60;

    private EC $ec;
    /** @var string[] BIP39 英文词表，2048 个 */
    private array $words;

    public function __construct()
    {
        $this->ec = new EC('secp256k1');
        $this->words = file(__DIR__ . '/../data/english.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    }

    /** BIP44 路径字符串 */
    public static function path(int $coin, int $index): string
    {
        return "m/44'/{$coin}'/0'/0/{$index}";
    }

    /** 生成一句新助记词（默认 12 词 = 128 位熵；256 位 → 24 词） */
    public function generateMnemonic(int $strengthBits = 128): string
    {
        return $this->entropyToMnemonic(random_bytes(intdiv($strengthBits, 8)));
    }

    /**
     * 熵 → 助记词：在熵后面接上 SHA256 校验位，凑成 11 的倍数位，每 11 位查一个词。
     */
    public function entropyToMnemonic(string $entropy): string
    {
        $entBits = strlen($entropy) * 8;
        $csBits  = intdiv($entBits, 32); // 校验位数：每 32 位熵配 1 位

        $bits = '';
        foreach (str_split($entropy) as $b) {
            $bits .= str_pad(decbin(ord($b)), 8, '0', STR_PAD_LEFT);
        }
        $hashFirstByte = ord(hash('sha256', $entropy, true)[0]);
        $bits .= substr(str_pad(decbin($hashFirstByte), 8, '0', STR_PAD_LEFT), 0, $csBits);

        $words = [];
        foreach (str_split($bits, 11) as $chunk) {
            $words[] = $this->words[bindec($chunk)];
        }
        return implode(' ', $words);
    }

    /**
     * 检查助记词：每个词都在词表里，并且末尾的校验位对得上。
     * 随便编 12 个单词，校验位能对上的概率只有 1/16。
     */
    public function validateMnemonic(string $mnemonic): bool
    {
        $words = preg_split('/\s+/', trim($mnemonic));
        if (!in_array(count($words), [12, 15, 18, 21, 24], true)) {
            return false;
        }
        $index = array_flip($this->words);
        $bits  = '';
        foreach ($words as $w) {
            if (!isset($index[$w])) {
                return false;
            }
            $bits .= str_pad(decbin($index[$w]), 11, '0', STR_PAD_LEFT);
        }
        $csBits  = intdiv(strlen($bits), 33);
        $entropy = '';
        foreach (str_split(substr($bits, 0, -$csBits), 8) as $byte) {
            $entropy .= chr(bindec($byte));
        }
        return $this->entropyToMnemonic($entropy) === implode(' ', $words);
    }

    /** 助记词 → 种子：PBKDF2-HMAC-SHA512，2048 轮，盐 = "mnemonic" + 可选口令 */
    public function mnemonicToSeed(string $mnemonic, string $passphrase = ''): string
    {
        return hash_pbkdf2('sha512', $mnemonic, 'mnemonic' . $passphrase, 2048, 64, true);
    }

    /** 按 m/44'/{coin}'/0'/0/{index} 派生出私钥（32 字节 hex） */
    public function derivePrivateKey(string $mnemonic, int $coin, int $index, string $passphrase = ''): string
    {
        $seed = $this->mnemonicToSeed($mnemonic, $passphrase);

        // 主密钥：HMAC-SHA512(key="Bitcoin seed", data=种子)，前 32 字节私钥，后 32 字节链码
        // （"Bitcoin seed" 是 BIP32 规定的固定字符串，所有链都用它，不是只给比特币）
        $I     = hash_hmac('sha512', $seed, 'Bitcoin seed', true);
        $key   = substr($I, 0, 32);
        $chain = substr($I, 32, 32);

        // 沿路径逐层派生；带 ' 的是硬化索引（+ 0x80000000）
        $H = 0x80000000;
        foreach ([44 + $H, $coin + $H, 0 + $H, 0, $index] as $i) {
            [$key, $chain] = $this->ckdPriv($key, $chain, $i);
        }
        return bin2hex($key);
    }

    /** 第 index 个 Tron 账户 */
    public function deriveTron(string $mnemonic, int $index = 0, string $passphrase = ''): Wallet
    {
        return Wallet::fromPrivateKey($this->derivePrivateKey($mnemonic, self::COIN_TRON, $index, $passphrase));
    }

    /**
     * BIP32 子私钥派生（CKDpriv）。
     * 硬化索引用父私钥参与，普通索引用父公钥参与。
     */
    private function ckdPriv(string $key, string $chain, int $index): array
    {
        $ser32 = pack('N', $index); // 4 字节大端的 index
        if ($index >= 0x80000000) {
            $data = "\x00" . $key . $ser32;                       // 硬化：0x00 || 父私钥 || index
        } else {
            $data = hex2bin($this->compressedPub($key)) . $ser32; // 普通：父压缩公钥 || index
        }

        $I  = hash_hmac('sha512', $data, $chain, true);
        $IL = substr($I, 0, 32);
        $IR = substr($I, 32, 32);

        // 子私钥 = (IL + 父私钥) mod n
        $child = (new BN(bin2hex($IL), 16))
            ->add(new BN(bin2hex($key), 16))
            ->umod($this->ec->n);
        $childHex = str_pad($child->toString(16), 64, '0', STR_PAD_LEFT);

        return [hex2bin($childHex), $IR]; // 新私钥、新链码
    }

    /** 私钥 → 压缩公钥（33 字节 hex），普通派生要用 */
    private function compressedPub(string $key): string
    {
        return $this->ec->keyFromPrivate(bin2hex($key))->getPublic(true, 'hex');
    }
}
