<?php
declare(strict_types=1);

/**
 * GET /api/client/trading-terminal
 * Returns the data backing the terminal's Positions, Orders, History,
 * Transactions, and Assets tabs.
 */

use CIQ\Db;
use CIQ\Lib\Pricing;
use CIQ\Middleware\AuthGuard;

$user = AuthGuard::requireClient();
$pdo = Db::pdo();
$uid = $user['id'];

$positionsStmt = $pdo->prepare(
    'SELECT id, symbol, asset, side, quantity_minor, entry_price_usd,
            current_price_usd, realized_pnl_minor, status, created_at, updated_at
       FROM positions WHERE user_id = :uid ORDER BY updated_at DESC'
);
$positionsStmt->execute([':uid' => $uid]);
$positions = [];
foreach ($positionsStmt->fetchAll() as $position) {
    try {
        $live = Pricing::usdPrice((string)$position['asset']);
        $position['current_price_usd'] = $live;
    } catch (\Throwable) {
        $live = (float)$position['current_price_usd'];
    }
    $qty = (int)$position['quantity_minor'];
    $scale = 10 ** Pricing::decimals((string)$position['asset']);
    $direction = strtolower((string)$position['side']) === 'short' ? -1 : 1;
    $position['quantity_minor'] = $qty;
    $position['unrealized_pnl_usd'] = (($live - (float)$position['entry_price_usd'])
        * ($qty / $scale) * $direction);
    $positions[] = $position;
}

$ordersStmt = $pdo->prepare(
    'SELECT id, symbol, asset, side, order_type, quantity_minor, limit_price_usd,
            filled_quantity_minor, avg_fill_price_usd, status, created_at, updated_at
       FROM orders WHERE user_id = :uid ORDER BY created_at DESC'
);
$ordersStmt->execute([':uid' => $uid]);

$tradesStmt = $pdo->prepare(
        'SELECT id, from_asset, from_amount_minor, to_asset, to_amount_minor, rate,
            from_price_usd, to_price_usd, execution_result, pnl_bps,
            debit_tx_id, credit_tx_id, trade_kind, position_id, created_at
       FROM trades WHERE user_id = :uid ORDER BY created_at DESC LIMIT 200'
);
$tradesStmt->execute([':uid' => $uid]);

$txStmt = $pdo->prepare(
    'SELECT id, type, asset, amount_minor, description, status, created_at
       FROM transactions WHERE user_id = :uid ORDER BY created_at DESC LIMIT 200'
);
$txStmt->execute([':uid' => $uid]);

$balStmt = $pdo->prepare(
    'SELECT fiat_minor, fiat_currency, btc_sat, eth_wei_e9, usdt_minor, card_minor,
            sol_lamport, bnb_sat, doge_sat, trx_sun, usdc_minor, bch_sat, link_gwei
       FROM balances WHERE user_id = :uid'
);
$balStmt->execute([':uid' => $uid]);

ciq_json([
    'positions' => $positions,
    'orders' => $ordersStmt->fetchAll(),
    'trades' => $tradesStmt->fetchAll(),
    'transactions' => $txStmt->fetchAll(),
    'assets' => $balStmt->fetch() ?: [],
]);