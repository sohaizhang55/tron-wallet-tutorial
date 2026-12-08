[English](README.md) | **中文**

# Tron 钱包入门（Nile 测试网）

用 PHP 手写 Tron 钱包的底层逻辑：生成密钥、Base58Check 地址、HD 派生、TIP-191 消息签名。
网页由 Python 标准库做 host + 路由，PHP 通过 php-cgi 执行。

> ⚠ **仅用于测试网学习。** `wallets/` 里的私钥是明文保存的；`server.py` 默认只监听 `127.0.0.1`，不要部署到公网。
> 不要把这里生成的私钥或助记词拿去存真实资产。

## 跑起来

需要 PHP 8.1+（带 gmp、bcmath、curl 扩展，以及 php-cgi）、Composer、Python 3.8+。

```bash
composer install
python server.py          # 打开 http://127.0.0.1:8001
```

默认端口 8001，可以和 EVM 版（8000）同时开着对照。启动时会用 Composer 的平台检查确认 php-cgi 的版本和扩展；
php-cgi 读的 php.ini 可能和命令行 `php` 不是同一个，缺扩展时按提示去改对应的 php.ini。

| 路由 | 功能 | 连链 |
|---|---|---|
| `/` | 总览：水龙头、Tron 和 EVM 对照表 | — |
| `/create` | 创建钱包：T 地址、hex 地址、对应的 EVM 地址 | 离线 |
| `/hd` | HD 钱包：`m/44'/195'/0'/0/i` 派生，附以太坊路径对照 | 离线 |
| `/sign` | 签名登录：TIP-191 签名 + 反推地址验签 | 离线 |
| `/balance` | 余额 + 资源：TRX、USDT、激活状态、质押、带宽、能量、当前单价 | Nile |
| `/send` | 转账：TRX 或 TRC-20，节点生成 → 本地核对 → 本地签名 → 广播，显示扣了多少带宽 / 能量 / TRX | Nile |
| `/history` | 交易记录：TronGrid 索引的交易和 TRC-20 转账 | Nile |
| `/stake` | 质押：Stake 2.0 质押换能量 / 带宽、解押、提取，显示当前「汇率」 | Nile |

## 一笔 TRX 转账的流程

```
1. POST /wallet/createtransaction     节点生成未签名交易：raw_data(JSON) + raw_data_hex(protobuf) + txID
2. 本地核对                            sha256(raw_data_hex) == txID，并解开 protobuf 比对收款人、金额
3. 本地签名                            secp256k1 签 txID → r + s + v（65 字节）
4. POST /wallet/broadcasttransaction  广播
5. POST /wallet/gettransactioninfobyid 回执：区块、消耗的带宽 / 能量、烧掉的 TRX
```

- 真正被签名、上链的是 `raw_data_hex`，`raw_data` 只是给人看的；只看 JSON 就签，恶意节点可以在 hex 里换掉收款人。
  所以 `src/Transaction.php` 会用 `src/Protobuf.php` 自己解开 hex 核对，对不上就拒绝签名。
- Tron 交易没有 nonce 和 chainId，靠 `ref_block`（引用最近的块）+ `expiration`（过期时间）防重放。

## TRC-20

TRC-20 就是 ERC-20 搬到 Tron：函数签名、选择器、ABI 编码完全一样，`transfer(address,uint256)` 的选择器同样是 `a9059cbb`。
唯一区别是 ABI 里的 address 参数要用 20 字节：T 地址解成 `41…` 后去掉 `41`，再左补 0 到 32 字节。

| 动作 | 接口 | 以太坊对应 |
|---|---|---|
| 读余额 / symbol / decimals | `/wallet/triggerconstantcontract`（只读，不花钱） | `eth_call` |
| 估算能量 | 同上，返回 `energy_used` | `eth_estimateGas` |
| 转账 | `/wallet/triggersmartcontract` 生成交易 → 核对 → 签名 → 广播 | 本地拼交易 → `eth_sendRawTransaction` |

- 转 TRC-20 要消耗**能量**，没有免费额度；没质押就按单价烧 TRX。
- 例外：合约可以设置由部署者承担能量（`/wallet/getcontract` 的 `consume_user_resource_percent` = 调用者承担的百分比，为 0 时节点省略；
  `origin_energy_limit` = 部署者每笔最多承担多少）。Nile 的测试 USDT 就是 0%，能量全由部署者付，回执里体现为 `origin_energy_usage`。
- 免费带宽不够一整笔时**不会部分抵扣**，整笔按带宽单价烧 TRX。
- `fee_limit`：最多愿意烧多少 TRX 买能量，超了交易失败（`OUT_OF_ENERGY`），已烧的不退。所以发之前先模拟执行估算，余额不够也先拦下。
- 核对时除了 txID，还要解开 calldata 比对收款人和金额。
- 代币余额记在合约里，未激活的地址也能收、能持有 TRC-20，但没 TRX 付手续费就转不出去。

示例代币：Nile 测试 USDT `TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf`（链上核对过 symbol=USDT、decimals=6），在 `config.php` 的 `demo_trc20`。

## 质押（Stake 2.0）

