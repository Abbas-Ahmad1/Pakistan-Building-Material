-- Migration 049: Riyal sale cost/profit snapshot (Grand Audit R-03).
--
-- Before this migration, Riyal profit was recomputed on every read
-- from the all-time weighted average cost of RECEIVED Riyal, so a
-- later receipt restated the profit of sales already made:
-- receive 100 @ Rs. 73, sell 100 @ Rs. 74 (profit +Rs. 100), then
-- receive 100 @ Rs. 80 and the same sale suddenly showed a loss.
--
-- From now on each SOLD row stores its own snapshot, taken at the
-- moment the sale is recorded:
--   avg_cost_rate_snapshot = moving-average cost of the branch's
--     Riyal pool just before the sale (pool cost Rs. / pool Riyal;
--     receipts add Riyal + Rs. to the pool, sales remove Riyal at
--     the pool average, so the average only moves on a receipt),
--   cost_rs_snapshot       = ROUND(riyal_amount x that rate, 2),
--   profit_rs_snapshot     = rs_amount - cost_rs_snapshot.
-- Totals, cards and the list read the snapshot, so later receipts
-- can never restate a past sale's profit. RECEIVED rows keep all
-- three NULL. Voiding a sale keeps its snapshot on the row but
-- excludes it from every total (status stays the authority).
--
-- Legacy backfill: ACTIVE rows are replayed per branch in id
-- (recording) order with the same moving-average pool the code
-- uses, and each ACTIVE legacy SOLD row without a snapshot gets
-- the snapshot it would have received at sale time. The example
-- above therefore backfills to +Rs. 100 even though the Rs. 80
-- receipt already exists. Sales whose covering receipt was voided
-- after the sale (pool empty/negative at their turn in the replay)
-- fall back to the branch's all-time ACTIVE received average --
-- the figure the old code displayed for them -- and a branch with
-- no ACTIVE receipt at all falls back to the sale's own rate
-- (profit 0). VOID legacy sales are left NULL: they are excluded
-- from totals and the list shows no profit for them. Re-running
-- this file is safe: the backfill only fills NULL snapshots, and
-- the replay deducts an already-stored snapshot cost from the
-- pool instead of recomputing it.
--
-- Deploy order: run with (or before) the code. The code probes for
-- these columns, so code-first deployment still records entries
-- (sales without a snapshot) and this backfill locks their profit
-- when the migration runs. App does not auto-run migrations.

ALTER TABLE `riyal_transactions`
  ADD COLUMN `avg_cost_rate_snapshot` DECIMAL(10,4) DEFAULT NULL AFTER `rs_amount`,
  ADD COLUMN `cost_rs_snapshot` DECIMAL(14,2) DEFAULT NULL AFTER `avg_cost_rate_snapshot`,
  ADD COLUMN `profit_rs_snapshot` DECIMAL(14,2) DEFAULT NULL AFTER `cost_rs_snapshot`,
  ADD CONSTRAINT `chk_riyal_snapshot_shape` CHECK (
    (`type` = 'RECEIVED'
      AND `avg_cost_rate_snapshot` IS NULL
      AND `cost_rs_snapshot` IS NULL
      AND `profit_rs_snapshot` IS NULL)
    OR (`type` = 'SOLD'
      AND ((`avg_cost_rate_snapshot` IS NULL
            AND `cost_rs_snapshot` IS NULL
            AND `profit_rs_snapshot` IS NULL)
        OR (`avg_cost_rate_snapshot` > 0 AND `avg_cost_rate_snapshot` <= 1000
            AND `cost_rs_snapshot` >= 0
            AND `profit_rs_snapshot` IS NOT NULL)))
  );

-- The replay recurses once per ACTIVE row in a branch; the server
-- default recursion cap (1000) is too small for a busy ledger.
-- The cap has a different name on MariaDB and MySQL, so pick the
-- right one for this server (setting the other name errors).
SET @riyal_recursion_sql = IF(VERSION() LIKE '%MariaDB%',
  'SET SESSION max_recursive_iterations = 1000000',
  'SET SESSION cte_max_recursion_depth = 1000000');
