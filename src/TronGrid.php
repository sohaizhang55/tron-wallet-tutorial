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
            // 去掉 Java 异常类名前缀，如 "class org.tron.core.exception.ContractValidateException : "
            $msg = trim(preg_replace('/^class [\w.$]+\s*:\s*/', '', $j['Error']));
            throw new \RuntimeException("节点拒绝 {$path}: {$msg}");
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

    // ---- 质押（Stake 2.0）：三种都返回未签名交易 ----

    /** 质押 TRX 换资源。$resource = BANDWIDTH / ENERGY */
    public function freezeV2(string $owner, string $sun, string $resource): array
    {
        return $this->unsigned('/wallet/freezebalancev2', [
            'owner_address'  => $owner,
            'frozen_balance' => (int) $sun,
            'resource'       => $resource,
            'visible'        => true,
        ]);
    }

    /** 解押：资源立刻减少，TRX 进入等待期（链参数 getUnfreezeDelayDays） */
    public function unfreezeV2(string $owner, string $sun, string $resource): array
    {
        return $this->unsigned('/wallet/unfreezebalancev2', [
            'owner_address'    => $owner,
            'unfreeze_balance' => (int) $sun,
            'resource'         => $resource,
            'visible'          => true,
        ]);
    }

    /** 把等待期已满的解押 TRX 提回余额 */
    public function withdrawExpireUnfreeze(string $owner): array
    {
        return $this->unsigned('/wallet/withdrawexpireunfreeze', ['owner_address' => $owner, 'visible' => true]);
    }

    private function unsigned(string $path, array $body): array
    {
        $tx = $this->call($path, $body);
        if (!isset($tx['txID'], $tx['raw_data_hex'])) {
            throw new \RuntimeException("节点没生成交易 {$path}: " . json_encode($tx, JSON_UNESCAPED_UNICODE));
        }
        return $tx;
    }

    // ---- 合约 ----

    /**
     * 合约信息。和能量有关的两个字段：
     *   consume_user_resource_percent  调用者承担能量的百分比，其余由部署者（origin）承担；为 0 时节点省略
     *   origin_energy_limit            每笔交易部署者最多替你承担多少能量
     */
    public function getContract(string $contract): array
    {
        return $this->call('/wallet/getcontract', ['value' => $contract, 'visible' => true]);
    }

    /**
     * 只读调用合约（相当于以太坊的 eth_call）：不上链、不花钱。
     * 还会返回 energy_used：如果真发这笔交易，大约要消耗多少能量（拿来估算手续费）。
     *
     * @param string $selector  函数签名，如 "balanceOf(address)"，节点帮你算 4 字节选择器
     * @param string $parameter 参数的 ABI 编码（hex，不带 0x、不带选择器）
     * @return array {result, constant_result:[hex], energy_used, …}
     */
    public function triggerConstant(string $owner, string $contract, string $selector, string $parameter = ''): array
    {
        $r = $this->call('/wallet/triggerconstantcontract', [
            'owner_address'     => $owner,
            'contract_address'  => $contract,
            'function_selector' => $selector,
            'parameter'         => $parameter,
            'visible'           => true,
        ]);
        if (empty($r['result']['result'])) {
            throw new \RuntimeException("合约只读调用失败 {$selector}: " . self::resultMessage($r));
        }
        return $r;
    }

    /**
     * 让节点生成一笔「调合约」交易（未签名）。TRC-20 转账就是调 transfer(address,uint256)。
     * @param int $feeLimit 最多愿意烧多少 sun 买能量，超了交易失败（但已烧的不退）
     */
    public function triggerSmartContract(string $owner, string $contract, string $selector, string $parameter, int $feeLimit): array
    {
        $r = $this->call('/wallet/triggersmartcontract', [
            'owner_address'     => $owner,
            'contract_address'  => $contract,
            'function_selector' => $selector,
            'parameter'         => $parameter,
            'fee_limit'         => $feeLimit,
            'call_value'        => 0,
            'visible'           => true,
        ]);
        if (empty($r['result']['result']) || !isset($r['transaction']['txID'])) {
            throw new \RuntimeException("节点没生成合约交易: " . self::resultMessage($r));
        }
        return $r['transaction'];
    }

    // ---- 交易记录（TronGrid 自己建的索引，不是节点标准接口） ----

    /** 账户的交易（TRX 转账、调合约……），新的在前 */
    public function accountTransactions(string $address, int $limit = 20): array
    {
        return $this->get("/v1/accounts/{$address}/transactions", ['limit' => $limit, 'order_by' => 'block_timestamp,desc'])['data'] ?? [];
    }

    /** 账户的 TRC-20 转账记录（已解码 from / to / value / 代币信息），新的在前 */
    public function accountTrc20Transfers(string $address, int $limit = 20): array
    {
        return $this->get("/v1/accounts/{$address}/transactions/trc20", ['limit' => $limit, 'order_by' => 'block_timestamp,desc'])['data'] ?? [];
    }

    /** GET 请求（/v1/... 是 REST 风格的） */
    private function get(string $path, array $query = []): array
    {
        $ch = curl_init(rtrim($this->baseUrl, '/') . $path . ($query ? '?' . http_build_query($query) : ''));
        $headers = ['Accept: application/json'];
        if ($this->apiKey !== '') {
            $headers[] = 'TRON-PRO-API-KEY: ' . $this->apiKey;
        }
        curl_setopt_array($ch, [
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
        if (!is_array($j) || $code >= 400 || (isset($j['success']) && !$j['success'])) {
            throw new \RuntimeException("TronGrid HTTP {$code} {$path}: " . substr($raw, 0, 200));
        }
        return $j;
    }

    /** 合约调用失败时的说明：result.message 是 hex 编码的文字 */
    private static function resultMessage(array $r): string
    {
        $msg = $r['result']['message'] ?? ($r['Error'] ?? json_encode($r, JSON_UNESCAPED_UNICODE));
        if (preg_match('/^[0-9a-f]+$/i', $msg) && strlen($msg) % 2 === 0) {
            $msg = hex2bin($msg);
        }
        return ($r['result']['code'] ?? '') . ' ' . $msg;
    }
}
