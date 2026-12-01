<?php

namespace App;

/**
 * TRC-20 代币：余额、小数位、转账 calldata。
 *
 * TRC-20 就是 ERC-20 搬到 Tron：函数签名、选择器、ABI 编码一模一样，
 * transfer(address,uint256) 的选择器同样是 a9059cbb。唯一的区别是地址参数：
 *   ABI 里的 address 是 20 字节 → 要把 T 地址解成 41… 再去掉 41，然后左补 0 到 32 字节。
 *
 * 只读调用走 /wallet/triggerconstantcontract（相当于 eth_call），
 * 真正转账走 /wallet/triggersmartcontract 生成交易，再签名广播。
 */
class Trc20
{
    public const TRANSFER_SELECTOR = 'a9059cbb'; // keccak256("transfer(address,uint256)") 前 4 字节

    public function __construct(private TronGrid $grid, private string $token) {}

    public function address(): string
    {
        return $this->token;
    }

    /** T 地址 → ABI 的 address 参数（32 字节 hex） */
    public static function padAddress(string $tAddr): string
    {
        return str_pad(substr(Address::base58ToHex($tAddr), 2), 64, '0', STR_PAD_LEFT);
    }

    /** 整数 → ABI 的 uint256 参数（32 字节 hex） */
    public static function padUint(string $dec): string
    {
        return str_pad(gmp_strval(gmp_init($dec, 10), 16), 64, '0', STR_PAD_LEFT);
    }

    /** transfer(to, amount) 的参数部分（不含选择器；节点按 function_selector 自己补） */
    public static function transferParams(string $to, string $amountRaw): string
    {
        return self::padAddress($to) . self::padUint($amountRaw);
    }

    /**
     * 解开 transfer 的完整 calldata（选择器 + 参数），核对交易时用。
     * @return array{to:string, amount:string}
     */
    public static function decodeTransfer(string $data): array
    {
        $data = strtolower(Num::strip0x($data));
        if (strlen($data) !== 8 + 128 || substr($data, 0, 8) !== self::TRANSFER_SELECTOR) {
            throw new \RuntimeException('calldata 不是 transfer(address,uint256)');
        }
        return [
            'to'     => Address::hexToBase58('41' . substr($data, 8 + 24, 40)),
            'amount' => Num::hexToDec(substr($data, 8 + 64, 64)),
        ];
    }

    /** 只读调用，返回 constant_result[0]（hex） */
    private function read(string $selector, string $params = '', ?string $owner = null): string
    {
        // owner 只是「以谁的身份调」，只读调用随便填一个合法地址即可
        $r = $this->grid->triggerConstant($owner ?? $this->token, $this->token, $selector, $params);
        return $r['constant_result'][0] ?? '';
    }

    public function decimals(): int
    {
        return (int) Num::hexToDec($this->read('decimals()'));
    }

    public function symbol(): string
    {
        $hex = $this->read('symbol()');
        if (strlen($hex) < 128) {
            return '';
        }
        // 动态 string：offset(32) + length(32) + 内容
        $len = (int) hexdec(substr($hex, 64, 64));
        return hex2bin(substr($hex, 128, $len * 2)) ?: '';
    }

    /** 余额（原始整数，未除 decimals） */
    public function balanceOf(string $owner): string
    {
        return Num::hexToDec($this->read('balanceOf(address)', self::padAddress($owner)));
    }

    /**
     * 估算一笔 transfer 要多少能量：用只读调用模拟执行，看 energy_used。
     * 不上链、不花钱；实际消耗可能略有出入。
     */
    public function estimateTransferEnergy(string $from, string $to, string $amountRaw): int
    {
        $r = $this->grid->triggerConstant($from, $this->token, 'transfer(address,uint256)', self::transferParams($to, $amountRaw));
        return (int) ($r['energy_used'] ?? 0);
    }
}
