**English** | [中文](README.zh.md)

# Tron Wallet Basics (Nile Testnet)

Tron wallet internals written by hand in PHP: key generation, Base58Check addresses, HD derivation, and TIP-191 message signing.
The web pages are hosted and routed by the Python standard library; PHP runs through php-cgi.

> ⚠ **For testnet learning only.** Private keys in `wallets/` are stored in plaintext; `server.py` listens only on `127.0.0.1` by default. Do not deploy it to the public internet.
> Never use private keys or mnemonics generated here to hold real assets.

## Getting started

Requires PHP 8.1+ (with the gmp, bcmath and curl extensions, plus php-cgi), Composer, and Python 3.8+.

```bash
composer install
python server.py          # open http://127.0.0.1:8001
```

The default port is 8001, so it can run alongside the EVM version (port 8000) for side-by-side comparison. On startup, Composer's platform check is used to confirm the php-cgi version and extensions.
php-cgi may read a different php.ini from the command-line `php`; if an extension is missing, follow the prompt and edit the corresponding php.ini.

| Route | Function | Network |
|---|---|---|
| `/` | Overview: faucet, Tron vs. EVM comparison table | — |
| `/create` | Create wallet: T address, hex address, corresponding EVM address | Offline |
| `/hd` | HD wallet: `m/44'/195'/0'/0/i` derivation, with the Ethereum path for comparison | Offline |
| `/sign` | Sign-in: TIP-191 signature + verification by recovering the address | Offline |
| `/balance` | Balance + resources: TRX, USDT, activation status, staking, bandwidth, energy, current unit prices | Nile |
| `/send` | Transfer: TRX or TRC-20; node builds → local check → local signing → broadcast; shows how much bandwidth / energy / TRX was consumed | Nile |
| `/history` | Transaction history: transactions and TRC-20 transfers indexed by TronGrid | Nile |
| `/stake` | Staking: Stake 2.0 stake for energy / bandwidth, unstake, withdraw; shows the current "exchange rate" | Nile |

## How a TRX transfer works

```
1. POST /wallet/createtransaction     Node builds the unsigned transaction: raw_data(JSON) + raw_data_hex(protobuf) + txID
2. Local check                         sha256(raw_data_hex) == txID, and decode the protobuf to compare recipient and amount
3. Local signing                       secp256k1-sign txID → r + s + v (65 bytes)
4. POST /wallet/broadcasttransaction  Broadcast
5. POST /wallet/gettransactioninfobyid Receipt: block, bandwidth / energy consumed, TRX burned
```

- What actually gets signed and goes on-chain is `raw_data_hex`; `raw_data` is only for humans to read. If you sign after looking only at the JSON, a malicious node can swap the recipient inside the hex.
  That is why `src/Transaction.php` uses `src/Protobuf.php` to decode the hex itself and check it, refusing to sign on any mismatch.
- Tron transactions have no nonce and no chainId; replay protection comes from `ref_block` (a reference to a recent block) + `expiration` (an expiry time).

## TRC-20

TRC-20 is ERC-20 moved to Tron: function signatures, selectors and ABI encoding are exactly the same, and the selector for `transfer(address,uint256)` is likewise `a9059cbb`.
The only difference is that address parameters in the ABI must be 20 bytes: decode the T address to `41…`, drop the `41`, then left-pad with zeros to 32 bytes.

| Action | Endpoint | Ethereum equivalent |
|---|---|---|
| Read balance / symbol / decimals | `/wallet/triggerconstantcontract` (read-only, free) | `eth_call` |
| Estimate energy | Same as above, returns `energy_used` | `eth_estimateGas` |
| Transfer | `/wallet/triggersmartcontract` builds the transaction → check → sign → broadcast | Build the transaction locally → `eth_sendRawTransaction` |

- TRC-20 transfers consume **energy**, and there is no free allowance; without staking, TRX is burned at the unit price.
- Exception: a contract can make the deployer cover the energy (`consume_user_resource_percent` from `/wallet/getcontract` = the percentage paid by the caller, omitted by the node when it is 0;
  `origin_energy_limit` = the most the deployer will cover per transaction). Nile's test USDT is set to 0%, so the deployer pays all the energy; this shows up in the receipt as `origin_energy_usage`.
- If free bandwidth is not enough to cover a whole transaction, it is **not partially applied**; the entire transaction is paid for by burning TRX at the bandwidth unit price.
- `fee_limit`: the maximum TRX you are willing to burn for energy. If it is exceeded, the transaction fails (`OUT_OF_ENERGY`) and the TRX already burned is not refunded. So simulate the call to estimate energy before sending, and block the transfer early if the balance is insufficient.
- Besides the txID, the check also decodes the calldata to compare the recipient and amount.
- Token balances are recorded in the contract. An address that has not been activated can still receive and hold TRC-20 tokens, but without TRX to pay fees it cannot transfer them out.

Example token: Nile test USDT `TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf` (symbol=USDT and decimals=6 verified on-chain), set as `demo_trc20` in `config.php`.

