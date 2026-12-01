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
        ],
    ],

    // 生成的钱包（含明文私钥）存这里，已在 .gitignore 里
    'wallet_dir' => __DIR__ . '/wallets',
];
