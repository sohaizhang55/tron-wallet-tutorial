<?php

namespace App;

/**
 * 最小的 protobuf 读取器：只够解开 Tron 交易，用来核对节点给的交易内容。
 *
 * Tron 交易用 protobuf 编码（以太坊用 RLP）。protobuf 的格式很简单，一串「字段」首尾相接：
 *     key(varint) + 值
 *     key = 字段编号 << 3 | 类型
 *       类型 0 = varint（整数，7 位一组，最高位 1 表示后面还有）
 *       类型 2 = 长度 + 字节（字符串、bytes、嵌套消息）
 *       类型 1 / 5 = 固定 8 / 4 字节
 * 不认识的字段编号可以按类型跳过，所以这里只按需解出关心的字段。
 */
class Protobuf
{
    /**
     * 把一段 protobuf 二进制解成 [字段编号 => [值, 值...]]。
     * varint 返回十进制字符串（int64 可能超出 PHP int，用 gmp 拼），长度类型返回原始字节。
     */
    public static function decode(string $bin): array
    {
        $out = [];
        $pos = 0;
        $len = strlen($bin);
        while ($pos < $len) {
            $key   = (int) self::varint($bin, $pos);
            $field = $key >> 3;
            switch ($key & 7) {
                case 0:
                    $val = self::varint($bin, $pos);
                    break;
                case 2:
                    $n   = (int) self::varint($bin, $pos);
                    $val = substr($bin, $pos, $n);
                    if (strlen($val) !== $n) {
                        throw new \RuntimeException('protobuf 数据被截断');
                    }
                    $pos += $n;
                    break;
                case 1:
                    $val = substr($bin, $pos, 8);
                    $pos += 8;
                    break;
                case 5:
                    $val = substr($bin, $pos, 4);
                    $pos += 4;
                    break;
                default:
                    throw new \RuntimeException('不支持的 protobuf 类型: ' . ($key & 7));
            }
            $out[$field][] = $val;
        }
        return $out;
    }

    /** 读一个 varint，返回十进制字符串，并移动 $pos */
    private static function varint(string $bin, int &$pos): string
    {
        $num   = gmp_init(0);
        $shift = 0;
        do {
            if ($pos >= strlen($bin)) {
                throw new \RuntimeException('protobuf varint 被截断');
            }
            $b = ord($bin[$pos++]);
            $num = gmp_or($num, gmp_mul(gmp_init($b & 0x7f), gmp_pow(2, $shift)));
            $shift += 7;
        } while ($b & 0x80);
        return gmp_strval($num);
    }
}