| 操作 | 接口 | 合约类型 | 说明 |
|---|---|---|---|
| 质押 | `/wallet/freezebalancev2` | 54 FreezeBalanceV2 | TRX 锁住，立刻拿到带宽或能量上限，同时得到等量 TRON Power（投票权） |
| 解押 | `/wallet/unfreezebalancev2` | 55 UnfreezeBalanceV2 | 资源立刻减少，TRX 进入等待期（链参数 `getUnfreezeDelayDays`，Nile 为 1 天） |
| 提取 | `/wallet/withdrawexpireunfreeze` | 56 WithdrawExpireUnfreeze | 等待期满后手动提回余额，不会自动回来 |

- 分到多少资源按**全网份额**算，不是固定汇率：`你的质押 ÷ 全网质押 × 全网资源总量`（`getaccountresource` 的 `TotalEnergyWeight` / `TotalEnergyLimit` 等）。
- 资源类型在 protobuf 里是枚举，`BANDWIDTH = 0` 是默认值，所以质押带宽的交易里干脆没有这个字段。
- 质押得到的资源还能代理给别的地址用（`delegateresource`），这就是能量租赁的原理。

## 交易记录

节点（和以太坊节点一样）没有「按地址列交易」的接口。TronGrid 自己建了索引：

- `/v1/accounts/{地址}/transactions`：所有交易（TRX、TRC-10、调合约、质押…）
- `/v1/accounts/{地址}/transactions/trc20`：TRC-20 转账，已从 Transfer 事件解好 from / to / value

这和以太坊上要靠 Etherscan 这类索引服务是同一个道理。

## 带宽和能量

每笔交易先用资源抵扣，不够的部分才按单价烧 TRX：

```
带宽：质押得到的带宽 → 每天免费带宽（激活账户 600 点）→ 烧 TRX
能量：质押得到的能量 → 烧 TRX（没有免费额度）
```

- 普通 TRX 转账只用带宽，免费额度通常够用。
- TRC-20 转账（USDT 等）、调用合约还要用能量。
- 单价是链参数（`/wallet/getchainparameters` 的 `getTransactionFee`、`getEnergyFee`），由超级代表投票决定。
- 地址第一次收到 TRX 时才在链上「激活」，发送方额外付创建账户费；以太坊没有这一项。

## Tron 和以太坊（EVM）的关系

钥匙这一层几乎一样：

```
私钥 --secp256k1--> 公钥 --keccak256 取后 20 字节--> 地址主体
                                                  ├─ 0x + 主体                 以太坊地址
                                                  └─ Base58Check(41 + 主体)     Tron 地址 T…
```

| | 以太坊 / BSC | Tron |
|---|---|---|
| 地址 | `0x` + 20 字节 | Base58Check(`41` + 20 字节)，自带 4 字节校验和 |
| HD 路径 | `m/44'/60'/0'/0/i` | `m/44'/195'/0'/0/i` |
| 签名前缀 | `\x19Ethereum Signed Message:\n` | `\x19TRON Signed Message:\n` |
| 原生币小数位 | 18（wei） | 6（sun） |
| 节点接口 | JSON-RPC（`eth_*`） | TronGrid HTTP API（`/wallet/*`） |
| 交易编码 | RLP | protobuf |
| 手续费 | gas × gasPrice | 带宽 + 能量 |

- **同一个私钥**：Tron 地址和以太坊地址是同 20 个字节，只是写法不同。
- **同一句助记词**：走 195 和 60 两条路径，得到的是两把不同的私钥。

## Nile 测试网

| | |
|---|---|
| 节点 API | https://nile.trongrid.io （不需要 API key） |
| 区块浏览器 | https://nile.tronscan.org |
| 水龙头 | https://nileex.io/join/getJoinPage |

网络配置在 `config.php`，加网络只改这里。

## 代码结构

```
server.py          host + 路由（Python 标准库）
config.php         网络配置
src/
  Base58.php       Base58Check 编解码
  Address.php      T 地址 / 41 hex 地址 / EVM 地址互转
  Wallet.php       生成密钥、私钥 → 地址
  Hd.php           BIP39 助记词 + BIP32/44 派生
  Signature.php    TIP-191 消息签名、验签
  Num.php          大数与单位换算（sun ↔ TRX）
  TronGrid.php     TronGrid HTTP API 客户端（/wallet/*）
  Protobuf.php     最小 protobuf 读取器（解交易用）
  Transaction.php  交易核对、签名
  Trc20.php        TRC-20：余额、ABI 编码、calldata 解码、能量估算
web/
  api.php          JSON 接口（server.py 经 php-cgi 转过来）
  layout.html      页面外壳
  pages/           各功能页
  static/          共享 css / js
wallets/           生成的钱包（明文私钥，已 gitignore）
```

`Address`、`Wallet`、`Hd` 用公认测试向量验证过：
`abandon ×11 about` 派生出 `TUEZSdKsoDHQMeZwihtdoBiN46zxhGWYdH`（195 路径）和 `0x9858EfFD232B4033E47d90003D41EC34EcaEda94`（60 路径），和标准钱包一致。
