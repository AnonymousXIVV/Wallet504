<?php
declare(strict_types=1);

/**
 * POST /api/client/positions/{position_id}/close
 *
 * Settles an open simulated position at the current USD price. The asset
 * quantity is debited, USD proceeds are credited, two ledger legs are
 * written, a closing trade is recorded, and the position is marked closed.
 * Everything happens in one SQLite write transaction.
 */

use CIQ\AuditLog;
use CIQ\Db;
use CIQ\Lib\Pricing;
use CIQ\Middleware\AuthGuard;
use CIQ\Ulid;

$user = AuthGuard::requireClient();
$id = trim((string)($_GET['position_id'] ?? ''));
if ($id === '') ciq_error('bad_request', 'position id is required', 400);

$pdo = Db::pdo();
$positionStmt = $pdo->prepare(
    'SELECT id, user_id, symbol, asset, side, quantity_minor, entry_price_usd,
            current_price_usd, realized_pnl_minor, status, created_at, updated_at
       FROM positions
       WHERE id = :id AND user_id = :uid AND status = \'Open\'
       LIMIT 1'
);
$positionStmt->execute([':id' => $id, ':uid' => $user['id']]);
$position = $positionStmt->fetch();
if (!$position) ciq_error('not_found', 'open position not found', 404);

$asset = strtoupper((string)$position['asset']);
$quantity = (int)$position['quantity_minor'];
if ($quantity <= 0 || $asset === 'USD') {
    ciq_error('unprocessable', 'position cannot be settled', 422);
}

try {
    $closePrice = Pricing::usdPrice($asset);
    $decimals = Pricing::decimals($asset);
    $assetScale = 10 ** $decimals;
    $closeProceedsUsd = (int)floor(($quantity / $assetScale) * $closePrice * 100);
    $entryCostUsd = (int)floor(($quantity / $assetScale) * (float)$position['entry_price_usd'] * 100);
} catch (\Throwable $e) {
    ciq_error('pricing_unavailable', 'live price data is currently unavailable — try again shortly.', 503);
}
if ($closeProceedsUsd <= 0) {
    ciq_error('unprocessable', 'position value rounds to zero at the current price', 422);
}

$direction = strtolower((string)$position['side']) === 'short' ? -1 : 1;
$realizedPnl = ($closeProceedsUsd - $entryCostUsd) * $direction;
$isShort = $direction < 0;
$fromAsset = $isShort ? 'USD' : $asset;
$fromAmount = $isShort ? $closeProceedsUsd : $quantity;
$toAsset = $isShort ? $asset : 'USD';
$toAmount = $isShort ? $quantity : $closeProceedsUsd;
$now = gmdate('Y-m-d\TH:i:s\Z');
$tradeId = Ulid::generate();
$debitTxId = Ulid::generate();
$creditTxId = Ulid::generate();
$description = sprintf(
    'Position close %s %s @ %s USD (realized P&L %d cents)',
    $position['side'],
    $asset,
    number_format($closePrice, 8, '.', ''),
    $realizedPnl
);
$fromColumn = Pricing::balanceColumn($fromAsset);
$toColumn = Pricing::balanceColumn($toAsset);

