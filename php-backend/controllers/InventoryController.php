<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Idempotency;
use App\Core\InputValidation;
use App\Core\InventoryBatchHelper;
use App\Core\Request;
use App\Core\Response;
use PDO;

class InventoryController
{
    /**
     * F-05/M-21: maintain weighted_avg_cost after an adjustment.
     * WAC is derived from the positive batch layers
     * (SUM(qty*cost)/SUM(qty) over remaining_quantity > 0, all
     * branches — see InventoryBatchHelper::batchWeightedAvgCost),
     * never from net global stock, so a negative branch cannot
     * distort it and FIFO/AVCO read the same figure. Adjustment
     * batches are reconciled to the counted branch stock before
     * this runs, so the layers already reflect the movement. With
     * no positive layer the WAC reference follows purchase_price.
     * The $avco* parameters are kept for call compatibility and
     * are no longer used.
     */
    private static function refreshWeightedAvgCost(
        PDO $pdo, int $productId,
        ?float $avcoStockBefore = null, float $avcoInQty = 0.0, float $avcoInValue = 0.0
    ): void {
        $batchWac = InventoryBatchHelper::batchWeightedAvgCost($pdo, $productId);
        if ($batchWac !== null) {
            $pdo->prepare('UPDATE products SET weighted_avg_cost = ? WHERE id = ?')
                ->execute([$batchWac, $productId]);
            return;
        }
        $prodStmt = $pdo->prepare(
            'SELECT purchase_price FROM products WHERE id = ?'
        );
        $prodStmt->execute([$productId]);
        $purchasePrice = $prodStmt->fetchColumn();
        if ($purchasePrice !== false) {
            $pdo->prepare('UPDATE products SET weighted_avg_cost = ? WHERE id = ?')
                ->execute([(float)$purchasePrice, $productId]);
        }
    }

    /**
     * GET /api/inventory/summary (Valuation & Health KPIs)
     */
    public function summary(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        // B-07: strict branch_id ('1abc'/array used to cast to 1).
        [$branchOk, $requestedBranch] = InputValidation::branchId($request->query('branch_id'));
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch number.', 422);
            return;
        }
        if (!$isAdmin && $requestedBranch !== null && $requestedBranch !== (int)$session['branchId']) {
            Response::error('Forbidden: cashiers can only view their own branch.', 403);
            return;
        }
        $branchId = $isAdmin ? ($requestedBranch ?? (int)$session['branchId']) : (int)$session['branchId'];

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

        // M-24: shared batch valuation for this branch (same
        // logic as the dashboard, so the totals agree): batches
        // valued FIFO but capped at branch stock per product,
        // legacy stock beyond batch cover at product prices,
        // non-active (inactive/discontinued) stock included in
        // the total as its own line, and batch quantity beyond
        // branch stock reported as desync instead of being
        // counted in the asset value.
        $valuation = InventoryBatchHelper::valuation($pdo, $branchId);
        $costVal = $isAdmin ? $valuation['total_cost_value'] : 0.0;
        $retailVal = $valuation['total_retail_value'];
        $potentialProfit = $isAdmin ? round($retailVal - $costVal, 2) : 0.0;
        $marginPct = ($isAdmin && $retailVal > 0) ? round(($potentialProfit / $retailVal) * 100, 2) : 0.00;

        // S-26/S-27: name the scope and basis in the payload so
        // no screen has to guess: counts/units below cover
        // ACTIVE products in this one branch only, while the
        // valuation totals include inactive/discontinued stock
        // and are batch-FIFO (capped at branch stock), not
        // current purchase/selling price x units.
        $branchNameStmt = $pdo->prepare('SELECT name FROM branches WHERE id = ?');
        $branchNameStmt->execute([$branchId]);
        $branchName = $branchNameStmt->fetchColumn();

