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
