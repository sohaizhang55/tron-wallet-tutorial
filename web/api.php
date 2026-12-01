<?php
/**
 * 网页版后端：把各功能的 PHP 逻辑包成一组 JSON 接口，给 web/pages/*.html 调用。
 * 这个文件只做「收参数 → 调 ../src 里的类 → 返回 JSON」，链上逻辑都在 src/。
 *
 * 启动：  python server.py      （在项目根目录执行，见 server.py）
 * 然后浏览器打开 http://127.0.0.1:8001
 * server.py 把 /api/<action> 通过 php-cgi 转到本文件，等价于 api.php?action=<action>。
 *
 * 安全说明（仅测试网教学）：
 *   - 私钥只存在后端 wallets/<T地址>.json，前端只传「地址」，不传私钥、不传文件路径。
 *   - 地址一律先做格式 + Base58 校验和检查，再按地址名拼文件，杜绝路径穿越。
 *   - 列钱包只返回地址，不把私钥/助记词发给前端。
 *   - 网络只能从 config.php 的白名单里选，前端传不了任意节点地址。
 */

require __DIR__ . '/../bootstrap.php';

use App\Address;
use App\Wallet;
use App\Signature;
use App\Hd;
use App\Num;
use App\TronGrid;
use App\Transaction;
use App\Trc20;

$config = require __DIR__ . '/../config.php';

header('Content-Type: application/json; charset=utf-8');