$pdo->exec('BEGIN IMMEDIATE');
try {
    $balanceStmt = $pdo->prepare(
        "SELECT $fromColumn AS from_minor
           FROM balances
          WHERE user_id = :uid"
    );
    $balanceStmt->execute([':uid' => $user['id']]);
    $balance = $balanceStmt->fetch();
    if (!$balance) {
        $pdo->exec('ROLLBACK');
        ciq_error('not_found', 'no balance row for this user', 404);
    }
    if ((int)$balance['from_minor'] < $fromAmount) {
        $pdo->exec('ROLLBACK');
        ciq_error('insufficient_funds', "insufficient $fromAsset balance to close this position", 422);
    }

    $updateBalance = $pdo->prepare(
        "UPDATE balances
            SET $fromColumn = $fromColumn - :from_amount,
                $toColumn = $toColumn + :to_amount,
                updated_at = :now
          WHERE user_id = :uid
            AND $fromColumn >= :from_check"
    );
    $updateBalance->execute([
        ':from_amount' => $fromAmount,
        ':to_amount' => $toAmount,
        ':now' => $now,
        ':uid' => $user['id'],
        ':from_check' => $fromAmount,
    ]);
    if ($updateBalance->rowCount() !== 1) {
        $pdo->exec('ROLLBACK');
        ciq_error('insufficient_funds', 'position asset balance changed before settlement', 422);
    }

    $ledger = $pdo->prepare(
        "INSERT INTO transactions
            (id, user_id, type, asset, amount_minor, description, status, created_by, created_at)
         VALUES (:id, :uid, 'Trade', :asset, :amount, :description, 'Completed', NULL, :now)"
    );
    $ledger->execute([
        ':id' => $debitTxId, ':uid' => $user['id'], ':asset' => $fromAsset,
        ':amount' => -$fromAmount, ':description' => $description, ':now' => $now,
    ]);
    $ledger->execute([
        ':id' => $creditTxId, ':uid' => $user['id'], ':asset' => $toAsset,
        ':amount' => $toAmount, ':description' => $description, ':now' => $now,
    ]);

    $trade = $pdo->prepare(
        "INSERT INTO trades
            (id, user_id, from_asset, from_amount_minor, to_asset, to_amount_minor,
             rate, from_price_usd, to_price_usd, debit_tx_id, credit_tx_id,
             execution_result, pnl_bps, trade_kind, position_id, created_at)
         VALUES
            (:id, :uid, :from_asset, :from_amount, :to_asset, :to_amount,
             :rate, :from_price, :to_price, :debit_tx, :credit_tx,
             'market', :pnl_bps, 'close', :position_id, :now)"
    );
    $pnlBps = $entryCostUsd > 0 ? (int)round(($realizedPnl / $entryCostUsd) * 10000) : 0;
    $trade->execute([
        ':id' => $tradeId,
        ':uid' => $user['id'],
        ':from_asset' => $fromAsset,
        ':from_amount' => $fromAmount,
        ':to_asset' => $toAsset,
        ':to_amount' => $toAmount,
        ':rate' => $isShort ? (1 / $closePrice) : $closePrice,
        ':from_price' => $isShort ? 1.0 : $closePrice,
        ':to_price' => $isShort ? $closePrice : 1.0,
        ':debit_tx' => $debitTxId,
        ':credit_tx' => $creditTxId,
        ':pnl_bps' => $pnlBps,
        ':position_id' => $id,
        ':now' => $now,
    ]);

    $updatePosition = $pdo->prepare(
        "UPDATE positions
            SET status = 'Closed',
                current_price_usd = :close_price,
                realized_pnl_minor = :realized_pnl,
                updated_at = :now
          WHERE id = :id AND user_id = :uid AND status = 'Open'"
    );
    $updatePosition->execute([
        ':close_price' => $closePrice,
        ':realized_pnl' => $realizedPnl,
        ':now' => $now,
        ':id' => $id,
        ':uid' => $user['id'],
    ]);
    if ($updatePosition->rowCount() !== 1) {
        throw new RuntimeException('position was changed before it could be closed');
    }

    AuditLog::record([
        'target_user_id' => $user['id'],
        'action' => 'client.position_close',
        'after' => [
            'position_id' => $id,
            'trade_id' => $tradeId,
            'realized_pnl_minor' => $realizedPnl,
            'close_price_usd' => $closePrice,
        ],
    ]);
    $pdo->exec('COMMIT');
} catch (\Throwable $e) {
    try { $pdo->exec('ROLLBACK'); } catch (\Throwable) {}
    throw $e;
}

$responseBalanceStmt = $pdo->prepare(
    "SELECT fiat_minor, $fromColumn AS from_minor, $toColumn AS to_minor
       FROM balances WHERE user_id = :uid"
);
$responseBalanceStmt->execute([':uid' => $user['id']]);
$newBalance = $responseBalanceStmt->fetch();
if (!$newBalance) {
    ciq_error('not_found', 'balance row disappeared after settlement', 404);
}
ciq_json([
    'closed' => true,
    'position_id' => $id,
    'trade' => [
        'id' => $tradeId,
        'trade_kind' => 'close',
        'from_asset' => $fromAsset,
        'from_amount_minor' => $fromAmount,
        'to_asset' => $toAsset,
        'to_amount_minor' => $toAmount,
        'rate' => $isShort ? (1 / $closePrice) : $closePrice,
        'realized_pnl_minor' => $realizedPnl,
        'debit_tx_id' => $debitTxId,
        'credit_tx_id' => $creditTxId,
        'created_at' => $now,
    ],
    'position' => [
        'id' => $id,
        'status' => 'Closed',
        'realized_pnl_minor' => $realizedPnl,
        'current_price_usd' => $closePrice,
    ],
    'balances' => [
        'fiat_minor' => (int)$newBalance['fiat_minor'],
        $fromAsset => (int)$newBalance['from_minor'],
        $toAsset => (int)$newBalance['to_minor'],
        'updated_at' => $now,
    ],
]);