<?php
// 网络配置。前端下拉框里的网络就是这里的 networks；加网络只改这里。
// 仅测试网教学，别往这里放主网。

return [
    'default_network' => 'nile',

    'networks' => [
        'nile' => [
            'label'         => 'Nile',
            'chain'         => 'Tron Nile 测试网',
            // TronGrid 的 HTTP API（/wallet/...、/v1/...），Nile 不需要 API key
            'api_url'       => 'https://nile.trongrid.io',
            'api_key'       => '',   // 主网 TronGrid 要申请 key；Nile 留空即可
            'native_symbol' => 'TRX',
            'explorer'      => 'https://nile.tronscan.org',
            'faucet'        => 'https://nileex.io/join/getJoinPage',
            // 示例 TRC-20：Nile 测试 USDT（上面的水龙头能领）。已链上核对 symbol=USDT、decimals=6
            'demo_trc20'    => 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf',
            'demo_symbol'   => 'USDT',
            // 调合约时最多愿意烧多少 sun 买能量（30 TRX）。超了交易失败，已烧的不退
            'fee_limit'     => 30_000_000,
        ],
    ],

    // 生成的钱包（含明文私钥）存这里，已在 .gitignore 里
    'wallet_dir' => __DIR__ . '/wallets',
];
