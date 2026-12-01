<?php

namespace App;

/**
 * TronGrid HTTP API 客户端（相当于 EVM 版的 Rpc.php）。
 *
 * 以太坊节点只有一个 JSON-RPC 入口，所有方法都 POST 到同一个地址：
 *     POST /   {"method":"eth_getBalance","params":[...]}
 * Tron 节点是一组普通的 HTTP 接口，每个功能一个路径：
 *     POST /wallet/getaccount          {"address":"T…","visible":true}
 *     POST /wallet/getaccountresource  {"address":"T…","visible":true}
 *
 * visible=true：地址用 T… Base58 写法收发；不加的话要用 41… hex 写法。
 */
class TronGrid
{
    public function __construct(private string $baseUrl, private string $apiKey = '') {}

    /** 调一个 /wallet/... 接口，返回解码后的数组 */
    public function call(string $path, array $body = []): array
    {
        $ch = curl_init(rtrim($this->baseUrl, '/') . $path);
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($this->apiKey !== '') {
            $headers[] = 'TRON-PRO-API-KEY: ' . $this->apiKey; // 主网要 key，Nile 不用
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($body ?: new \stdClass()),
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
        ]);
        $raw  = curl_exec($ch);
        $err  = curl_error($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($raw === false) {
            throw new \RuntimeException("连不上节点 {$this->baseUrl}: {$err}");
        }
        $j = json_decode($raw, true);
        if (!is_array($j)) {
            throw new \RuntimeException("节点返回的不是 JSON（HTTP {$code}）: " . substr($raw, 0, 200));
        }
        // 节点出错时一般返回 {"Error": "..."}（注意是大写 E），HTTP 状态码却可能是 200
        if (isset($j['Error'])) {
            throw new \RuntimeException("节点报错 {$path}: {$j['Error']}");
        }
        if ($code >= 400) {
            throw new \RuntimeException("节点 HTTP {$code} {$path}: " . substr($raw, 0, 200));
        }
        return $j;
    }

    /**
     * 账户信息：余额（sun）、质押、创建时间……
     * 没激活的地址（从没收到过 TRX）返回空数组：链上根本没有这个账户。
     */
    public function getAccount(string $address): array
    {
        return $this->call('/wallet/getaccount', ['address' => $address, 'visible' => true]);
    }

    /** 资源：带宽（免费 + 质押）、能量的已用 / 上限。为 0 的字段节点会直接省略 */
    public function getAccountResource(string $address): array
    {
        return $this->call('/wallet/getaccountresource', ['address' => $address, 'visible' => true]);
    }

    /** 最新区块 */
    public function getNowBlock(): array
    {
        return $this->call('/wallet/getnowblock');
    }

    /**
     * 链参数（超级代表投票决定），整理成 键 => 值。
     * 例：getTransactionFee（带宽单价）、getEnergyFee（能量单价），单位都是 sun。
     */
    public function getChainParameters(): array
    {
        $out = [];
        foreach ($this->call('/wallet/getchainparameters')['chainParameter'] ?? [] as $p) {
            $out[$p['key']] = $p['value'] ?? 0; // 值为 0 的参数节点不给 value
        }
        return $out;
    }

    // ---- 交易 ----

    /**
     * 让节点生成一笔 TRX 转账（未签名）。
     * 返回 {txID, raw_data, raw_data_hex, visible}；签名前要用 Transaction::verify 核对。
     */
    public function createTransaction(string $from, string $to, string $amountSun): array
    {
        $tx = $this->call('/wallet/createtransaction', [
            'owner_address' => $from,
            'to_address'    => $to,
            'amount'        => (int) $amountSun,
            'visible'       => true,
        ]);
        if (!isset($tx['txID'])) {
            throw new \RuntimeException('节点没生成交易: ' . json_encode($tx, JSON_UNESCAPED_UNICODE));
        }
        return $tx;
    }

    /**
     * 广播已签名的交易。
     * 成功 {result:true, txid}；失败 {code:"SIGERROR"…, message:"<hex 编码的文字>"}
     */
    public function broadcast(array $signedTx): array
    {
        $r = $this->call('/wallet/broadcasttransaction', $signedTx);
        if (empty($r['result'])) {
            $msg = $r['message'] ?? '';
            if (preg_match('/^[0-9a-f]+$/i', $msg) && strlen($msg) % 2 === 0) {
                $msg = hex2bin($msg); // 错误信息是 hex 编码的
            }
            throw new \RuntimeException('广播失败 ' . ($r['code'] ?? '') . ': ' . $msg);
        }
        return $r;
    }

    /**
     * 交易回执：所在区块、手续费、消耗的带宽/能量。
     * 还没上链（约 3 秒一个块）时返回空数组。
     */
    public function getTransactionInfo(string $txId): array
    {
        return $this->call('/wallet/gettransactioninfobyid', ['value' => $txId]);
    }

    /** 交易本体（含执行结果 ret[0].contractRet） */
    public function getTransaction(string $txId): array
    {
        return $this->call('/wallet/gettransactionbyid', ['value' => $txId, 'visible' => true]);
    }
}