        Response::success([
            'branch_id'          => $branchId,
            'branch_name'        => $branchName === false ? null : (string)$branchName,
            'kpi_scope'          => 'single_branch',
            'counts_scope'       => 'active_products_only',
            'valuation_scope'    => 'all_stock_including_non_active',
            'valuation_basis'    => 'batch_fifo_capped_at_branch_stock_legacy_at_product_prices',
            'total_products'     => (int)$summary['total_products'],
            // Alias: inventory KPI card reads total_items.
            'total_items'        => (int)$summary['total_products'],
            'total_units'        => (float)$summary['total_units'],
            // Totals include non-active stock; the split is below.
            // Cost figures are ADMIN-only (0 for cashiers).
            'total_cost_value'   => $costVal,
            'total_retail_value' => $retailVal,
            'active_cost_value'     => $isAdmin ? $valuation['active_cost_value'] : 0.0,
            'active_retail_value'   => $valuation['active_retail_value'],
            'non_active_cost_value'   => $isAdmin ? $valuation['non_active_cost_value'] : 0.0,
            'non_active_retail_value' => $valuation['non_active_retail_value'],
            'batch_desync_quantity'     => $valuation['desync_quantity'],
            'batch_desync_cost_value'   => $isAdmin ? $valuation['desync_cost_value'] : 0.0,
            'batch_desync_retail_value' => $valuation['desync_retail_value'],
            'has_batch_desync'          => $valuation['has_desync'],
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
        // B-07: strict branch_id, 'all' keeps the unfiltered list.
        [$branchOk, $branchId] = InputValidation::branchId($request->query('branch_id'), true);
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch number or all.', 422);
            return;
        }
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

        if ($branchId !== null) {
            $where .= " AND it.branch_id = :b_id";
            $bindings[':b_id'] = $branchId;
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

        $productId = InputValidation::positiveId($request->body('product_id')) ?? 0;
        if (($request->body('reason') !== null && $request->stringBody('reason') === null)
            || ($request->body('notes') !== null && $request->stringBody('notes') === null)) {
            Response::error('Adjustment reason must be plain text.', 422);
            return;
        }
        $reasonRaw = $request->stringBody('reason')
            ?? $request->stringBody('notes');
        $reason = trim((string)$reasonRaw) !== ''
            ? trim((string)$reasonRaw) : 'Physical stock audit';
        if (mb_strlen($reason) > 1000) {
            Response::error('Adjustment reason must be 1000 characters or less.', 422);
            return;
        }
        $branchRaw = $request->body('branch_id');
        $branchId = ($branchRaw === null || $branchRaw === '' || $branchRaw === 0 || $branchRaw === '0')
            ? (int)$session['branchId']
            : (InputValidation::positiveId($branchRaw) ?? 0);
        if ($branchId <= 0) {
            Response::error('Valid branch ID is required.', 422);
            return;
        }
        // Two explicit contracts, never a silent default:
        //  (a) adjustment_type ADJUSTMENT_IN|ADJUSTMENT_OUT + quantity (>0)
        //  (b) new_stock = absolute branch stock to set (>=0)
        $adjustmentTypeRaw = $request->stringBody('adjustment_type', '');
        $adjustmentType = $adjustmentTypeRaw !== null
            ? strtoupper(trim($adjustmentTypeRaw)) : '__INVALID__';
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
        if ($adjustmentType !== '' && ($quantityRaw === null || !is_numeric($quantityRaw)
            || !is_finite((float)$quantityRaw) || (float)$quantityRaw <= 0)) {
            Response::error('Quantity greater than zero is required for adjustment.', 422);
            return;
        }
        if ($adjustmentType === '' && $newStockRaw === null) {
            Response::error('Provide adjustment_type with quantity, or new_stock to set absolute stock.', 422);
            return;
        }
        if ($newStockRaw !== null && (!is_numeric($newStockRaw)
            || !is_finite((float)$newStockRaw) || (float)$newStockRaw < 0)) {
            Response::error('new_stock cannot be negative.', 422);
            return;
        }
        // F-15: stock quantities are DECIMAL(12,2); a finer fraction
        // would be rounded by the database while the adjustment math
        // used the raw value. Reject instead of silently rounding.
        foreach ([$quantityRaw, $newStockRaw] as $qtyValue) {
            if ($qtyValue !== null && is_numeric($qtyValue)
                && abs((float)$qtyValue - round((float)$qtyValue, 2)) > 0.0000001) {
                Response::error('Stock quantities can have at most 2 decimal places.', 422);
                return;
            }
        }

        foreach (['retail_selling_price', 'wholesale_selling_price'] as $priceField) {
            $priceRaw = $request->body($priceField);
            if ($priceRaw !== null && $priceRaw !== ''
                && (!is_numeric($priceRaw) || !is_finite((float)$priceRaw)
                    || (float)$priceRaw < 0
                    || abs((float)$priceRaw - round((float)$priceRaw, 2)) > 0.0000001)) {
                Response::error('Adjustment batch selling prices must be numbers of 0 or more with at most 2 decimal places.', 422);
                return;
            }
        }

        $pdo = Database::getConnection();

        // Idempotency (major 12): a retried adjustment must not move
        // stock twice. Note new_stock retries are naturally harmless,
        // quantity retries are not.
        $idempotencyKey = Idempotency::requireKey($request, 'adjust inventory');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'inventory_adjust', 'user_id' => (int)$session['userId']],
            $request->body()
        );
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
                "SELECT id, name, sku, purchase_price, selling_price, wholesale_price, current_stock, minimum_stock
                 FROM products WHERE id = ? FOR UPDATE"
            );
            $prodStmt->execute([$productId]);
            $product = $prodStmt->fetch(PDO::FETCH_ASSOC);
            if (!$product) {
                Database::rollBack();
                Response::error('Product not found.', 404);
                return;
            }
            $branchStmt = $pdo->prepare("SELECT id, name, status FROM branches WHERE id = ? FOR UPDATE");
            $branchStmt->execute([$branchId]);
            $branchRow = $branchStmt->fetch(PDO::FETCH_ASSOC);
            if (!$branchRow) {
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
            // L-12/L-13: stock cannot be increased into an
            // INACTIVE branch (it would be trapped there:
            // deactivation with stock is blocked and transfers
            // require ACTIVE branches). Decreasing/zeroing an
            // inactive branch stays allowed so it can be cleaned
            // up. Reactivate the branch to add stock.
            if ($difference > 0.001 && $branchRow['status'] !== 'ACTIVE') {
                Database::rollBack();
                Response::error(
                    "Branch #{$branchId} ({$branchRow['name']}) is INACTIVE, so stock cannot be added there. "
                    . 'Reactivate the branch first, then adjust. Nothing was changed.',
                    422
                );
                return;
            }
            // S-02: batch total is read (and its rows locked FIFO)
            // BEFORE the no-change shortcut. A count that already
            // matches branch stock can still hide a batch desync
            // (legacy stock with no layer, or layers above branch
            // stock); returning early left that desync in place
            // forever while reporting "no adjustment necessary".
            $batchLockStmt = $pdo->prepare(
                "SELECT id FROM inventory_batches
                 WHERE product_id = ? AND branch_id = ? AND remaining_quantity > 0
                 ORDER BY received_date ASC, id ASC FOR UPDATE"
            );
            $batchLockStmt->execute([$productId, $branchId]);
            $batchLockStmt->fetchAll(PDO::FETCH_COLUMN);
            $batchTotalStmt = $pdo->prepare(
                "SELECT COALESCE(SUM(remaining_quantity), 0) FROM inventory_batches
                 WHERE product_id = ? AND branch_id = ? AND remaining_quantity > 0"
            );
            $batchTotalStmt->execute([$productId, $branchId]);
            $batchTotal = round((float)$batchTotalStmt->fetchColumn(), 2);
            $batchDelta = round($newStock - $batchTotal, 2);
            $payload = [
                'product_id'   => $productId,
                'branch_id'    => $branchId,
                'stock_before' => $currentBranchStock,
                'stock_after'  => $newStock,
                'difference'   => $difference,
                'batch_total_before' => $batchTotal,
                'batch_delta' => $batchDelta,
                'batch_desync_corrected' => abs($batchDelta - $difference) > 0.001,
            ];
            if (abs($difference) < 0.001 && abs($batchDelta) < 0.001) {
                if ($idempotencyRecordId !== null) {
                    Idempotency::complete($pdo, $idempotencyRecordId, 'inventory_adjust', $productId, $payload);
                }
                Database::commit();
                $payload['idempotent_replay'] = false;
                Response::success($payload, 'Stock is already at the specified quantity. No adjustment necessary.');
                return;
            }

            // Zero physical difference with a batch desync still
            // reconciles the layers below; its transaction type
            // follows the layer movement and its quantity/value
            // stay 0 (no goods gained or lost, records corrected).
            $txType = ($difference > 0 || (abs($difference) < 0.001 && $batchDelta > 0))
                ? 'ADJUSTMENT_IN' : 'ADJUSTMENT_OUT';

            // Update branch stock. L-13: a row created here
            // inherits the product threshold (0 stays 0), not a
            // hard-coded 5.
            $pdo->prepare("
                INSERT INTO branch_stocks (branch_id, product_id, current_stock, minimum_stock)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE current_stock = VALUES(current_stock)
            ")->execute([$branchId, $productId, $newStock, (float)($product['minimum_stock'] ?? 5)]);

            // S-02/S-29: global stock is re-derived as the sum of
            // branch stocks (the quantity authority), not merely
            // incremented. Incrementing preserved any pre-existing
            // global desync forever, and that stale global figure
            // then blocked branch sales (see SalesController).
            $pdo->prepare(
                "UPDATE products SET current_stock = COALESCE((
                     SELECT SUM(current_stock) FROM branch_stocks WHERE product_id = ?
                 ), 0) WHERE id = ?"
            )->execute([$productId, $productId]);

            // Batch layers reconciled to the counted branch stock
            // (F-14 desync): batches must total exactly newStock
            // after an adjustment, not merely move by the stock
            // difference. Before, legacy stock without batch cover
            // (or batches already above branch stock) stayed
            // desynced forever, so valuation/POS batch pricing
            // disagreed with branch stock. Shortfall becomes an
            // adjustment batch at current cost/prices (legacy stock
            // was already valued at purchase_price, so value does
            // not jump); excess depletes FIFO.
            $globalStockBefore = (float)$product['current_stock'];
            // $batchTotal/$batchDelta were computed and locked above.
            // Unit cost recorded on the adjustment transaction: P&L
            // (ReportsController) values the gain/loss from it, so
            // OUT carries the actual FIFO cost depleted, not the
            // latest purchase price.
            $txUnitCost = round((float)$product['purchase_price'], 4);
            if ($batchDelta > 0.001) {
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
                ")->execute([$productId, $branchId, $batchNum, $product['purchase_price'], $adjRetail, $adjWholesale, $batchDelta, $batchDelta, 'Stock adjustment in: ' . $reason]);
                $adjBatchId = (int)$pdo->lastInsertId();
                $pdo->prepare("
                    INSERT INTO inventory_batch_transactions (
                        batch_id, transaction_type, reference_type, reference_id,
                        quantity, unit_cost, unit_price, remaining_quantity_after
                    ) VALUES (?, 'ADJUSTMENT_IN', 'STOCK_ADJUSTMENT', NULL, ?, ?, ?, ?)
                ")->execute([$adjBatchId, $batchDelta, $product['purchase_price'], $adjRetail, $batchDelta]);
            } elseif ($batchDelta < -0.001) {
                $toDeplete = -$batchDelta;
                $depletedQty = 0.0;
                $depletedValue = 0.0;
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
                    if ($toDeplete <= 0.001) break;
                    $take = round(min($toDeplete, (float)$b['remaining_quantity']), 2);
                    $newRem = round((float)$b['remaining_quantity'] - $take, 2);
                    $updBatch->execute([$newRem, (int)$b['id']]);
                    $insBatchTx->execute([
                        (int)$b['id'], -$take, (float)$b['unit_cost'],
                        (float)$b['retail_selling_price'], $newRem,
                    ]);
                    $depletedQty = round($depletedQty + $take, 2);
                    // L-13: accumulate at full precision; rounding
                    // each slice to 2dp drifted the unit cost.
                    $depletedValue += $take * (float)$b['unit_cost'];
                    $toDeplete = round($toDeplete - $take, 2);
                }
                if ($difference < 0 && $depletedQty > 0.001) {
                    // unit_cost is DECIMAL(14,4): keep 4dp.
                    $txUnitCost = round($depletedValue / $depletedQty, 4);
                }
            }

            // Log inventory transaction
            $pdo->prepare("
                INSERT INTO inventory_transactions (
                    product_id, transaction_type, reference_type, reference_id,
                    quantity, unit_cost, stock_before, stock_after, notes, created_by, branch_id
                ) VALUES (?, ?, 'STOCK_ADJUSTMENT', NULL, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $productId, $txType, $difference, $txUnitCost,
                $currentBranchStock, $newStock,
                $reason . (abs($batchDelta - $difference) > 0.001
                    ? " [batch desync corrected: layers {$batchTotal} -> {$newStock}]" : ''),
                $session['userId'], $branchId
            ]);

            $payload['unit_cost'] = $txUnitCost;
            $payload['adjustment_value'] = round($difference * $txUnitCost, 2);

            // F-05/M-21: WAC is re-derived from the positive
            // batch layers after the movement (see
            // refreshWeightedAvgCost).
            self::refreshWeightedAvgCost(
                $pdo, $productId, $globalStockBefore,
                $difference > 0 ? $difference : 0.0,
                $difference > 0 ? round($difference * (float)$product['purchase_price'], 2) : 0.0
            );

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
            Response::error('Unable to adjust stock. Please check inputs and try again.', 500);
        }
    }
}
