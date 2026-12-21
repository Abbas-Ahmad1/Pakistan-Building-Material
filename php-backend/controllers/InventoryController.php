<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Idempotency;
use App\Core\Request;
use App\Core\Response;
use PDO;

class InventoryController
{
    /**
     * GET /api/inventory/summary (Valuation & Health KPIs)
     */
    public function summary(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $requestedBranch = $request->query('branch_id');
        if (!$isAdmin && $requestedBranch !== null && $requestedBranch !== '' && (int)$requestedBranch !== (int)$session['branchId']) {
            Response::error('Forbidden: cashiers can only view their own branch.', 403);
            return;
        }
        $branchId = $isAdmin ? (int)($requestedBranch ?: $session['branchId']) : (int)$session['branchId'];

        $pdo = Database::getConnection();

        // Calculate valuation using branch stock
        $stmt = $pdo->prepare("
            SELECT 
                COUNT(DISTINCT p.id) as total_products,
                COALESCE(SUM(COALESCE(bs.current_stock, 0)), 0) as total_units,
                " . ($isAdmin ? "COALESCE(SUM(COALESCE(bs.current_stock, 0) * p.purchase_price), 0) as total_cost_value," : "0 as total_cost_value,") . "
                COALESCE(SUM(COALESCE(bs.current_stock, 0) * p.selling_price), 0) as total_retail_value,
                SUM(CASE WHEN COALESCE(bs.current_stock, 0) <= 0 THEN 1 ELSE 0 END) as out_of_stock_count,
                SUM(CASE WHEN COALESCE(bs.current_stock, 0) > 0 AND COALESCE(bs.current_stock, 0) <= COALESCE(bs.minimum_stock, p.minimum_stock) THEN 1 ELSE 0 END) as low_stock_count
            FROM products p
            LEFT JOIN branch_stocks bs ON p.id = bs.product_id AND bs.branch_id = ?
            WHERE p.status = 'active'
        ");
        $stmt->execute([$branchId]);
        $summary = $stmt->fetch(PDO::FETCH_ASSOC);

        // Stage G batch-based valuation for this branch:
        // SUM(remaining_quantity x batch unit_cost), retail at each
        // batch's own retail price (legacy 0.00 -> product price).
        // Branch stock beyond batch cover (pre-batch legacy stock) is
        // valued at the product purchase/selling price as fallback.
        $valStmt = $pdo->prepare("
            SELECT
              COALESCE(SUM(ib.remaining_quantity * ib.unit_cost), 0) AS batch_cost,
              COALESCE(SUM(ib.remaining_quantity *
                CASE WHEN ib.retail_selling_price > 0 THEN ib.retail_selling_price
                     ELSE p.selling_price END), 0) AS batch_retail
            FROM inventory_batches ib
            JOIN products p ON p.id = ib.product_id
            WHERE ib.branch_id = ? AND ib.remaining_quantity > 0 AND p.status = 'active'
        ");
        $valStmt->execute([$branchId]);
        $batchVal = $valStmt->fetch(PDO::FETCH_ASSOC);
        $fallbackStmt = $pdo->prepare("
            SELECT
              COALESCE(SUM(GREATEST(COALESCE(bs.current_stock, 0) - COALESCE(b.batch_qty, 0), 0)
                * p.purchase_price), 0) AS fallback_cost,
              COALESCE(SUM(GREATEST(COALESCE(bs.current_stock, 0) - COALESCE(b.batch_qty, 0), 0)
                * p.selling_price), 0) AS fallback_retail
            FROM products p
            LEFT JOIN branch_stocks bs ON bs.product_id = p.id AND bs.branch_id = ?
            LEFT JOIN (
              SELECT product_id, SUM(remaining_quantity) AS batch_qty
              FROM inventory_batches WHERE branch_id = ? AND remaining_quantity > 0
              GROUP BY product_id
            ) b ON b.product_id = p.id
            WHERE p.status = 'active'
        ");
        $fallbackStmt->execute([$branchId, $branchId]);
        $fallbackVal = $fallbackStmt->fetch(PDO::FETCH_ASSOC);

        $costVal = $isAdmin
            ? round((float)$batchVal['batch_cost'] + (float)$fallbackVal['fallback_cost'], 2)
            : 0.0;
        $retailVal = round((float)$batchVal['batch_retail'] + (float)$fallbackVal['fallback_retail'], 2);
        $potentialProfit = $isAdmin ? round($retailVal - $costVal, 2) : 0.0;
        $marginPct = ($isAdmin && $retailVal > 0) ? round(($potentialProfit / $retailVal) * 100, 2) : 0.00;

        Response::success([
            'branch_id'          => $branchId,
            'total_products'     => (int)$summary['total_products'],
            // Alias: inventory KPI card reads total_items.
            'total_items'        => (int)$summary['total_products'],
            'total_units'        => (float)$summary['total_units'],
            'total_cost_value'   => $costVal,
            'total_retail_value' => $retailVal,
            'potential_profit'   => $potentialProfit,
            'profit_margin_pct'  => $marginPct,
            'out_of_stock_count' => (int)$summary['out_of_stock_count'],
            'low_stock_count'    => (int)$summary['low_stock_count'],
        ]);
    }

    /**
     * GET /api/inventory/transactions (Stock Movement Audit Trail)
     */
    public function transactions(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $productId = $request->query('product_id');
        $type = $request->query('transaction_type');
        $branchId = $request->query('branch_id');
        $dateFrom = $request->query('date_from');
        $dateTo = $request->query('date_to');
        $limit = max(1, min(1000, (int)($request->query('limit', 100))));
        $offset = max(0, (int)($request->query('offset', 0)));

        $pdo = Database::getConnection();

        $query = "
            SELECT 
                it.*,
                p.name as product_name,
                p.sku,
                p.unit,
                u.name as creator_name,
                u.name as user_name,
                b.name as branch_name
            FROM inventory_transactions it
            LEFT JOIN products p ON it.product_id = p.id
            LEFT JOIN users u ON it.created_by = u.id
            LEFT JOIN branches b ON it.branch_id = b.id
        ";

        $where = " WHERE 1=1";
        $bindings = [];

        if ($productId) {
            $where .= " AND it.product_id = :p_id";
            $bindings[':p_id'] = (int)$productId;
        }

        if ($type && $type !== 'all') {
            $where .= " AND it.transaction_type = :tx_type";
            $bindings[':tx_type'] = $type;
        }

        if ($branchId && $branchId !== 'all') {
            $where .= " AND it.branch_id = :b_id";
            $bindings[':b_id'] = (int)$branchId;
        }

        if ($dateFrom) {
            $where .= " AND DATE(it.created_at) >= :d_from";
            $bindings[':d_from'] = $dateFrom;
        }

        if ($dateTo) {
            $where .= " AND DATE(it.created_at) <= :d_to";
            $bindings[':d_to'] = $dateTo;
        }

        $query .= $where . " ORDER BY it.created_at DESC, it.id DESC LIMIT :limit OFFSET :offset";

        $stmt = $pdo->prepare($query);
        foreach ($bindings as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $countStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM inventory_transactions it" . $where
        );
        $countStmt->execute($bindings);
        $total = (int)$countStmt->fetchColumn();

        Response::success($transactions, '', 200, [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ]);
    }

    /**
     * POST /api/inventory/adjust (Manual Physical Stock Count Adjustment)
     */
    public function adjust(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $productId = (int)$request->body('product_id', 0);
        $reason = trim((string)($request->body('reason') ?: $request->body('notes') ?: 'Physical stock audit'));
        $branchId = (int)($request->body('branch_id') ?: $session['branchId']);
        // Two explicit contracts, never a silent default:
        //  (a) adjustment_type ADJUSTMENT_IN|ADJUSTMENT_OUT + quantity (>0)
        //  (b) new_stock = absolute branch stock to set (>=0)
        $adjustmentType = strtoupper(trim((string)$request->body('adjustment_type', '')));
        $quantityRaw = $request->body('quantity');
        $newStockRaw = $request->body('new_stock');

        if ($productId <= 0) {
            Response::error('Valid product ID is required.', 422);
            return;
        }
        if ($adjustmentType !== '' && !in_array($adjustmentType, ['ADJUSTMENT_IN', 'ADJUSTMENT_OUT'], true)) {
            Response::error('adjustment_type must be ADJUSTMENT_IN or ADJUSTMENT_OUT.', 422);
            return;
        }
        if ($adjustmentType !== '' && ($quantityRaw === null || !is_numeric($quantityRaw) || (float)$quantityRaw <= 0)) {
            Response::error('Quantity greater than zero is required for adjustment.', 422);
            return;
        }
        if ($adjustmentType === '' && $newStockRaw === null) {
            Response::error('Provide adjustment_type with quantity, or new_stock to set absolute stock.', 422);
            return;
        }
        if ($newStockRaw !== null && (!is_numeric($newStockRaw) || (float)$newStockRaw < 0)) {
            Response::error('new_stock cannot be negative.', 422);
            return;
        }

        $pdo = Database::getConnection();

        // Idempotency (major 12): a retried adjustment must not move
        // stock twice. Note new_stock retries are naturally harmless,
        // quantity retries are not.
        $idempotencyKey = Idempotency::parseKey($request);
        $idempotencyHash = $idempotencyKey !== null
            ? Idempotency::requestHash(
                ['scope' => 'inventory_adjust', 'user_id' => (int)$session['userId']],
                $request->body()
            )
            : null;
        if ($idempotencyKey !== null) {
            $record = Idempotency::findRecord($pdo, 'inventory_adjust', $idempotencyKey, $idempotencyHash);
            if ($record !== null) {
                Idempotency::replayRecord($record, 'Stock adjustment already recorded. Returning the original adjustment.');
            }
        }

        Database::beginTransaction();
        try {
            $idempotencyRecordId = $idempotencyKey !== null
                ? Idempotency::claim($pdo, 'inventory_adjust', $idempotencyKey, $idempotencyHash, (int)$session['userId'])
                : null;

            // Row locks inside the transaction (major 9): product row
            // first (same order as sales/purchases), then the branch
            // stock row. Current stock is read only after locking, so
            // two concurrent adjustments (or an adjustment racing a
            // sale) serialize instead of both computing from a stale
            // unlocked value and overwriting each other.
            $prodStmt = $pdo->prepare(
                "SELECT id, name, sku, purchase_price, selling_price, wholesale_price, current_stock
                 FROM products WHERE id = ? FOR UPDATE"
            );
            $prodStmt->execute([$productId]);
            $product = $prodStmt->fetch(PDO::FETCH_ASSOC);
            if (!$product) {
                Database::rollBack();
                Response::error('Product not found.', 404);
                return;
            }
            $branchStmt = $pdo->prepare("SELECT id FROM branches WHERE id = ? FOR UPDATE");
            $branchStmt->execute([$branchId]);
            if (!$branchStmt->fetchColumn()) {
                Database::rollBack();
                Response::error('Branch not found.', 422);
                return;
            }
            $bsStmt = $pdo->prepare(
                "SELECT current_stock FROM branch_stocks
                 WHERE branch_id = ? AND product_id = ? FOR UPDATE"
            );
            $bsStmt->execute([$branchId, $productId]);
            $bsValue = $bsStmt->fetchColumn();
            $currentBranchStock = $bsValue === false ? 0.00 : (float)$bsValue;

            if ($adjustmentType === 'ADJUSTMENT_IN') {
                $newStock = round($currentBranchStock + (float)$quantityRaw, 2);
            } elseif ($adjustmentType === 'ADJUSTMENT_OUT') {
                if ((float)$quantityRaw > $currentBranchStock + 0.001) {
                    Database::rollBack();
                    Response::error('Cannot deduct more than available branch stock (' . $currentBranchStock . ').', 422);
                    return;
                }
                $newStock = round($currentBranchStock - (float)$quantityRaw, 2);
            } else {
                $newStock = round((float)$newStockRaw, 2);
            }

            $difference = round($newStock - $currentBranchStock, 2);
            $payload = [
                'product_id'   => $productId,
                'branch_id'    => $branchId,
                'stock_before' => $currentBranchStock,
                'stock_after'  => $newStock,
                'difference'   => $difference,
            ];
            if (abs($difference) < 0.001) {
                if ($idempotencyRecordId !== null) {
                    Idempotency::complete($pdo, $idempotencyRecordId, 'inventory_adjust', $productId, $payload);
                }
                Database::commit();
                $payload['idempotent_replay'] = false;
                Response::success($payload, 'Stock is already at the specified quantity. No adjustment necessary.');
                return;
            }

            $txType = ($difference > 0) ? 'ADJUSTMENT_IN' : 'ADJUSTMENT_OUT';

            // Update branch stock
            $pdo->prepare("
                INSERT INTO branch_stocks (branch_id, product_id, current_stock, minimum_stock)
                VALUES (?, ?, ?, 5.00)
                ON DUPLICATE KEY UPDATE current_stock = VALUES(current_stock)
            ")->execute([$branchId, $productId, $newStock]);

            // Update product global stock
            $pdo->prepare("UPDATE products SET current_stock = current_stock + ? WHERE id = ?")
                ->execute([$difference, $productId]);

            // Keep batch layers consistent with branch stock:
            // IN creates an adjustment batch at current cost; OUT depletes FIFO.
            if ($difference > 0) {
                $adjRetail = $request->body('retail_selling_price') !== null
                    && (float)$request->body('retail_selling_price') > 0
                    ? (float)$request->body('retail_selling_price')
                    : (float)$product['selling_price'];
                $adjWholesale = $request->body('wholesale_selling_price') !== null
                    && (float)$request->body('wholesale_selling_price') > 0
                    ? (float)$request->body('wholesale_selling_price')
                    : ((float)$product['wholesale_price'] > 0
                        ? (float)$product['wholesale_price'] : $adjRetail);
                $batchNum = 'ADJ-' . date('Ymd') . '-P' . $productId . '-' . strtoupper(substr(uniqid(), -4));
                $pdo->prepare("
                    INSERT INTO inventory_batches (product_id, branch_id, batch_number, unit_cost, retail_selling_price, wholesale_selling_price, initial_quantity, remaining_quantity, received_date, notes)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
                ")->execute([$productId, $branchId, $batchNum, $product['purchase_price'], $adjRetail, $adjWholesale, $difference, $difference, 'Stock adjustment in: ' . $reason]);
                $adjBatchId = (int)$pdo->lastInsertId();
                $pdo->prepare("
                    INSERT INTO inventory_batch_transactions (
                        batch_id, transaction_type, reference_type, reference_id,
                        quantity, unit_cost, unit_price, remaining_quantity_after
                    ) VALUES (?, 'ADJUSTMENT_IN', 'STOCK_ADJUSTMENT', NULL, ?, ?, ?, ?)
                ")->execute([$adjBatchId, $difference, $product['purchase_price'], $adjRetail, $difference]);
            } elseif ($difference < 0) {
                $toDeplete = -$difference;
                $bStmt = $pdo->prepare("SELECT id, remaining_quantity, unit_cost, retail_selling_price FROM inventory_batches WHERE product_id = ? AND branch_id = ? AND remaining_quantity > 0 ORDER BY received_date ASC, id ASC FOR UPDATE");
                $bStmt->execute([$productId, $branchId]);
                $updBatch = $pdo->prepare("UPDATE inventory_batches SET remaining_quantity = ? WHERE id = ?");
                $insBatchTx = $pdo->prepare("
                    INSERT INTO inventory_batch_transactions (
                        batch_id, transaction_type, reference_type, reference_id,
                        quantity, unit_cost, unit_price, remaining_quantity_after
                    ) VALUES (?, 'ADJUSTMENT_OUT', 'STOCK_ADJUSTMENT', NULL, ?, ?, ?, ?)
                ");
                foreach ($bStmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
                    if ($toDeplete <= 0) break;
                    $take = min($toDeplete, (float)$b['remaining_quantity']);
                    $newRem = round((float)$b['remaining_quantity'] - $take, 2);
                    $updBatch->execute([$newRem, (int)$b['id']]);
                    $insBatchTx->execute([
                        (int)$b['id'], -$take, (float)$b['unit_cost'],
                        (float)$b['retail_selling_price'], $newRem,
                    ]);
                    $toDeplete = round($toDeplete - $take, 2);
                }
            }

            // Log inventory transaction
            $pdo->prepare("
                INSERT INTO inventory_transactions (
                    product_id, transaction_type, reference_type, reference_id,
                    quantity, unit_cost, stock_before, stock_after, notes, created_by, branch_id
                ) VALUES (?, ?, 'STOCK_ADJUSTMENT', NULL, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $productId, $txType, $difference, $product['purchase_price'],
                $currentBranchStock, $newStock, $reason, $session['userId'], $branchId
            ]);

            Auth::logAudit(
                $session['userId'],
                'ADJUST_STOCK',
                'Inventory',
                $productId,
                "Adjusted {$product['name']} stock from {$currentBranchStock} to {$newStock} ({$reason})",
                $request->getClientIp()
            );

            if ($idempotencyRecordId !== null) {
                Idempotency::complete($pdo, $idempotencyRecordId, 'inventory_adjust', $productId, $payload);
            }
            Database::commit();

            $payload['idempotent_replay'] = false;
            Response::success($payload, 'Inventory stock adjusted successfully!');
        } catch (\Throwable $e) {
            Database::rollBack();
            if ($idempotencyKey !== null && Idempotency::isUniqueViolation($e)) {
                $record = Idempotency::findRecord($pdo, 'inventory_adjust', $idempotencyKey, $idempotencyHash);
                if ($record !== null) {
                    Idempotency::replayRecord($record, 'Stock adjustment already recorded. Returning the original adjustment.');
                }
            }
            error_log("Failed to adjust stock: " . $e->getMessage());
            Response::error('Unable to adjust stock. Please check inputs and try again.', 400);
        }
    }
}
