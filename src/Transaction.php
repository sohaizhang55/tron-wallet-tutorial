<?php

namespace App;

use Elliptic\EC;

/**
 * Tron 交易：核对 → 签名。
 *
 * 和以太坊的最大区别：以太坊交易通常在本地用 RLP 拼好再签；
 * Tron 交易一般让节点生成（/wallet/createtransaction），本地只负责签名。
 * 节点返回：
 *     raw_data      交易内容（JSON，给人看的）
 *     raw_data_hex  交易内容（protobuf 二进制，真正被签名、上链的是它）
 *     txID          = sha256(raw_data_hex)
 *
 * 所以签名前一定要自己核对，不能盲签节点给的东西：
 *   1. 自己算 sha256(raw_data_hex)，必须等于 txID
 *   2. 自己解 raw_data_hex，收款人、金额必须是我要的（只看 JSON 不够，JSON 可以和 hex 不一致）
 */
class Transaction
{
    /** 合约类型编号（Transaction.Contract.ContractType） */
    public const TRANSFER = 1;          // TransferContract：转 TRX
    public const TRIGGER_SMART = 31;    // TriggerSmartContract：调合约（TRC-20 转账用）
    public const FREEZE_V2 = 54;        // FreezeBalanceV2Contract：质押换资源（Stake 2.0）
    public const UNFREEZE_V2 = 55;      // UnfreezeBalanceV2Contract：解押（进入等待期）
    public const WITHDRAW_UNFREEZE = 56; // WithdrawExpireUnfreezeContract：提取到期的解押 TRX

    /** 资源类型（ResourceCode 枚举）。0 是 protobuf 默认值，交易里会直接省略这个字段 */
    public const RESOURCES = [0 => 'BANDWIDTH', 1 => 'ENERGY', 2 => 'TRON_POWER'];

    /** txID 应该等于 sha256(raw_data_hex) */
    public static function txId(string $rawDataHex): string
    {
        return hash('sha256', hex2bin($rawDataHex));
    }

    /**
     * 解开 raw_data_hex，取出关心的字段。
     * Transaction.raw 的字段编号：
     *   1 ref_block_bytes  4 ref_block_hash  8 expiration  10 data(备注)  11 contract  14 timestamp  18 fee_limit
     */
    public static function decodeRaw(string $rawDataHex): array
    {
        $raw = Protobuf::decode(hex2bin($rawDataHex));
        if (count($raw[11] ?? []) !== 1) {
            throw new \RuntimeException('交易里应当正好有 1 个 contract');
        }
        // Contract: 1 type  2 parameter(google.protobuf.Any: 1 type_url, 2 value)
        $contract = Protobuf::decode($raw[11][0]);
        $type     = (int) ($contract[1][0] ?? 0);
        $any      = Protobuf::decode($contract[2][0] ?? '');
        $value    = Protobuf::decode($any[2][0] ?? '');

        $out = [
            'type'          => $type,
            'typeUrl'       => $any[1][0] ?? '',
            'refBlockBytes' => bin2hex($raw[1][0] ?? ''),
            'refBlockHash'  => bin2hex($raw[4][0] ?? ''),
            'expiration'    => $raw[8][0] ?? '0',
            'timestamp'     => $raw[14][0] ?? '0',
            'feeLimit'      => $raw[18][0] ?? '0',
            'memo'          => $raw[10][0] ?? '',
        ];

        if ($type === self::TRANSFER) {
            // TransferContract: 1 owner_address  2 to_address  3 amount（sun）
            $out['owner']  = self::addr($value[1][0] ?? '');
            $out['to']     = self::addr($value[2][0] ?? '');
            $out['amount'] = $value[3][0] ?? '0';
        } elseif ($type === self::TRIGGER_SMART) {
            // TriggerSmartContract: 1 owner_address  2 contract_address  3 call_value  4 data
            $out['owner']     = self::addr($value[1][0] ?? '');
            $out['contract']  = self::addr($value[2][0] ?? '');
            $out['callValue'] = $value[3][0] ?? '0';
            $out['data']      = bin2hex($value[4][0] ?? '');
        } elseif ($type === self::FREEZE_V2 || $type === self::UNFREEZE_V2) {
            // FreezeBalanceV2 / UnfreezeBalanceV2: 1 owner_address  2 数量（sun）  3 resource
            $out['owner']    = self::addr($value[1][0] ?? '');
            $out['amount']   = $value[2][0] ?? '0';
            $out['resource'] = self::RESOURCES[(int) ($value[3][0] ?? 0)] ?? '?';
        } elseif ($type === self::WITHDRAW_UNFREEZE) {
            // WithdrawExpireUnfreeze: 1 owner_address
            $out['owner'] = self::addr($value[1][0] ?? '');
        }
        return $out;
    }

    /**
     * 签名前的核对。$expect 是「我想要的」，任何一项对不上就抛异常，不签。
     * @return array 解出来的交易内容（给页面展示）
     */
    public static function verify(array $tx, array $expect): array
    {
        $hex = $tx['raw_data_hex'] ?? '';
        if (!preg_match('/^[0-9a-f]+$/i', $hex) || !isset($tx['txID'])) {
            throw new \RuntimeException('节点返回的交易缺少 raw_data_hex / txID');
        }
        if (self::txId($hex) !== strtolower($tx['txID'])) {
            throw new \RuntimeException('txID 不等于 sha256(raw_data_hex)，拒绝签名');
        }
        $d = self::decodeRaw($hex);
        foreach ($expect as $k => $v) {
            if ((string) ($d[$k] ?? '') !== (string) $v) {
                throw new \RuntimeException("交易内容和预期不符（{$k}：节点给的是 " . ($d[$k] ?? '空') . "，预期 {$v}），拒绝签名");
            }
        }
        return $d;
    }

    /**
     * 签名：直接对 txID（已经是 32 字节哈希）做 secp256k1 签名。
     * 返回 r + s + v（65 字节 hex，不带 0x），v = 27 / 28，和 TronWeb 一致。
     */
    public static function sign(string $txId, string $privateKey): string
    {
        $sig = (new EC('secp256k1'))->keyFromPrivate(Num::strip0x($privateKey))
                                    ->sign($txId, ['canonical' => true]);
        return str_pad($sig->r->toString(16), 64, '0', STR_PAD_LEFT)
             . str_pad($sig->s->toString(16), 64, '0', STR_PAD_LEFT)
             . dechex($sig->recoveryParam + 27);
    }

    /** protobuf 里的地址是 21 字节（41 + 20），转成 T… */
    private static function addr(string $bin): string
    {
        return strlen($bin) === 21 ? Address::hexToBase58(bin2hex($bin)) : bin2hex($bin);
    }
}