/** 统一成功返回 */
function ok(array $data = []): void
{
    echo json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** 统一失败返回 */
function fail(string $msg, int $code = 400): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

/** 读 JSON body（POST 用） */
function body(): array
{
    $j = json_decode(file_get_contents('php://input'), true);
    return is_array($j) ? $j : [];
}

/** 校验 Tron 地址（格式 + 校验和），原样返回（Base58 区分大小写，不能转小写） */
function cleanAddress(?string $addr): string
{
    $addr = trim((string) $addr);
    if (!Address::isValid($addr)) {
        fail("地址不对（应为 T 开头的 34 位 Base58，且校验和正确）: {$addr}");
    }
    return $addr;
}

function walletDir(array $config): string
{
    $dir = rtrim($config['wallet_dir'], '/\\');
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    return $dir;
}

/** 存钱包文件，文件名 = T 地址 */
function saveWallet(array $config, array $data): void
{
    file_put_contents(
        walletDir($config) . '/' . $data['address'] . '.json',
        json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
    );
}

/**
 * 按地址名在 wallet_dir 里读钱包文件（防路径穿越的唯一入口）。
 * 前端永远只给地址，这里自己拼路径，所以拼不出 ../ 之类的东西。
 */
function loadWallet(array $config, ?string $addr): array
{
    $addr = cleanAddress($addr);
    $file = walletDir($config) . '/' . $addr . '.json';
    if (!is_file($file)) {
        fail("后端没有这个钱包文件: {$addr}.json（先用「创建钱包」或「HD 钱包」生成）", 404);
    }
    $w = json_decode(file_get_contents($file), true);
    if (!isset($w['privateKey'], $w['address'])) {
        fail("钱包文件损坏: {$addr}.json");
    }
    return $w;
}

/** 取本次请求要用的网络配置。只认 config.php 里有的键（白名单） */
function network(array $config): array
{
    $key = (string) ($_GET['network'] ?? '');
    if ($key === '') {
        $key = $config['default_network'];
    }
    if (!isset($config['networks'][$key])) {
        fail("未知网络: {$key}（可选: " . implode(', ', array_keys($config['networks'])) . "）");
    }
    return ['key' => $key] + $config['networks'][$key];
}

function grid(array $net): TronGrid
{
    return new TronGrid($net['api_url'], $net['api_key'] ?? '');
}

/**
 * 核对 → 签名 → 广播（质押这类「节点生成、内容简单」的交易共用）。
 * @return array [核对后解出来的内容, 签名]
 */
function checkSignBroadcast(TronGrid $g, array $tx, array $expect, string $privateKey): array
{
    $decoded = Transaction::verify($tx, $expect);
    $sig     = Transaction::sign($tx['txID'], $privateKey);
    $tx['signature'] = [$sig];
    $g->broadcast($tx);
    return [$decoded, $sig];
}

/** sun → TRX（6 位小数） */
function trx($sun): string
{
    return Num::fromUnits((string) $sun, 6);
}

/**
 * frozenV2 按资源类型汇总质押数量（sun）。
 * 节点会省略默认值：没写 type 的是 BANDWIDTH，没写 amount 的是 0。
 */
function stakedByType(array $account): array
{
    $out = ['BANDWIDTH' => '0', 'ENERGY' => '0', 'TRON_POWER' => '0'];
    foreach ($account['frozenV2'] ?? [] as $f) {
        $type = $f['type'] ?? 'BANDWIDTH';
        $out[$type] = bcadd($out[$type] ?? '0', (string) ($f['amount'] ?? 0));
    }
    return $out;
}

$action = $_GET['action'] ?? '';

try {
    switch ($action) {

        // ---- 网络列表（给前端下拉框和页面文字用；不含节点地址） ----
        case 'config': {
            $nets = [];
            foreach ($config['networks'] as $key => $n) {
                $nets[] = [
                    'key'      => $key,
                    'label'    => $n['label'],
                    'chain'    => $n['chain'],
                    'native'   => $n['native_symbol'],
                    'explorer' => $n['explorer'],
                    'faucet'   => $n['faucet'],
                    'token'       => $n['demo_trc20'],
                    'tokenSymbol' => $n['demo_symbol'],
                ];
            }
            ok(['default' => $config['default_network'], 'networks' => $nets]);
        }

        // ---- 列出后端已有钱包（只给地址，不给私钥） ----
        case 'wallets': {
            $items = [];
            foreach (glob(walletDir($config) . '/T*.json') ?: [] as $f) {
                $w = json_decode(@file_get_contents($f), true);
                if (isset($w['address'])) {
                    $items[] = ['address' => $w['address'], 'hd' => isset($w['mnemonic'])];
                }
            }
            ok(['wallets' => $items]);
        }

        // ---- 创建钱包 ----
        case 'create_wallet': {
            $net = network($config);
            $w   = Wallet::create();
            saveWallet($config, [
                'address'    => $w->address,
                'hex'        => $w->hex,
                'privateKey' => $w->privateKey,
            ]);
            ok([
                'address'    => $w->address,
                'hex'        => $w->hex,
                'evm'        => $w->evmAddress(),
                'privateKey' => $w->privateKey,
                'faucet'     => $net['faucet'],
            ]);
        }

        // ---- HD 钱包（生成/恢复 + 派生前 5 个地址） ----
        case 'hd_create': {
            $in        = body();
            $hd        = new Hd();
            $mnemonic  = strtolower(trim(preg_replace('/\s+/', ' ', (string) ($in['mnemonic'] ?? ''))));
            $isRecover = $mnemonic !== '';
            if (!$isRecover) {
                $mnemonic = $hd->generateMnemonic();
            } elseif (!$hd->validateMnemonic($mnemonic)) {
                fail('助记词不对：单词不在 BIP39 词表里，或末尾校验位对不上（多半是抄错了一个词）');
            }

            $accounts = [];
            for ($i = 0; $i < 5; $i++) {
                $accounts[] = [
                    'index'   => $i,
                    'path'    => Hd::path(Hd::COIN_TRON, $i),
                    'address' => $hd->deriveTron($mnemonic, $i)->address,
                ];
            }

            // 对照：同一句助记词走以太坊路径（coin_type 60），是另一把私钥、另一个地址
            $eth0 = Wallet::fromPrivateKey($hd->derivePrivateKey($mnemonic, Hd::COIN_ETH, 0));

            // account 0 存成钱包文件，方便其它功能直接用
            $w0 = $hd->deriveTron($mnemonic, 0);
            saveWallet($config, [
                'mnemonic'   => $mnemonic,
                'path'       => Hd::path(Hd::COIN_TRON, 0),
                'address'    => $w0->address,
                'hex'        => $w0->hex,
                'privateKey' => $w0->privateKey,
            ]);

            ok([
                'recover'  => $isRecover,
                'mnemonic' => $mnemonic,
                'accounts' => $accounts,
                'saved'    => $w0->address,
                'eth'      => ['path' => Hd::path(Hd::COIN_ETH, 0), 'address' => $eth0->evmAddress()],
            ]);
        }

        // ---- 余额 + 资源 ----
        case 'balance': {
            $net  = network($config);
            $addr = cleanAddress($_GET['address'] ?? null);
            $g    = grid($net);

            $account = $g->getAccount($addr);       // 未激活 = []
            $res     = $g->getAccountResource($addr);
            $params  = $g->getChainParameters();
            $head    = $g->getNowBlock()['block_header']['raw_data'];

            $staked    = stakedByType($account);
            $unfreezing = '0'; // 已申请解押、还在等待期的
            foreach ($account['unfrozenV2'] ?? [] as $u) {
                $unfreezing = bcadd($unfreezing, (string) ($u['unfreeze_amount'] ?? 0));
            }

            // 示例 TRC-20 余额：只读调用 balanceOf，不需要账户激活
            try {
                $trc   = new Trc20($g, $net['demo_trc20']);
                $token = [
                    'symbol'   => $trc->symbol(),
                    'balance'  => Num::fromUnits($trc->balanceOf($addr), $trc->decimals()),
                    'contract' => $trc->address(),
                ];
            } catch (\Throwable $e) {
                $token = ['error' => $e->getMessage(), 'contract' => $net['demo_trc20']];
            }

            $netFee    = (int) ($params['getTransactionFee'] ?? 0); // 每点带宽 sun
            $energyFee = (int) ($params['getEnergyFee'] ?? 0);      // 每点能量 sun

            ok([
                'network'   => $net['label'],
                'block'     => ['number' => $head['number'], 'time' => date('c', intdiv($head['timestamp'], 1000))],
                'address'   => $addr,
                'url'       => $net['explorer'] . '/#/address/' . $addr,
                'activated' => !empty($account),
                'created'   => isset($account['create_time']) ? date('c', intdiv($account['create_time'], 1000)) : null,
                'trx'       => ['sun' => (string) ($account['balance'] ?? 0), 'trx' => trx($account['balance'] ?? 0)],
                'token'     => $token,
                'staked'    => [
                    'bandwidth'  => trx($staked['BANDWIDTH']),
                    'energy'     => trx($staked['ENERGY']),
                    'unfreezing' => trx($unfreezing),
                ],
                // 节点会省略为 0 的字段，这里补齐
                'bandwidth' => [
                    'freeUsed'   => $res['freeNetUsed'] ?? 0,
                    'freeLimit'  => $res['freeNetLimit'] ?? 0,
                    'stakedUsed' => $res['NetUsed'] ?? 0,
                    'stakedLimit'=> $res['NetLimit'] ?? 0,
                ],
                'energy'    => [
                    'used'  => $res['EnergyUsed'] ?? 0,
                    'limit' => $res['EnergyLimit'] ?? 0,
                ],
                'prices'    => [
                    'bandwidthSun'     => $netFee,
                    'energySun'        => $energyFee,
                    'freeNetPerDay'    => (int) ($params['getFreeNetLimit'] ?? 0),
                    'createAccountTrx' => trx($params['getCreateNewAccountFeeInSystemContract'] ?? 0),
                    // 举例：资源不够时，按单价折算要烧多少 TRX
                    'example300Net'    => trx(300 * $netFee),
                    'example65kEnergy' => trx(65000 * $energyFee),
                ],
            ]);
        }

        // ---- 转账：节点生成 → 本地核对 → 本地签名 → 广播 ----
        //   token 为空 = 转 TRX（TransferContract）
        //   token 有值 = 转 TRC-20（TriggerSmartContract 调 transfer(address,uint256)）
        case 'send': {
            $net    = network($config);
            $in     = body();
            $w      = loadWallet($config, $in['address'] ?? null); // 发送方（私钥只在后端）
            $to     = cleanAddress($in['to'] ?? null);
            $amount = trim((string) ($in['amount'] ?? ''));
            $token  = trim((string) ($in['token'] ?? ''));
            if ($to === $w['address']) {
                fail('不能转给自己（TRX 转账节点会直接拒绝），换一个收款地址');
            }
            $g = grid($net);

            // 收款方没激活：转 TRX 会顺便建账户、多扣创建账户费；转 TRC-20 不会激活它
            $toActivated = !empty($g->getAccount($to));

            if ($token === '') {
                if (!preg_match('/^\d+(\.\d{1,6})?$/', $amount) || bccomp($amount, '0', 6) <= 0) {
                    fail("金额格式不对（大于 0，最多 6 位小数）: {$amount}");
                }
                $sun = Num::toUnits($amount, 6);

                // 1. 节点生成未签名交易
                $tx = $g->createTransaction($w['address'], $to, $sun);
                // 2. 本地核对：txID = sha256(raw_data_hex)，并且解出来的内容就是我要的
                $decoded = Transaction::verify($tx, [
                    'type'   => Transaction::TRANSFER,
                    'owner'  => $w['address'],
                    'to'     => $to,
                    'amount' => $sun,
                ]);
                $label = "{$amount} {$net['native_symbol']}";
                $extra = [];
            } else {
                $token = cleanAddress($token);
                $trc   = new Trc20($g, $token);
                $dec   = $trc->decimals();
                $sym   = $trc->symbol();
                if (!preg_match('/^\d+(\.\d{1,' . max(1, $dec) . '})?$/', $amount) || bccomp($amount, '0', $dec) <= 0) {
                    fail("金额格式不对（大于 0，最多 {$dec} 位小数）: {$amount}");
                }
                $raw = Num::toUnits($amount, $dec);

                // 余额不够就别发：合约交易执行失败，烧掉的能量费也不退
                $have = $trc->balanceOf($w['address']);
                if (bccomp($have, $raw) < 0) {
                    fail("{$sym} 余额不够：有 " . Num::fromUnits($have, $dec) . "，要转 {$amount}");
                }

                // 先模拟执行，估算能量和要烧的 TRX
                $energy    = $trc->estimateTransferEnergy($w['address'], $to, $raw);
                // 合约可以设置由部署者承担一部分能量：调用者只付 consume_user_resource_percent%
                // （部署者那份每笔最多 origin_energy_limit，而且部署者自己得有能量，不够的话还是落到调用者头上）
                $info       = $g->getContract($token);
                $userPct    = (int) ($info['consume_user_resource_percent'] ?? 0); // 为 0 时节点省略
                $originMax  = (int) ($info['origin_energy_limit'] ?? 0);
                $originPart = min($originMax, $energy - intdiv($energy * $userPct + 99, 100));
                $userEnergy = $energy - max(0, $originPart);
                // 调用者那份：先扣自己的质押能量，剩下的烧 TRX
                $res        = $g->getAccountResource($w['address']);
                $haveEnergy = max(0, ($res['EnergyLimit'] ?? 0) - ($res['EnergyUsed'] ?? 0));
                $energyFee  = (int) ($g->getChainParameters()['getEnergyFee'] ?? 0);
                $feeLimit   = (int) $net['fee_limit'];

                // 1. 节点生成未签名的合约调用交易
                $params = Trc20::transferParams($to, $raw);
                $tx = $g->triggerSmartContract($w['address'], $token, 'transfer(address,uint256)', $params, $feeLimit);
                // 2. 本地核对：调的是这个合约、不带 TRX、fee_limit 是我设的；再解 calldata 核对收款人和金额
                $decoded = Transaction::verify($tx, [
                    'type'      => Transaction::TRIGGER_SMART,
                    'owner'     => $w['address'],
                    'contract'  => $token,
                    'callValue' => '0',
                    'feeLimit'  => $feeLimit,
                ]);
                $call = Trc20::decodeTransfer($decoded['data']);
                if ($call['to'] !== $to || $call['amount'] !== $raw) {
                    fail("calldata 和预期不符（节点给的：转 {$call['amount']} 给 {$call['to']}），拒绝签名");
                }
                $label = "{$amount} {$sym}";
                $extra = [
                    'token'    => ['address' => $token, 'symbol' => $sym, 'decimals' => $dec, 'raw' => $raw],
                    'call'     => $call,
                    'estimate' => [
                        'energy'      => $energy,
                        'userPct'     => $userPct,
                        'originEnergy'=> max(0, $originPart),
                        'userEnergy'  => $userEnergy,
                        'haveEnergy'  => $haveEnergy,
                        'energySun'   => $energyFee,
                        'burnTrx'     => trx(max(0, $userEnergy - $haveEnergy) * $energyFee),
                        'feeLimitTrx' => trx($feeLimit),
                    ],
                ];
            }

            // 3. 本地签名（只签 txID）
            $sig = Transaction::sign($tx['txID'], $w['privateKey']);
            $tx['signature'] = [$sig];
            // 4. 广播
            $g->broadcast($tx);

            ok([
                'network'     => $net['label'],
                'kind'        => $token === '' ? 'trx' : 'trc20',
                'txid'        => $tx['txID'],
                'url'         => $net['explorer'] . '/#/transaction/' . $tx['txID'],
                'label'       => $label,
                'from'        => $w['address'],
                'to'          => $to,
                'toActivated' => $toActivated,
                'rawDataHex'  => $tx['raw_data_hex'],
                'rawBytes'    => strlen($tx['raw_data_hex']) / 2,
                'decoded'     => $decoded,
                'signature'   => $sig,
            ] + $extra);
        }

        // ---- 交易结果：上链了没、扣了多少资源 / TRX ----
        case 'tx_info': {
            $net  = network($config);
            $txid = strtolower(trim((string) ($_GET['txid'] ?? '')));
            if (!preg_match('/^[0-9a-f]{64}$/', $txid)) {
                fail("txid 格式不对: {$txid}");
            }
            $g    = grid($net);
            $info = $g->getTransactionInfo($txid);
            if (!$info) {
                ok(['pending' => true]); // 还没进块，过几秒再查
            }
            $tx = $g->getTransaction($txid);
            $r  = $info['receipt'] ?? [];
            ok([
                'pending'     => false,
                'block'       => $info['blockNumber'] ?? null,
                'time'        => isset($info['blockTimeStamp']) ? date('c', intdiv($info['blockTimeStamp'], 1000)) : null,
                'result'      => $tx['ret'][0]['contractRet'] ?? ($r['result'] ?? 'SUCCESS'),
                // 节点会省略为 0 的字段，这里补齐
                'netUsage'    => $r['net_usage'] ?? 0,              // 用资源抵扣的带宽（免费或质押）
                'netFeeTrx'   => trx($r['net_fee'] ?? 0),           // 带宽不够时烧的 TRX
                'energyUsage' => $r['energy_usage_total'] ?? 0,     // 一共消耗的能量
                'energyStaked'=> $r['energy_usage'] ?? 0,           // 其中用调用者质押能量抵扣的
                'energyOrigin'=> $r['origin_energy_usage'] ?? 0,    // 其中由合约部署者承担的
                'energyFeeTrx'=> trx($r['energy_fee'] ?? 0),        // 其余部分烧的 TRX
                'feeTrx'      => trx($info['fee'] ?? 0),            // 这笔一共烧掉的 TRX（含创建账户费）
                'receipt'     => $r,
            ]);
        }

        // ---- 质押状态（Stake 2.0） ----
        case 'stake_info': {
            $net  = network($config);
            $addr = cleanAddress($_GET['address'] ?? null);
            $g    = grid($net);

            $account = $g->getAccount($addr);
            $res     = $g->getAccountResource($addr);
            $params  = $g->getChainParameters();
            $staked  = stakedByType($account);
            $nowMs   = (int) (microtime(true) * 1000);

            // 解押中的：每一笔都有自己的到期时间，到期后要手动 withdraw 才回到余额
            $pending = [];
            $withdrawable = '0';
            foreach ($account['unfrozenV2'] ?? [] as $u) {
                $amt   = (string) ($u['unfreeze_amount'] ?? 0);
                $exp   = (int) ($u['unfreeze_expire_time'] ?? 0);
                $ready = $exp <= $nowMs;
                if ($ready) {
                    $withdrawable = bcadd($withdrawable, $amt);
                }
                $pending[] = [
                    'resource' => $u['type'] ?? 'BANDWIDTH',
                    'trx'      => trx($amt),
                    'expire'   => date('Y-m-d H:i:s', intdiv($exp, 1000)),
                    'ready'    => $ready,
                ];
            }

            // 能拿到多少资源 = 你的质押 / 全网质押 × 全网资源总量（按份额分，不是固定汇率）
            // TotalEnergyWeight / TotalNetWeight 的单位是 TRX（整数）
            $energyPerTrx = ($res['TotalEnergyWeight'] ?? 0) ? ($res['TotalEnergyLimit'] ?? 0) / $res['TotalEnergyWeight'] : 0;
            $netPerTrx    = ($res['TotalNetWeight'] ?? 0) ? ($res['TotalNetLimit'] ?? 0) / $res['TotalNetWeight'] : 0;

            ok([
                'network'     => $net['label'],
                'address'     => $addr,
                'activated'   => !empty($account),
                'balanceTrx'  => trx($account['balance'] ?? 0),
                'staked'      => ['BANDWIDTH' => trx($staked['BANDWIDTH']), 'ENERGY' => trx($staked['ENERGY'])],
                'pending'     => $pending,
                'withdrawableTrx' => trx($withdrawable),
                'delayDays'   => (int) ($params['getUnfreezeDelayDays'] ?? 0),
                'energy'      => ['used' => $res['EnergyUsed'] ?? 0, 'limit' => $res['EnergyLimit'] ?? 0],
                'bandwidth'   => [
                    'stakedUsed' => $res['NetUsed'] ?? 0, 'stakedLimit' => $res['NetLimit'] ?? 0,
                    'freeUsed'   => $res['freeNetUsed'] ?? 0, 'freeLimit' => $res['freeNetLimit'] ?? 0,
                ],
                'tronPower'   => ['used' => $res['tronPowerUsed'] ?? 0, 'limit' => $res['tronPowerLimit'] ?? 0],
                'ratio'       => [
                    'energyPerTrx' => round($energyPerTrx, 2),
                    'netPerTrx'    => round($netPerTrx, 4),
                    // 举例：每天想免费转一笔 USDT（约 3 万能量）/ 一笔 TRX（约 270 带宽），大约要质押多少 TRX
                    'trxFor30kEnergy' => $energyPerTrx ? (int) ceil(30000 / $energyPerTrx) : null,
                    'trxFor300Net'    => $netPerTrx ? (int) ceil(300 / $netPerTrx) : null,
                ],
            ]);
        }

        // ---- 质押 / 解押 / 提取：节点生成 → 本地核对 → 签名 → 广播 ----
        case 'stake': {
            $net = network($config);
            $in  = body();
            $w   = loadWallet($config, $in['address'] ?? null);
            $op  = (string) ($in['op'] ?? '');
            $g   = grid($net);

            if ($op === 'withdraw') {
                $tx = $g->withdrawExpireUnfreeze($w['address']);
                [$decoded, $sig] = checkSignBroadcast($g, $tx, [
                    'type'  => Transaction::WITHDRAW_UNFREEZE,
                    'owner' => $w['address'],
                ], $w['privateKey']);
                $label = '提取到期的解押 TRX';
            } elseif ($op === 'freeze' || $op === 'unfreeze') {
                $resource = (string) ($in['resource'] ?? '');
                if (!in_array($resource, ['BANDWIDTH', 'ENERGY'], true)) {
                    fail("资源类型只能是 BANDWIDTH 或 ENERGY: {$resource}");
                }
                $amount = trim((string) ($in['amount'] ?? ''));
                if (!preg_match('/^\d+(\.\d{1,6})?$/', $amount) || bccomp($amount, '0', 6) <= 0) {
                    fail("金额格式不对（大于 0，最多 6 位小数）: {$amount}");
                }
                if ($op === 'freeze' && bccomp($amount, '1', 6) < 0) {
                    fail('一次最少质押 1 TRX');
                }
                $sun = Num::toUnits($amount, 6);
                $tx  = $op === 'freeze'
                    ? $g->freezeV2($w['address'], $sun, $resource)
                    : $g->unfreezeV2($w['address'], $sun, $resource);
                [$decoded, $sig] = checkSignBroadcast($g, $tx, [
                    'type'     => $op === 'freeze' ? Transaction::FREEZE_V2 : Transaction::UNFREEZE_V2,
                    'owner'    => $w['address'],
                    'amount'   => $sun,
                    'resource' => $resource,
                ], $w['privateKey']);
                $label = ($op === 'freeze' ? '质押 ' : '解押 ') . "{$amount} TRX → {$resource}";
            } else {
                fail("op 只能是 freeze / unfreeze / withdraw: {$op}");
            }

            ok([
                'network'    => $net['label'],
                'op'         => $op,
                'label'      => $label,
                'txid'       => $tx['txID'],
                'url'        => $net['explorer'] . '/#/transaction/' . $tx['txID'],
                'rawDataHex' => $tx['raw_data_hex'],
                'rawBytes'   => strlen($tx['raw_data_hex']) / 2,
                'decoded'    => $decoded,
                'signature'  => $sig,
            ]);
        }

        // ---- 交易记录：TronGrid 自己建的索引（/v1/...），不是节点标准接口 ----
        case 'history': {
            $net   = network($config);
            $addr  = cleanAddress($_GET['address'] ?? null);
            $g     = grid($net);
            $tAddr = fn($hex) => is_string($hex) && preg_match('/^41[0-9a-f]{40}$/i', $hex) ? Address::hexToBase58($hex) : $hex;
            $time  = fn($ms) => $ms ? date('Y-m-d H:i:s', intdiv((int) $ms, 1000)) : null;
            // TRC-10 的 asset_name：有时是 hex 编码的 ID（"31303030353335"），有时直接就是 "1000535"
            $assetId = function ($s) {
                $s = (string) $s;
                if (strlen($s) % 2 === 0 && ctype_xdigit($s)) {
                    $bin = hex2bin($s);
                    if ($bin !== false && ctype_print($bin)) {
                        return $bin;
                    }
                }
                return $s;
            };

            // 1) 所有交易：TRX 转账、调合约、质押……（原始交易 + 回执里的资源消耗）
            $txs = [];
            foreach ($g->accountTransactions($addr, 20) as $t) {
                $c = $t['raw_data']['contract'][0] ?? [];
                $v = $c['parameter']['value'] ?? [];
                $from = $tAddr($v['owner_address'] ?? '');
                $to   = $tAddr($v['to_address'] ?? ($v['contract_address'] ?? ''));
                $txs[] = [
                    'txid'      => $t['txID'] ?? '',
                    'url'       => $net['explorer'] . '/#/transaction/' . ($t['txID'] ?? ''),
                    'time'      => $time($t['block_timestamp'] ?? 0),
                    'type'      => $c['type'] ?? '?',
                    'result'    => $t['ret'][0]['contractRet'] ?? '',
                    'from'      => $from,
                    'to'        => $to,
                    'direction' => $from === $addr ? 'out' : 'in',
                    'trx'       => isset($v['amount']) && ($c['type'] ?? '') === 'TransferContract' ? trx($v['amount']) : null,
                    // TRC-10：Tron 的「原生代币」，不用合约，链本身记账；asset_name 是 hex 编码的代币 ID
                    'trc10'     => ($c['type'] ?? '') === 'TransferAssetContract' ? [
                        'id'     => $assetId($v['asset_name'] ?? ''),
                        'amount' => (string) ($v['amount'] ?? '0'),
                    ] : null,
                    'net'       => $t['net_usage'] ?? 0,
                    'energy'    => $t['energy_usage_total'] ?? 0,
                    // ret[0].fee = 这笔一共烧掉的（含创建账户费）；没有就退回 带宽费 + 能量费
                    'burnTrx'   => trx($t['ret'][0]['fee'] ?? (($t['net_fee'] ?? 0) + ($t['energy_fee'] ?? 0))),
                ];
            }

            // 2) TRC-20 转账：TronGrid 已经帮你从 Transfer 事件解好了 from / to / value
            $trc20 = [];
            foreach ($g->accountTrc20Transfers($addr, 20) as $t) {
                $info = $t['token_info'] ?? [];
                $trc20[] = [
                    'txid'      => $t['transaction_id'] ?? '',
                    'url'       => $net['explorer'] . '/#/transaction/' . ($t['transaction_id'] ?? ''),
                    'time'      => $time($t['block_timestamp'] ?? 0),
                    'from'      => $t['from'] ?? '',
                    'to'        => $t['to'] ?? '',
                    'direction' => ($t['from'] ?? '') === $addr ? 'out' : 'in',
                    'value'     => Num::fromUnits((string) ($t['value'] ?? '0'), (int) ($info['decimals'] ?? 0)),
                    'symbol'    => $info['symbol'] ?? '?',
                    'token'     => $info['address'] ?? '',
                ];
            }

            ok(['network' => $net['label'], 'address' => $addr, 'transactions' => $txs, 'trc20' => $trc20]);
        }

        // ---- 签名登录（签名 + 反推 + 验签，一次演示完） ----
        case 'sign': {
            $in      = body();
            $w       = loadWallet($config, $in['address'] ?? null);
            $message = (string) ($in['message'] ?? '');
            if ($message === '') {
                $message = "登录 example.com\n地址: {$w['address']}\nNonce: " . bin2hex(random_bytes(8)) . "\n时间: " . date('c');
            }

            $sig       = new Signature();
            $signature = $sig->sign($message, $w['privateKey']);
            ok([
                'message'   => $message,
                'hash'      => '0x' . Signature::hashMessage($message),
                'signature' => $signature,
                'recovered' => $sig->recover($message, $signature),
                'claimed'   => $w['address'],
                'verified'  => $sig->verify($message, $signature, $w['address']),
                'tampered'  => $sig->verify($message . ' ', $signature, $w['address']), // 期望 false
            ]);
        }

        default:
            fail("未知 action: {$action}", 404);
    }
} catch (\Throwable $e) {
    fail($e->getMessage(), 500);
}