## Staking (Stake 2.0)

| Operation | Endpoint | Contract type | Notes |
|---|---|---|---|
| Stake | `/wallet/freezebalancev2` | 54 FreezeBalanceV2 | TRX is locked; you immediately get bandwidth or energy capacity, plus an equal amount of TRON Power (voting rights) |
| Unstake | `/wallet/unfreezebalancev2` | 55 UnfreezeBalanceV2 | Resources drop immediately; TRX enters a waiting period (chain parameter `getUnfreezeDelayDays`, 1 day on Nile) |
| Withdraw | `/wallet/withdrawexpireunfreeze` | 56 WithdrawExpireUnfreeze | After the waiting period ends, withdraw manually back to your balance; it does not return automatically |

- The resources you get are based on your **share of the whole network**, not a fixed rate: `your stake ÷ total network stake × total network resources` (`TotalEnergyWeight` / `TotalEnergyLimit` etc. from `getaccountresource`).
- The resource type is an enum in protobuf, and `BANDWIDTH = 0` is the default value, so a transaction staking for bandwidth simply omits that field.
- Resources obtained by staking can also be delegated to other addresses (`delegateresource`); this is how energy rental works.

## Transaction history

Nodes (like Ethereum nodes) have no "list transactions by address" endpoint. TronGrid builds its own index:

- `/v1/accounts/{address}/transactions`: all transactions (TRX, TRC-10, contract calls, staking…)
- `/v1/accounts/{address}/transactions/trc20`: TRC-20 transfers, with from / to / value already decoded from the Transfer event

This is the same reason Ethereum relies on indexing services such as Etherscan.

## Bandwidth and energy

Each transaction is paid for with resources first; only the shortfall is covered by burning TRX at the unit price:

```
Bandwidth: bandwidth from staking → daily free bandwidth (600 points for activated accounts) → burn TRX
Energy:    energy from staking → burn TRX (no free allowance)
```

- A plain TRX transfer uses only bandwidth, and the free allowance is usually enough.
- TRC-20 transfers (USDT etc.) and contract calls also use energy.
- Unit prices are chain parameters (`getTransactionFee` and `getEnergyFee` from `/wallet/getchainparameters`), decided by Super Representative votes.
- An address is only "activated" on-chain the first time it receives TRX, and the sender pays an extra account-creation fee; Ethereum has no equivalent.

## How Tron relates to Ethereum (EVM)

The key layer is almost identical:

```
private key --secp256k1--> public key --keccak256, last 20 bytes--> address body
                                                                    ├─ 0x + body                Ethereum address
                                                                    └─ Base58Check(41 + body)   Tron address T…
```

| | Ethereum / BSC | Tron |
|---|---|---|
| Address | `0x` + 20 bytes | Base58Check(`41` + 20 bytes), with a built-in 4-byte checksum |
| HD path | `m/44'/60'/0'/0/i` | `m/44'/195'/0'/0/i` |
| Signing prefix | `\x19Ethereum Signed Message:\n` | `\x19TRON Signed Message:\n` |
| Native coin decimals | 18 (wei) | 6 (sun) |
| Node API | JSON-RPC (`eth_*`) | TronGrid HTTP API (`/wallet/*`) |
| Transaction encoding | RLP | protobuf |
| Fees | gas × gasPrice | bandwidth + energy |

- **Same private key**: the Tron address and the Ethereum address are the same 20 bytes, just written differently.
- **Same mnemonic**: following the 195 and 60 paths gives two different private keys.

## Nile testnet

| | |
|---|---|
| Node API | https://nile.trongrid.io (no API key needed) |
| Block explorer | https://nile.tronscan.org |
| Faucet | https://nileex.io/join/getJoinPage |

Network configuration lives in `config.php`; to add a network, change only that file.

## Code structure

```
server.py          host + routing (Python standard library)
config.php         network configuration
src/
  Base58.php       Base58Check encoding/decoding
  Address.php      conversion between T address / 41 hex address / EVM address
  Wallet.php       key generation, private key → address
  Hd.php           BIP39 mnemonic + BIP32/44 derivation
  Signature.php    TIP-191 message signing and verification
  Num.php          big numbers and unit conversion (sun ↔ TRX)
  TronGrid.php     TronGrid HTTP API client (/wallet/*)
  Protobuf.php     minimal protobuf reader (for decoding transactions)
  Transaction.php  transaction checking and signing
  Trc20.php        TRC-20: balances, ABI encoding, calldata decoding, energy estimation
web/
  api.php          JSON API (forwarded from server.py via php-cgi)
  layout.html      page shell
  pages/           feature pages
  static/          shared css / js
wallets/           generated wallets (plaintext private keys, gitignored)
```

`Address`, `Wallet` and `Hd` have been verified against well-known test vectors:
`abandon ×11 about` derives `TUEZSdKsoDHQMeZwihtdoBiN46zxhGWYdH` (195 path) and `0x9858EfFD232B4033E47d90003D41EC34EcaEda94` (60 path), matching standard wallets.
