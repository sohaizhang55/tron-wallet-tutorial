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
web/
  api.php          JSON 接口（server.py 经 php-cgi 转过来）
  layout.html      页面外壳
  pages/           各功能页
  static/          共享 css / js
wallets/           生成的钱包（明文私钥，已 gitignore）
```

`Address`、`Wallet`、`Hd` 用公认测试向量验证过：
`abandon ×11 about` 派生出 `TUEZSdKsoDHQMeZwihtdoBiN46zxhGWYdH`（195 路径）和 `0x9858EfFD232B4033E47d90003D41EC34EcaEda94`（60 路径），和标准钱包一致。