PREPARE `riyal_recursion_stmt` FROM @riyal_recursion_sql;
EXECUTE `riyal_recursion_stmt`;
DEALLOCATE PREPARE `riyal_recursion_stmt`;

DROP TEMPORARY TABLE IF EXISTS `tmp_riyal_sale_snapshot`;

CREATE TEMPORARY TABLE `tmp_riyal_sale_snapshot` AS
WITH RECURSIVE
`fallback` AS (
  SELECT `branch_id`,
         ROUND(SUM(`rs_amount`) / SUM(`riyal_amount`), 4) AS `avg_rate`
  FROM `riyal_transactions`
  WHERE `status` = 'ACTIVE' AND `type` = 'RECEIVED'
  GROUP BY `branch_id`
),
`numbered` AS (
  SELECT t.`id`, t.`branch_id`, t.`type`, t.`riyal_amount`, t.`rate`,
         t.`rs_amount`, t.`avg_cost_rate_snapshot`, t.`cost_rs_snapshot`,
         t.`profit_rs_snapshot`,
         ROW_NUMBER() OVER (PARTITION BY t.`branch_id` ORDER BY t.`id`) AS `rn`
  FROM `riyal_transactions` t
  WHERE t.`status` = 'ACTIVE'
),
`replay` AS (
  -- First ACTIVE row of each branch: pool starts empty.
  SELECT n.`id`,
         n.`branch_id`,
         CAST(n.`rn` AS UNSIGNED) AS `rn`,
         n.`type`,
         CAST(CASE WHEN n.`type` = 'RECEIVED'
                   THEN n.`riyal_amount` ELSE -n.`riyal_amount` END
              AS DECIMAL(18,2)) AS `balance_riyal`,
         CAST(CASE WHEN n.`type` = 'RECEIVED' THEN n.`rs_amount`
                   ELSE -COALESCE(n.`cost_rs_snapshot`,
                          ROUND(n.`riyal_amount`
                                * COALESCE(f.`avg_rate`, n.`rate`), 2))
              END AS DECIMAL(18,2)) AS `pool_cost_rs`,
         CAST(CASE WHEN n.`type` = 'SOLD'
                   THEN COALESCE(n.`avg_cost_rate_snapshot`,
                                 COALESCE(f.`avg_rate`, n.`rate`))
              END AS DECIMAL(10,4)) AS `avg_cost_rate_snapshot`,
         CAST(CASE WHEN n.`type` = 'SOLD'
                   THEN COALESCE(n.`cost_rs_snapshot`,
                          ROUND(n.`riyal_amount`
                                * COALESCE(f.`avg_rate`, n.`rate`), 2))
              END AS DECIMAL(14,2)) AS `cost_rs_snapshot`,
         CAST(CASE WHEN n.`type` = 'SOLD'
                   THEN COALESCE(n.`profit_rs_snapshot`,
                          n.`rs_amount`
                          - COALESCE(n.`cost_rs_snapshot`,
                              ROUND(n.`riyal_amount`
                                    * COALESCE(f.`avg_rate`, n.`rate`), 2)))
              END AS DECIMAL(14,2)) AS `profit_rs_snapshot`
  FROM `numbered` n
  LEFT JOIN `fallback` f ON f.`branch_id` = n.`branch_id`
  WHERE n.`rn` = 1

  UNION ALL

  -- Each next row moves the pool: a receipt adds Riyal + Rs.
  -- (first covering any negative-pool deficit, which creates no
  -- cost; only the surplus carries this receipt's rate), a sale
  -- removes Riyal at the pool average just before it. A pool that
  -- lands exactly on zero Riyal carries zero cost, so no rounding
  -- or voided-receipt residue distorts the next receipt's average.
  SELECT n.`id`,
         n.`branch_id`,
         CAST(n.`rn` AS UNSIGNED),
         n.`type`,
         CAST(p.`balance_riyal`
              + CASE WHEN n.`type` = 'RECEIVED'
                     THEN n.`riyal_amount` ELSE -n.`riyal_amount` END
              AS DECIMAL(18,2)),
         CAST(CASE
           WHEN p.`balance_riyal`
                + CASE WHEN n.`type` = 'RECEIVED'
                       THEN n.`riyal_amount` ELSE -n.`riyal_amount` END = 0
             THEN 0
           WHEN n.`type` = 'RECEIVED' AND p.`balance_riyal` < 0
             THEN (p.`balance_riyal` + n.`riyal_amount`) * n.`rate`
           WHEN n.`type` = 'RECEIVED'
             THEN p.`pool_cost_rs` + n.`rs_amount`
           ELSE p.`pool_cost_rs`
                - COALESCE(n.`cost_rs_snapshot`,
                    ROUND(n.`riyal_amount` * CASE
                      WHEN p.`balance_riyal` > 0 AND p.`pool_cost_rs` > 0
                        THEN ROUND(p.`pool_cost_rs` / p.`balance_riyal`, 4)
                      ELSE COALESCE(f.`avg_rate`, n.`rate`) END, 2))
         END AS DECIMAL(18,2)),
         CAST(CASE WHEN n.`type` = 'SOLD'
                   THEN COALESCE(n.`avg_cost_rate_snapshot`, CASE
                     WHEN p.`balance_riyal` > 0 AND p.`pool_cost_rs` > 0
                       THEN ROUND(p.`pool_cost_rs` / p.`balance_riyal`, 4)
                     ELSE COALESCE(f.`avg_rate`, n.`rate`) END)
              END AS DECIMAL(10,4)),
         CAST(CASE WHEN n.`type` = 'SOLD'
                   THEN COALESCE(n.`cost_rs_snapshot`,
                     ROUND(n.`riyal_amount` * CASE
                       WHEN p.`balance_riyal` > 0 AND p.`pool_cost_rs` > 0
                         THEN ROUND(p.`pool_cost_rs` / p.`balance_riyal`, 4)
                       ELSE COALESCE(f.`avg_rate`, n.`rate`) END, 2))
              END AS DECIMAL(14,2)),
         CAST(CASE WHEN n.`type` = 'SOLD'
                   THEN COALESCE(n.`profit_rs_snapshot`,
                     n.`rs_amount`
                     - COALESCE(n.`cost_rs_snapshot`,
                         ROUND(n.`riyal_amount` * CASE
                           WHEN p.`balance_riyal` > 0 AND p.`pool_cost_rs` > 0
                             THEN ROUND(p.`pool_cost_rs` / p.`balance_riyal`, 4)
                           ELSE COALESCE(f.`avg_rate`, n.`rate`) END, 2)))
              END AS DECIMAL(14,2))
  FROM `replay` p
  JOIN `numbered` n
    ON n.`branch_id` = p.`branch_id` AND n.`rn` = p.`rn` + 1
  LEFT JOIN `fallback` f ON f.`branch_id` = n.`branch_id`
)
SELECT `id`, `avg_cost_rate_snapshot`, `cost_rs_snapshot`, `profit_rs_snapshot`
FROM `replay`
WHERE `type` = 'SOLD';

UPDATE `riyal_transactions` t
JOIN `tmp_riyal_sale_snapshot` s ON s.`id` = t.`id`
SET t.`avg_cost_rate_snapshot` = s.`avg_cost_rate_snapshot`,
    t.`cost_rs_snapshot` = s.`cost_rs_snapshot`,
    t.`profit_rs_snapshot` = s.`profit_rs_snapshot`
WHERE t.`type` = 'SOLD'
  AND t.`status` = 'ACTIVE'
  AND t.`profit_rs_snapshot` IS NULL;

DROP TEMPORARY TABLE IF EXISTS `tmp_riyal_sale_snapshot`;
