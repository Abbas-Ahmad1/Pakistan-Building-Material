<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

class InventoryBatchHelper
{
    /**
     * S-03: quantities are DECIMAL(12,2) in every stock table.
     * Entry points validate with Quantity/InputValidation and
     * reject >2dp clearly; this guard is the last line so an
     * internal caller can never silently round a 3dp quantity
     * into a different stock movement than the money math used.
     */
    private static function assertQuantity2dp(float $quantity, string $where): void
    {
        if (!is_finite($quantity)
            || abs($quantity - round($quantity, 2)) > 0.0000001) {
            throw new \InvalidArgumentException(
                "Quantity for {$where} must have at most 2 decimal places."
            );
        }
    }

    /**
     * M-21: weighted average cost derived from the actual batch
     * layers, across all branches:
     *
     *   WAC = SUM(remaining_quantity * unit_cost)
     *         / SUM(remaining_quantity)
     *         over batches with remaining_quantity > 0 only.
     *
     * Negative branch stock never enters the numerator or the
     * denominator. The old inward formula valued existing stock as
     * (net global stock x old WAC), so a branch at -5 shrank the
     * numerator while the denominator was the full batch quantity
     * after the inward, understating WAC (audit example ~75.56
     * against a true batch average of ~103). Returns null when the
     * product has no positive batch layer to average.
     */
    public static function batchWeightedAvgCost(PDO $pdo, int $productId): ?float
    {
        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(remaining_quantity), 0) AS qty,
                    COALESCE(SUM(remaining_quantity * unit_cost), 0) AS value
             FROM inventory_batches
             WHERE product_id = ? AND remaining_quantity > 0"
        );
        $stmt->execute([$productId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $qty = (float)($row['qty'] ?? 0);
        if ($qty <= 0.0001) {
            return null;
        }
        return round((float)$row['value'] / $qty, 4);
    }

    /**
     * M-24: inventory asset valuation, shared by the dashboard and
     * the inventory summary so the two totals always agree (the
     * all-branches figure is exactly the sum of the per-branch
     * figures). Branch stock is the quantity authority, per
     * product/branch:
     *
     *  - Positive batches are valued FIFO (oldest received_date,
     *    then id) but capped at max(branch_stock, 0): the valued
     *    quantity of a batch is its share of that cap. Batch
     *    quantity beyond the cap is a batch/stock desync — it is
     *    NOT counted in the asset value and is reported separately
     *    (desync_quantity / desync_cost_value / desync_retail_value,
     *    valued at the excess layers' own cost/retail price).
     *  - Branch stock beyond batch cover (legacy pre-batch stock)
     *    is valued at the product purchase/selling price.
     *  - Retail uses each batch's own retail price, falling back
     *    to the product selling price for legacy 0.00 batches.
     *  - Active products and non-active products (inactive /
     *    discontinued / any other status) are totalled separately;
     *    the grand total includes both, so stock still on the shelf
     *    stays in the asset value as its own line.
     *
     * $branchId null = all branches. Cost masking for cashiers is
     * the caller's job.
     */
    public static function valuation(PDO $pdo, ?int $branchId = null): array
    {
        if ($branchId !== null) {
            $comboStmt = $pdo->prepare(
                "SELECT p.id AS product_id, ? AS branch_id, p.status,
                        p.purchase_price, p.selling_price,
                        COALESCE(bs.current_stock, 0) AS branch_stock
                 FROM products p
                 LEFT JOIN branch_stocks bs
                   ON bs.product_id = p.id AND bs.branch_id = ?"
            );
            $comboStmt->execute([$branchId, $branchId]);
        } else {
            // Every (product, branch) with a stock row, plus any
            // batch layer whose branch has no stock row (branch
            // stock 0, so the whole layer is desync). Products
            // with neither contribute nothing; the global
            // products.current_stock is deliberately not used, so
            // this equals the sum of the per-branch valuations.
            $comboStmt = $pdo->query(
                "SELECT p.id AS product_id, bs.branch_id, p.status,
                        p.purchase_price, p.selling_price,
                        bs.current_stock AS branch_stock
                 FROM products p
                 JOIN branch_stocks bs ON bs.product_id = p.id
                 UNION ALL
                 SELECT p.id AS product_id, ib.branch_id, p.status,
                        p.purchase_price, p.selling_price,
                        0 AS branch_stock
                 FROM products p
                 JOIN (SELECT DISTINCT product_id, branch_id
                       FROM inventory_batches
                       WHERE remaining_quantity > 0) ib
                   ON ib.product_id = p.id
                 LEFT JOIN branch_stocks bs
                   ON bs.product_id = p.id AND bs.branch_id = ib.branch_id
                 WHERE bs.id IS NULL"
            );
        }
        $combos = $comboStmt->fetchAll(PDO::FETCH_ASSOC);

        $batchSql = "SELECT product_id, branch_id, remaining_quantity,
                            unit_cost, retail_selling_price
                     FROM inventory_batches
                     WHERE remaining_quantity > 0"
            . ($branchId !== null ? " AND branch_id = ?" : "")
            . " ORDER BY received_date ASC, id ASC";
        $batchStmt = $pdo->prepare($batchSql);
        $batchStmt->execute($branchId !== null ? [$branchId] : []);
        $batchesByCombo = [];
        foreach ($batchStmt->fetchAll(PDO::FETCH_ASSOC) as $batch) {
            $key = (int)$batch['product_id'] . ':' . (int)$batch['branch_id'];
            $batchesByCombo[$key][] = $batch;
        }

        $activeCost = 0.0;
        $activeRetail = 0.0;
        $nonActiveCost = 0.0;
        $nonActiveRetail = 0.0;
        $desyncQty = 0.0;
        $desyncCost = 0.0;
        $desyncRetail = 0.0;

        foreach ($combos as $combo) {
            $isActive = ($combo['status'] ?? '') === 'active';
            $purchasePrice = (float)$combo['purchase_price'];
            $sellingPrice = (float)$combo['selling_price'];
            // Valued quantity can never exceed the stock the
            // branch actually holds; negative stock values at 0.
            $capLeft = max(0.0, (float)$combo['branch_stock']);
            $batchQty = 0.0;
            $cost = 0.0;
            $retail = 0.0;

            $key = (int)$combo['product_id'] . ':' . (int)$combo['branch_id'];
            foreach ($batchesByCombo[$key] ?? [] as $batch) {
                $qty = (float)$batch['remaining_quantity'];
                $batchQty = round($batchQty + $qty, 2);
                $batchRetail = (float)$batch['retail_selling_price'] > 0
                    ? (float)$batch['retail_selling_price'] : $sellingPrice;
                $valuedQty = min($qty, $capLeft);
                $excessQty = round($qty - $valuedQty, 2);
                $capLeft = round($capLeft - $valuedQty, 2);
                $cost += $valuedQty * (float)$batch['unit_cost'];
                $retail += $valuedQty * $batchRetail;
                if ($excessQty > 0.0001) {
                    $desyncQty = round($desyncQty + $excessQty, 2);
                    $desyncCost += $excessQty * (float)$batch['unit_cost'];
                    $desyncRetail += $excessQty * $batchRetail;
                }
            }

            // Legacy stock with no batch cover.
            $fallbackQty = max(0.0, round(max(0.0, (float)$combo['branch_stock']) - $batchQty, 2));
            $cost += $fallbackQty * $purchasePrice;
            $retail += $fallbackQty * $sellingPrice;

            if ($isActive) {
                $activeCost += $cost;
                $activeRetail += $retail;
            } else {
                $nonActiveCost += $cost;
                $nonActiveRetail += $retail;
            }
        }

        $activeCost = round($activeCost, 2);
        $activeRetail = round($activeRetail, 2);
        $nonActiveCost = round($nonActiveCost, 2);
        $nonActiveRetail = round($nonActiveRetail, 2);

        return [
            'active_cost_value'     => $activeCost,
            'active_retail_value'   => $activeRetail,
            'non_active_cost_value' => $nonActiveCost,
            'non_active_retail_value' => $nonActiveRetail,
            'total_cost_value'      => round($activeCost + $nonActiveCost, 2),
            'total_retail_value'    => round($activeRetail + $nonActiveRetail, 2),
            'desync_quantity'       => round($desyncQty, 2),
            'desync_cost_value'     => round($desyncCost, 2),
            'desync_retail_value'   => round($desyncRetail, 2),
            'has_desync'            => $desyncQty > 0.0001,
        ];
    }

    /**
     * Process stock inward (e.g. from Purchase Order or Initial Stock)
     * Creates an inventory batch layer, calculates cost change, updates previous_cost / weighted_avg_cost,
     * and if auto_price_update is enabled, updates selling_price and writes price history.
     */
    public static function processStockInward(
        PDO $pdo,
        int $productId,
        int $branchId,
        float $quantity,
        float $unitCost,
        ?int $purchaseId = null,
        ?int $supplierId = null,
        ?string $batchNumber = null,
        ?int $userId = null,
        string $referenceType = 'PURCHASE_ORDER',
        ?float $retailSellingPrice = null,
        ?float $wholesaleSellingPrice = null,
        ?int $purchaseItemId = null
    ): array {
        self::assertQuantity2dp($quantity, 'stock inward');
        if ($quantity <= 0) {
            return ['status' => 'skipped', 'reason' => 'Zero quantity'];
        }
        // BIZ-07: unit costs carry 4dp (migration 032) so a landed
        // cost like Rs. 1.0050 is not rounded to the paisa before
        // being multiplied by a large quantity.
        $unitCost = round($unitCost, 4);

        // Fetch current product pricing and costing configurations
        $stmt = $pdo->prepare("
            SELECT 
                id, name, sku, purchase_price, previous_cost, selling_price, wholesale_price,
                pricing_mode, markup_percentage, margin_percentage, auto_price_update,
                current_stock, weighted_avg_cost
            FROM products 
            WHERE id = ? FOR UPDATE
        ");
        $stmt->execute([$productId]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$product) {
            throw new \Exception("Product #{$productId} not found during batch processing.");
        }

        $oldCost = (float)$product['purchase_price'];
        $oldSellingPrice = (float)$product['selling_price'];
        $currentStock = (float)$product['current_stock'];
        $pricingMode = $product['pricing_mode'] ?: 'FIXED';
        $markupPercent = (float)($product['markup_percentage'] ?? 0);
        $marginPercent = (float)($product['margin_percentage'] ?? 0);
        $autoUpdate = (int)($product['auto_price_update'] ?? 0);

        // 1. Calculate Weighted Average Cost.
        // F02: inward first covers a negative-stock deficit. Those
        // units were already sold (COGS taken then), so they create no
        // new inventory layer and add no stock value: only the surplus
        // over the deficit becomes a batch and enters the WAC. E.g.
        // stock -5, inward 8 @ 120 -> stock 3, batch 3, WAC 120 (not a
        // phantom batch of 8 or a WAC of 960/3).
        // BIZ-06: the deficit cover must look at THIS branch too.
        // Global stock can be positive (another branch holds stock)
        // while this branch is negative; creating a batch for the
        // full inward then left branch batches > branch stock and
        // FIFO/valuation desynced. Cover the larger of the global
        // and branch deficits (capped at the inward quantity), so
        // neither the branch nor the global batch total can exceed
        // the stock it represents.
        $branchStmt = $pdo->prepare(
            "SELECT current_stock FROM branch_stocks
             WHERE branch_id = ? AND product_id = ? FOR UPDATE"
        );
        $branchStmt->execute([$branchId, $productId]);
        $branchStockRaw = $branchStmt->fetchColumn();
        $branchStock = $branchStockRaw === false ? 0.0 : (float)$branchStockRaw;
        // S-29: branch stocks are the quantity authority. A stale
        // products.current_stock (desynced below the branch sum)
        // must not invent a global deficit that eats this inward's
        // batch layer; derive the global figure from branch rows
        // when they exist. The product row lock above serializes
        // same-product inwards, so this sum cannot race.
        $branchSumStmt = $pdo->prepare(
            "SELECT COUNT(*) AS rows_count, COALESCE(SUM(current_stock), 0) AS stock_sum
             FROM branch_stocks WHERE product_id = ?"
        );
        $branchSumStmt->execute([$productId]);
        $branchSumRow = $branchSumStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        if ((int)($branchSumRow['rows_count'] ?? 0) > 0) {
            $currentStock = round((float)$branchSumRow['stock_sum'], 2);
        }
        $totalStockAfter = round($currentStock + $quantity, 2);
        $deficitCovered = min($quantity, max(
            $currentStock < 0 ? -$currentStock : 0.0,
            $branchStock < 0 ? -$branchStock : 0.0
        ));
        $deficitCovered = round($deficitCovered, 2);
        $surplusQty = round($quantity - $deficitCovered, 2);
        // M-21: WAC is derived from the actual positive batch
        // layers after the surplus batch below is inserted (see
        // batchWeightedAvgCost), never from net global stock: a
        // negative branch used to shrink the numerator while the
        // denominator counted the full batch quantity. Computed
        // after step 4.

        // 2. Calculate Cost Change %
        $costChangePercent = 0.0;
        if ($oldCost > 0) {
            $costChangePercent = round((($unitCost - $oldCost) / $oldCost) * 100, 2);
        }

        // 3. Generate unique Batch Number if not passed
        if (!$batchNumber) {
            $dateStr = date('Ymd');
            $batchNumber = "BATCH-{$dateStr}-P{$productId}-" . strtoupper(substr(uniqid(), -4));
        }

        // Stage G: this batch carries its OWN selling prices. Explicit
        // purchase prices win; otherwise derive from the product pricing
        // mode (FIXED = current product prices, MARKUP/MARGIN = formula
        // from this batch's cost, wholesale keeping its ratio to retail).
        [$batchRetailPrice, $batchWholesalePrice] = self::deriveBatchPrices(
            $product, $unitCost, $retailSellingPrice, $wholesaleSellingPrice
        );

        // 4. Insert into inventory_batches for the SURPLUS only (F02):
        // the deficit-covered part never becomes a sellable layer.
        // When the whole inward only fills the deficit there is no
        // batch at all (batch_id null); stock/WAC/price updates below
        // still run.
        $batchId = null;
        if ($surplusQty > 0.0001) {
            $insBatch = $pdo->prepare("
                INSERT INTO inventory_batches (
                    product_id, branch_id, supplier_id, purchase_id, purchase_item_id, batch_number,
                    unit_cost, retail_selling_price, wholesale_selling_price,
                    initial_quantity, remaining_quantity, received_date, notes
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
            ");
            $notes = "Inward from {$referenceType}" . ($purchaseId ? " #{$purchaseId}" : "")
                . ($deficitCovered > 0.0001
                    ? " ({$deficitCovered} covered negative stock, {$surplusQty} new layer)"
                    : "");
            $insBatch->execute([
                $productId,
                $branchId,
                $supplierId,
                $purchaseId,
                $purchaseItemId,
                $batchNumber,
                $unitCost,
                $batchRetailPrice,
                $batchWholesalePrice,
                $surplusQty,
                $surplusQty,
                $notes
            ]);
            $batchId = (int)$pdo->lastInsertId();

            // 5. Log batch transaction
            $insBatchTx = $pdo->prepare("
                INSERT INTO inventory_batch_transactions (
                    batch_id, transaction_type, reference_type, reference_id,
                    quantity, unit_cost, unit_price, remaining_quantity_after
                ) VALUES (?, 'PURCHASE', ?, ?, ?, ?, ?, ?)
            ");
            $insBatchTx->execute([
                $batchId,
                $referenceType,
                $purchaseId,
                $surplusQty,
                $unitCost,
                $batchRetailPrice,
                $surplusQty
            ]);
        }

        // M-21: WAC from the positive batch layers as they now
        // stand (including the surplus batch just inserted; the
        // deficit-covered part created no layer and adds nothing).
        // With no positive layer at all there is nothing to
        // average: keep the previous WAC reference while legacy
        // stock remains, otherwise fall back to this inward cost.
        $batchWac = self::batchWeightedAvgCost($pdo, $productId);
        if ($batchWac !== null) {
            $newWeightedAvgCost = $batchWac;
        } elseif ($totalStockAfter > 0) {
            $storedWac = (float)($product['weighted_avg_cost'] ?? 0);
            $newWeightedAvgCost = $storedWac > 0 ? round($storedWac, 4)
                : ($oldCost > 0 ? round($oldCost, 4) : $unitCost);
        } else {
            $newWeightedAvgCost = $unitCost;
        }

        // 6. Automatic Selling Price Calculation if pricing_mode != 'FIXED' and auto_price_update == 1
        $newSellingPrice = $oldSellingPrice;
        $priceChangePercent = 0.0;
        $priceChanged = false;
        $changeReason = '';

        if ($autoUpdate === 1 && abs($unitCost - $oldCost) > 0.001) {
            if ($pricingMode === 'MARKUP' && $markupPercent > 0) {
                // Selling Price = Cost * (1 + Markup% / 100)
                $newSellingPrice = round($unitCost * (1 + ($markupPercent / 100)), 2);
                $changeReason = "Auto-updated via MARKUP ({$markupPercent}%) on new purchase cost Rs. " . number_format($unitCost, 4);
            } elseif ($pricingMode === 'MARGIN' && $marginPercent > 0 && $marginPercent < 100) {
                // Selling Price = Cost / (1 - Margin% / 100)
                $newSellingPrice = round($unitCost / (1 - ($marginPercent / 100)), 2);
                $changeReason = "Auto-updated via MARGIN ({$marginPercent}%) on new purchase cost Rs. " . number_format($unitCost, 4);
            }

            if ($newSellingPrice !== $oldSellingPrice && $newSellingPrice > 0) {
                $priceChanged = true;
                if ($oldSellingPrice > 0) {
                    $priceChangePercent = round((($newSellingPrice - $oldSellingPrice) / $oldSellingPrice) * 100, 2);
                }
            }
        }

        // 7. Update products table with previous_cost, cost_change_percent, weighted_avg_cost, and new selling_price if changed
        $updProduct = $pdo->prepare("
            UPDATE products SET
                previous_cost = ?,
                purchase_price = ?,
                cost_change_percent = ?,
                weighted_avg_cost = ?,
                last_cost_update = NOW(),
                selling_price = ?
            WHERE id = ?
        ");
        $updProduct->execute([
            $oldCost,
            $unitCost,
            $costChangePercent,
            $newWeightedAvgCost,
            $newSellingPrice,
            $productId
        ]);

        // 8. Record in product_price_history if cost changed or price changed
        if (abs($unitCost - $oldCost) > 0.001 || $priceChanged) {
            $reason = $changeReason ?: ("Stock inward at Rs. " . number_format($unitCost, 4) . " (Previous: Rs. " . number_format($oldCost, 4) . ")");
            $insHist = $pdo->prepare("
                INSERT INTO product_price_history (
                    product_id, branch_id, old_cost, new_cost, cost_change_percent,
                    old_selling_price, new_selling_price, price_change_percent,
                    pricing_mode, reason, user_id
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $insHist->execute([
                $productId,
                $branchId,
                $oldCost,
                $unitCost,
                $costChangePercent,
                $oldSellingPrice,
                $newSellingPrice,
                $priceChangePercent,
                $pricingMode,
                $reason,
                $userId
            ]);
        }

        return [
            'batch_id'            => $batchId,
            'batch_number'        => $batchNumber,
            'old_cost'            => $oldCost,
            'new_cost'            => $unitCost,
            'cost_change_percent' => $costChangePercent,
            'old_selling_price'   => $oldSellingPrice,
            'new_selling_price'   => $newSellingPrice,
            'price_changed'       => $priceChanged,
            'weighted_avg_cost'   => $newWeightedAvgCost,
            'deficit_covered'     => round($deficitCovered, 2),
            'branch_stock_before' => $branchStock,
            'batch_quantity'      => $surplusQty,
            'retail_selling_price' => $batchRetailPrice,
            'wholesale_selling_price' => $batchWholesalePrice
        ];
    }

    /**
     * Stage G batch selling-price derivation.
     * Explicit prices (> 0) always win. Otherwise:
     *  - MARKUP: retail = cost * (1 + markup%); MARGIN: retail = cost / (1 - margin%)
     *  - FIXED (or missing percentages): retail = current product selling_price
     * Wholesale, when not explicit, preserves the product's existing
     * wholesale/retail ratio against the derived retail price; with no
     * ratio available it falls back to the product wholesale price, then
     * to the retail price. Prices are never left at 0 when the product
     * itself has a price.
     */
    public static function deriveBatchPrices(
        array $product,
        float $unitCost,
        ?float $retailSellingPrice = null,
        ?float $wholesaleSellingPrice = null
    ): array {
        $productRetail = round((float)($product['selling_price'] ?? 0), 2);
        $productWholesale = round((float)($product['wholesale_price'] ?? 0), 2);
        $mode = strtoupper((string)($product['pricing_mode'] ?? 'FIXED'));
        $markup = (float)($product['markup_percentage'] ?? 0);
        $margin = (float)($product['margin_percentage'] ?? 0);

        if ($retailSellingPrice !== null && $retailSellingPrice > 0) {
            $retail = round($retailSellingPrice, 2);
        } elseif ($mode === 'MARKUP' && $markup > 0 && $unitCost > 0) {
            $retail = round($unitCost * (1 + ($markup / 100)), 2);
        } elseif ($mode === 'MARGIN' && $margin > 0 && $margin < 100 && $unitCost > 0) {
            $retail = round($unitCost / (1 - ($margin / 100)), 2);
        } else {
            $retail = $productRetail;
        }

        if ($wholesaleSellingPrice !== null && $wholesaleSellingPrice > 0) {
            $wholesale = round($wholesaleSellingPrice, 2);
        } elseif ($productRetail > 0 && $productWholesale > 0) {
            $wholesale = round($retail * ($productWholesale / $productRetail), 2);
        } elseif ($productWholesale > 0) {
            $wholesale = $productWholesale;
        } else {
            $wholesale = $retail;
        }

        return [$retail, $wholesale];
    }

    /** Tier price of one batch row, with legacy 0.00 fallback to product tier price. */
    private static function batchTierPrice(array $batch, string $tier, float $fallbackRetail, float $fallbackWholesale): float
    {
        if ($tier === 'wholesale') {
            $price = round((float)($batch['wholesale_selling_price'] ?? 0), 2);
            if ($price <= 0) {
                $price = $fallbackWholesale > 0 ? $fallbackWholesale : $fallbackRetail;
            }
            return $price;
        }
        $price = round((float)($batch['retail_selling_price'] ?? 0), 2);
        return $price > 0 ? $price : $fallbackRetail;
    }

    /**
     * Stage G: price a sale line from FIFO batches WITHOUT consuming.
     * Revenue = sum(qty taken from each batch x that batch's tier price).
     * Legacy batches with price 0.00 and any quantity beyond batch cover
     * use the product tier price (documented fallback). $reservedQty
     * skips quantity already quoted for an earlier line of the same
     * product in the same cart, so duplicate lines cannot double-count
     * the same batch layer.
     */
    public static function quoteBatchPricing(
        PDO $pdo,
        int $productId,
        int $branchId,
        float $quantity,
        string $tier,
        float $fallbackRetail,
        float $fallbackWholesale,
        float $reservedQty = 0.0,
        bool $lock = false
    ): array {
        self::assertQuantity2dp($quantity, 'batch pricing quote');
        self::assertQuantity2dp($reservedQty, 'batch pricing quote');
        $tier = $tier === 'wholesale' ? 'wholesale' : 'retail';
        $fallback = $tier === 'wholesale'
            ? ($fallbackWholesale > 0 ? $fallbackWholesale : $fallbackRetail)
            : $fallbackRetail;

        $stmt = $pdo->prepare("
            SELECT id, batch_number, unit_cost, retail_selling_price,
                   wholesale_selling_price, remaining_quantity
            FROM inventory_batches
            WHERE product_id = ? AND branch_id = ? AND remaining_quantity > 0
            ORDER BY received_date ASC, id ASC
            " . ($lock ? 'FOR UPDATE' : '') . "
        ");
        $stmt->execute([$productId, $branchId]);
        $batches = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $skip = $reservedQty;
        $remaining = $quantity;
        $revenue = 0.0;
        $fifoCogs = 0.0;
        $layers = [];

        foreach ($batches as $b) {
            if ($remaining <= 0.0001) {
                break;
            }
            $avail = (float)$b['remaining_quantity'];
            if ($skip > 0.0001) {
                $skipped = min($skip, $avail);
                $avail = round($avail - $skipped, 2);
                $skip = round($skip - $skipped, 2);
            }
            if ($avail <= 0.0001) {
                continue;
            }
            $take = min($remaining, $avail);
            $price = self::batchTierPrice($b, $tier, $fallbackRetail, $fallbackWholesale);
            $cost = round((float)$b['unit_cost'], 4);
            // S-22: accumulate unrounded and round the total once;
            // rounding every layer to the paisa first drifted the
            // quoted revenue/COGS on multi-layer lines.
            $revenue += $take * $price;
            $fifoCogs += $take * $cost;
            $remaining = round($remaining - $take, 2);
            $layers[] = [
                'batch_id' => (int)$b['id'],
                'batch_number' => $b['batch_number'],
                'quantity' => $take,
                'unit_cost' => $cost,
                'unit_price' => $price,
            ];
        }

        $shortage = max(0.0, $remaining);
        if ($shortage > 0.0001) {
            $revenue += $shortage * $fallback;
            $layers[] = [
                'batch_id' => null,
                'batch_number' => 'UNBATCHED_STOCK',
                'quantity' => $shortage,
                'unit_cost' => 0.0,
                'unit_price' => $fallback,
            ];
        }

        $revenue = round($revenue, 2);
        return [
            'revenue' => $revenue,
            'weighted_unit_price' => $quantity > 0 ? round($revenue / $quantity, 2) : 0.0,
            // S-10: display-only 4dp rate. The 2dp weighted price
            // above is what sale_items.unit_price (DECIMAL(14,2))
            // stores and the stale-quote check compares, so
            // qty x displayed rate can differ from the exact
            // revenue by a paisa (3 x 33.33 != 100.00). Screens
            // showing a per-unit rate beside the line total
            // should use this; revenue stays authoritative.
            'weighted_unit_price_display' => $quantity > 0 ? round($revenue / $quantity, 4) : 0.0,
            'fifo_cogs' => round($fifoCogs, 2),
            'shortage_quantity' => $shortage,
            'layers' => $layers,
        ];
    }

    /**
     * Consume stock for a sale using FIFO batches.
     * Revenue always comes from each batch's own tier selling price
     * (Stage G); COGS comes from each batch's cost under FIFO, or from
     * the product weighted-average cost when the costing setting is
     * WEIGHTED_AVERAGE (batch quantities still deplete FIFO so batch
     * stock stays synced). Every allocation is recorded in
     * inventory_batch_transactions with sale_item_id, unit_cost and the
     * unit_price actually charged, so returns can restore exactly.
     */
    public static function consumeStockForSale(
        PDO $pdo,
        int $productId,
        int $branchId,
        float $quantity,
        int $saleId,
        ?int $saleItemId = null,
        string $tier = 'retail',
        ?float $fallbackRetail = null,
        ?float $fallbackWholesale = null
    ): array {
        self::assertQuantity2dp($quantity, 'sale stock consumption');
        if ($quantity <= 0) {
            return ['cogs' => 0.0, 'revenue' => 0.0, 'effective_unit_cost' => 0.0,
                    'weighted_unit_price' => 0.0, 'weighted_unit_price_display' => 0.0,
                    'consumed_layers' => []];
        }
        $tier = $tier === 'wholesale' ? 'wholesale' : 'retail';

        $pStmt = $pdo->prepare(
            "SELECT purchase_price, weighted_avg_cost, selling_price, wholesale_price
             FROM products WHERE id = ?"
        );
        $pStmt->execute([$productId]);
        $pData = $pStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $fallbackRetail = $fallbackRetail ?? round((float)($pData['selling_price'] ?? 0), 2);
        $fallbackWholesale = $fallbackWholesale ?? round((float)($pData['wholesale_price'] ?? 0), 2);
        $fallbackPrice = $tier === 'wholesale'
            ? ($fallbackWholesale > 0 ? $fallbackWholesale : $fallbackRetail)
            : $fallbackRetail;

        $methodStmt = $pdo->query("SELECT `value` FROM settings WHERE `key` = 'inventory_costing_method' LIMIT 1");
        $costingMethod = strtoupper((string)($methodStmt ? $methodStmt->fetchColumn() : 'FIFO'));
        $isAvco = ($costingMethod === 'WEIGHTED_AVERAGE' || $costingMethod === 'AVCO');
        // M-21: AVCO COGS uses the batch-derived WAC (positive
        // layers only, all branches), so a negative branch or a
        // stale stored weighted_avg_cost cannot distort it. The
        // stored value / latest purchase price is only the
        // fallback when no positive batch layer exists (e.g.
        // selling into negative stock). FIFO is unchanged.
        $avgCost = ($pData && (float)($pData['weighted_avg_cost'] ?? 0) > 0)
            ? (float)$pData['weighted_avg_cost']
            : (float)($pData['purchase_price'] ?? 0.0);
        if ($isAvco) {
            $batchWac = self::batchWeightedAvgCost($pdo, $productId);
            if ($batchWac !== null) {
                $avgCost = $batchWac;
            }
        }

        $stmt = $pdo->prepare("
            SELECT id, batch_number, unit_cost, retail_selling_price,
                   wholesale_selling_price, remaining_quantity
            FROM inventory_batches
            WHERE product_id = ? AND branch_id = ? AND remaining_quantity > 0
            ORDER BY received_date ASC, id ASC
            FOR UPDATE
        ");
        $stmt->execute([$productId, $branchId]);
        $batches = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $remainingToConsume = $quantity;
        $totalCogs = 0.0;
        $totalRevenue = 0.0;
        $consumedLayers = [];

        $updBatch = $pdo->prepare("UPDATE inventory_batches SET remaining_quantity = ? WHERE id = ?");
        // F01: unit_cost stays the batch's own (FIFO) cost — that is
        // the stock layer being depleted/restored — while
        // cogs_unit_cost (migration 022) records the EFFECTIVE cost
        // actually charged to COGS (the WAC under WEIGHTED_AVERAGE,
        // the batch cost under FIFO). Returns/voids reverse COGS at
        // cogs_unit_cost, so AVCO COGS and its reversal always match.
        $insTx = $pdo->prepare("
            INSERT INTO inventory_batch_transactions (
                batch_id, transaction_type, reference_type, reference_id, sale_item_id,
                quantity, unit_cost, cogs_unit_cost, unit_price, remaining_quantity_after
            ) VALUES (?, 'SALE', 'INVOICE', ?, ?, ?, ?, ?, ?, ?)
        ");

        foreach ($batches as $b) {
            if ($remainingToConsume <= 0.0001) {
                break;
            }
            $bId = (int)$b['id'];
            $bRem = (float)$b['remaining_quantity'];
            $bCost = round((float)$b['unit_cost'], 4);
            $bPrice = self::batchTierPrice($b, $tier, $fallbackRetail, $fallbackWholesale);

            $takeQty = min($remainingToConsume, $bRem);
            $newRem = round($bRem - $takeQty, 2);
            $effectiveCost = round($isAvco ? $avgCost : $bCost, 4);
            // S-22: layer subtotals are reported rounded, but the
            // totals accumulate unrounded and round once at the
            // end, so AVCO/FIFO COGS does not drift a paisa per
            // layer on multi-batch lines.
            $lineCogs = round($takeQty * $effectiveCost, 2);
            $lineRevenue = round($takeQty * $bPrice, 2);

            $totalCogs += $takeQty * $effectiveCost;
            $totalRevenue += $takeQty * $bPrice;
            $remainingToConsume = round($remainingToConsume - $takeQty, 2);

            $updBatch->execute([$newRem, $bId]);
            $insTx->execute([$bId, $saleId, $saleItemId, -$takeQty, $bCost, $effectiveCost, $bPrice, $newRem]);

            $consumedLayers[] = [
                'batch_id' => $bId,
                'batch_number' => $b['batch_number'],
                'cost' => $effectiveCost,
                'batch_unit_cost' => $bCost,
                'cogs_unit_cost' => $effectiveCost,
                'unit_price' => $bPrice,
                'quantity' => $takeQty,
                'subtotal_cost' => $lineCogs,
                'subtotal_revenue' => $lineRevenue,
            ];
        }

        // Quantity beyond batch cover (negative stock / pre-batch stock):
        // latest purchase price for COGS, product tier price for revenue.
        if ($remainingToConsume > 0.0001) {
            $fallbackCost = $isAvco ? $avgCost : (float)($pData['purchase_price'] ?? 0.0);
            $shortageCogs = round($remainingToConsume * $fallbackCost, 2);
            $shortageRevenue = round($remainingToConsume * $fallbackPrice, 2);
            $totalCogs += $remainingToConsume * $fallbackCost;
            $totalRevenue += $remainingToConsume * $fallbackPrice;
            $consumedLayers[] = [
                'batch_id' => null,
                'batch_number' => 'UNBATCHED_STOCK',
                'cost' => $fallbackCost,
                'batch_unit_cost' => $fallbackCost,
                'cogs_unit_cost' => round($fallbackCost, 4),
                'unit_price' => $fallbackPrice,
                'quantity' => $remainingToConsume,
                'subtotal_cost' => $shortageCogs,
                'subtotal_revenue' => $shortageRevenue,
            ];
        }

        $totalCogs = round($totalCogs, 2);
        $totalRevenue = round($totalRevenue, 2);
        return [
            'cogs' => $totalCogs,
            'revenue' => $totalRevenue,
            'effective_unit_cost' => $quantity > 0 ? round($totalCogs / $quantity, 4) : 0.0,
            'weighted_unit_price' => $quantity > 0 ? round($totalRevenue / $quantity, 2) : 0.0,
            // S-10: see quoteBatchPricing — display-only 4dp rate.
            'weighted_unit_price_display' => $quantity > 0 ? round($totalRevenue / $quantity, 4) : 0.0,
            'costing_method' => $isAvco ? 'WEIGHTED_AVERAGE' : 'FIFO',
            'consumed_layers' => $consumedLayers,
        ];
    }

    /**
     * Restore stock on a sales return to the ORIGINAL batches the sale
     * consumed (Stage G), at their original cost and selling price.
     * The refund is the sale line's weighted unit price, so the restore
     * is spread proportionally over the not-yet-returned allocations:
     * remaining stock, valuation and profit then stay exact (returning
     * 10 of a 50@A + 20@B sale restores 7.14 to A and 2.86 to B).
     * Legacy sales without allocation records fall back to a fresh
     * return batch at the original line cost/price (never the
     * current purchase price, never the newest batch).
     *
     * S-01: a return first covers the branch's negative-stock
     * deficit, exactly like a purchase inward (F02). The deficit is
     * how far batch layers already exceed branch stock before the
     * return (batch total - branch stock, floored at 0): a sale
     * into negative stock left branch stock at -10 with no batch
     * layer, so returning those 10 must create NO batch -- the
     * caller adds the returned quantity to branch stock, landing
     * at 0 = batch total, instead of the old phantom RET batch of
     * 10 sitting over branch stock 0. Only the surplus over the
     * deficit becomes/restores layers, original allocations first,
     * then the legacy/leftover return batch, so after the caller
     * restocks, branch stock equals the batch total whenever the
     * return covers the deficit (a smaller return just shrinks
     * the deficit). COGS still reverses for the full returned
     * quantity: the deficit units were expensed when sold.
     * Allocation audit rows record the full returned quantity
     * (so the allocation cannot be returned twice) with
     * remaining_quantity_after showing the layer actually
     * restored; 'layers' lists only real layer increases.
     *
     * Both callers (sales return, sale void) invoke this BEFORE
     * adding the quantity to branch_stocks/products, which is
     * what the deficit calculation relies on.
     * Returns ['cogs_reversed' => float, 'layers' => [...],
     *          'deficit_covered' => float, 'batch_quantity' => float,
     *          'branch_stock_before' => float,
     *          'batch_total_before' => float].
     */
    public static function restoreStockForReturn(
        PDO $pdo,
        int $productId,
        int $branchId,
        float $quantity,
        int $returnId,
        float $unitCost,
        ?int $saleItemId = null,
        float $unitPrice = 0.0,
        string $transactionType = 'SALE_RETURN',
        string $referenceType = 'RETURN',
        string $sourceLabel = 'Sales Return'
    ): array {
        self::assertQuantity2dp($quantity, 'sales return restock');
        if ($quantity <= 0) {
            return ['cogs_reversed' => 0.0, 'layers' => [],
                    'deficit_covered' => 0.0, 'batch_quantity' => 0.0,
                    'branch_stock_before' => 0.0, 'batch_total_before' => 0.0];
        }
        $quantity = round($quantity, 2);

        $allocations = [];
        if ($saleItemId !== null && $saleItemId > 0) {
            // F01: cogs_unit_cost is the effective cost charged at
            // sale time (WAC under AVCO); legacy rows without it fall
            // back to the stored batch (FIFO) unit_cost.
            $stmt = $pdo->prepare("
                SELECT bt.batch_id, bt.unit_cost, bt.unit_price,
                       COALESCE(bt.cogs_unit_cost, bt.unit_cost) AS cogs_unit_cost,
                       SUM(-bt.quantity) AS sold_qty,
                       COALESCE((SELECT SUM(r.quantity)
                                 FROM inventory_batch_transactions r
                                 WHERE r.sale_item_id = ?
                                   AND r.batch_id = bt.batch_id
                                   AND r.transaction_type IN ('SALE_RETURN', 'SALE_VOID')), 0) AS returned_qty
                FROM inventory_batch_transactions bt
                WHERE bt.sale_item_id = ? AND bt.transaction_type = 'SALE'
                GROUP BY bt.sale_item_id, bt.batch_id, bt.unit_cost, bt.unit_price,
                         COALESCE(bt.cogs_unit_cost, bt.unit_cost)
                ORDER BY MIN(bt.id) ASC
            ");
            $stmt->execute([$saleItemId, $saleItemId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $returnable = round((float)$row['sold_qty'] - (float)$row['returned_qty'], 2);
                if ($returnable > 0.0001) {
                    $allocations[] = [
                        'batch_id' => (int)$row['batch_id'],
                        'unit_cost' => round((float)$row['unit_cost'], 4),
                        'cogs_unit_cost' => round((float)$row['cogs_unit_cost'], 4),
                        'unit_price' => round((float)$row['unit_price'], 2),
                        'returnable' => $returnable,
                    ];
                }
            }
        }

        // S-01 deficit, read before the caller restocks branch
        // stock. Lock the branch row (the caller already holds the
        // product row, same order as processStockInward) so a
        // concurrent inward/return cannot move the deficit
        // mid-restore.
        $branchStmt = $pdo->prepare(
            "SELECT current_stock FROM branch_stocks
             WHERE branch_id = ? AND product_id = ? FOR UPDATE"
        );
        $branchStmt->execute([$branchId, $productId]);
        $branchStockRaw = $branchStmt->fetchColumn();
        $branchStockBefore = $branchStockRaw === false
            ? 0.0 : round((float)$branchStockRaw, 2);
        $batchStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(remaining_quantity), 0)
             FROM inventory_batches
             WHERE product_id = ? AND branch_id = ?"
        );
        $batchStmt->execute([$productId, $branchId]);
        $batchTotalBefore = round((float)$batchStmt->fetchColumn(), 2);
        $deficit = max(0.0, round($batchTotalBefore - $branchStockBefore, 2));
        $deficitCovered = round(min($quantity, $deficit), 2);
        // Total layer quantity this return may create/restore.
        $surplusQty = round($quantity - $deficitCovered, 2);

        $insTx = $pdo->prepare("
            INSERT INTO inventory_batch_transactions (
                batch_id, transaction_type, reference_type, reference_id, sale_item_id,
                quantity, unit_cost, cogs_unit_cost, unit_price, remaining_quantity_after
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        // S-05: a legacy/leftover return batch must not flatten
        // wholesale to the returned line's unit price. Its future
        // selling prices are the product's current retail/wholesale
        // tier prices (falling back to the line price only when the
        // catalog has none), exactly like an opening batch.
        $tierStmt = $pdo->prepare(
            "SELECT selling_price, wholesale_price FROM products WHERE id = ?"
        );
        $tierStmt->execute([$productId]);
        $tierRow = $tierStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $returnBatchRetail = (float)($tierRow['selling_price'] ?? 0) > 0
            ? round((float)$tierRow['selling_price'], 2) : $unitPrice;
        $returnBatchWholesale = (float)($tierRow['wholesale_price'] ?? 0) > 0
            ? round((float)$tierRow['wholesale_price'], 2) : $returnBatchRetail;
        $createReturnBatch = function (float $layerQty, string $note) use (
            $pdo, $productId, $branchId, $unitCost, $unitPrice,
            $returnBatchRetail, $returnBatchWholesale
        ): int {
            $batchNum = "RET-" . date('Ymd') . "-P{$productId}-" . strtoupper(substr(uniqid(), -4));
            $pdo->prepare("
                INSERT INTO inventory_batches (
                    product_id, branch_id, batch_number, unit_cost,
                    retail_selling_price, wholesale_selling_price,
                    initial_quantity, remaining_quantity, received_date, notes
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
            ")->execute([
                $productId, $branchId, $batchNum, $unitCost,
                $returnBatchRetail, $returnBatchWholesale,
                $layerQty, $layerQty, $note,
            ]);
            return (int)$pdo->lastInsertId();
        };

        if ($allocations === []) {
            // Legacy/unbatched fallback: fresh return batch at
            // original line cost/price, for the surplus only. A
            // return that only fills the deficit creates no batch
            // and no batch audit row (batch_id is NOT NULL; the
            // caller's inventory_transactions row is the audit).
            $layers = [];
            if ($surplusQty > 0.0001) {
                $batchId = $createReturnBatch(
                    $surplusQty,
                    "Restocked from {$sourceLabel} #{$returnId} (legacy sale, no batch allocation"
                    . ($deficitCovered > 0.0001
                        ? "; {$deficitCovered} covered negative stock, {$surplusQty} new layer"
                        : '')
                    . ')'
                );
                // Legacy: $unitCost is the sale line's effective cost.
                $insTx->execute([$batchId, $transactionType, $referenceType, $returnId, $saleItemId, $surplusQty, $unitCost, $unitCost, $unitPrice, $surplusQty]);
                $layers[] = [
                    'batch_id' => $batchId, 'quantity' => $surplusQty,
                    'returned_quantity' => $quantity,
                    'deficit_covered' => $deficitCovered,
                    'unit_cost' => $unitCost, 'cogs_unit_cost' => $unitCost,
                    'unit_price' => $unitPrice,
                ];
            }
            return [
                'cogs_reversed' => round($quantity * $unitCost, 2),
                'layers' => $layers,
                'deficit_covered' => $deficitCovered,
                'batch_quantity' => $surplusQty,
                'branch_stock_before' => $branchStockBefore,
                'batch_total_before' => $batchTotalBefore,
            ];
        }

        $totalReturnable = array_sum(array_column($allocations, 'returnable'));
        $restoreQty = min($quantity, $totalReturnable);
        $leftover = round($quantity - $restoreQty, 2);
        // Surplus layers go to the original allocations first;
        // only what is left may form a leftover return batch.
        $allocLayerTotal = round(min($surplusQty, $restoreQty), 2);
        $leftoverLayerQty = round($surplusQty - $allocLayerTotal, 2);
        // Returned quantity per allocation, proportional to its
        // returnable share; the last piece takes the rounding
        // residual so the pieces sum to $restoreQty.
        $pieces = [];
        $assigned = 0.0;
        $lastIndex = count($allocations) - 1;
        foreach ($allocations as $i => $alloc) {
            if ($i === $lastIndex) {
                $qty = round($restoreQty - $assigned, 2);
            } else {
                $qty = round($restoreQty * ($alloc['returnable'] / $totalReturnable), 2);
                $qty = min($qty, $alloc['returnable']);
            }
            if ($qty <= 0.0001) {
                continue;
            }
            $assigned = round($assigned + $qty, 2);
            $pieces[] = ['alloc' => $alloc, 'quantity' => $qty];
        }

        $layers = [];
        $cogsReversed = 0.0;
        $assigned = 0.0;
        $assignedLayer = 0.0;
        $lastIndex = count($pieces) - 1;

        foreach ($pieces as $i => $piece) {
            $alloc = $piece['alloc'];
            $qty = $piece['quantity'];
            $assigned = round($assigned + $qty, 2);
            // This allocation's share of the surplus layers,
            // proportional to its returned quantity (cumulative
            // rounding so the shares sum to $allocLayerTotal).
            if ($i === $lastIndex) {
                $layerQty = round($allocLayerTotal - $assignedLayer, 2);
            } else {
                $layerTarget = $restoreQty > 0
                    ? round($allocLayerTotal * ($assigned / $restoreQty), 2)
                    : 0.0;
                $layerQty = min($qty, round($layerTarget - $assignedLayer, 2));
            }
            $layerQty = max(0.0, $layerQty);
            $assignedLayer = round($assignedLayer + $layerQty, 2);

            $lock = $pdo->prepare(
                "SELECT remaining_quantity FROM inventory_batches WHERE id = ? FOR UPDATE"
            );
            $lock->execute([$alloc['batch_id']]);
            $newRem = round((float)$lock->fetchColumn() + $layerQty, 2);
            if ($layerQty > 0.0001) {
                $pdo->prepare("UPDATE inventory_batches SET remaining_quantity = ? WHERE id = ?")
                    ->execute([$newRem, $alloc['batch_id']]);
            }
            // Audit quantity is the full returned allocation (it
            // drives returnable tracking) even when part of it
            // only covered the deficit and restored no layer.
            $insTx->execute([
                $alloc['batch_id'], $transactionType, $referenceType, $returnId, $saleItemId, $qty,
                $alloc['unit_cost'], $alloc['cogs_unit_cost'], $alloc['unit_price'], $newRem,
            ]);

            // Stock layer restores at batch cost; COGS reverses at the
            // effective cost charged on the sale (F01), for the full
            // returned quantity including the deficit-covered part.
            $cogsReversed += round($qty * $alloc['cogs_unit_cost'], 2);
            if ($layerQty > 0.0001) {
                $layers[] = [
                    'batch_id' => $alloc['batch_id'], 'quantity' => $layerQty,
                    'returned_quantity' => $qty,
                    'deficit_covered' => round($qty - $layerQty, 2),
                    'unit_cost' => $alloc['unit_cost'],
                    'cogs_unit_cost' => $alloc['cogs_unit_cost'],
                    'unit_price' => $alloc['unit_price'],
                ];
            }
        }

        // Quantity beyond recorded allocations (the unbatched /
        // negative-stock part of the sale, or a caller over-return)
        // goes to a return batch at the original line cost/price so
        // stock is never lost -- but only its surplus over the
        // deficit; the deficit-covered part creates no layer.
        if ($leftover > 0.0001) {
            $cogsReversed += round($leftover * $unitCost, 2);
            if ($leftoverLayerQty > 0.0001) {
                $batchId = $createReturnBatch(
                    $leftoverLayerQty,
                    "Restocked from {$sourceLabel} #{$returnId} (beyond recorded allocation"
                    . ($deficitCovered > 0.0001
                        ? "; deficit covered first, {$leftoverLayerQty} new layer"
                        : '')
                    . ')'
                );
                $insTx->execute([$batchId, $transactionType, $referenceType, $returnId, $saleItemId, $leftoverLayerQty, $unitCost, $unitCost, $unitPrice, $leftoverLayerQty]);
                $layers[] = [
                    'batch_id' => $batchId, 'quantity' => $leftoverLayerQty,
                    'returned_quantity' => $leftover,
                    'deficit_covered' => round($leftover - $leftoverLayerQty, 2),
                    'unit_cost' => $unitCost, 'cogs_unit_cost' => $unitCost,
                    'unit_price' => $unitPrice,
                ];
            }
        }

        return [
            'cogs_reversed' => round($cogsReversed, 2),
            'layers' => $layers,
            'deficit_covered' => $deficitCovered,
            'batch_quantity' => $surplusQty,
            'branch_stock_before' => $branchStockBefore,
            'batch_total_before' => $batchTotalBefore,
        ];
    }
}
