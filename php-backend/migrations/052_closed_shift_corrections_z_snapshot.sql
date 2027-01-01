-- Migration 052: closed-shift correcting entries + Z snapshot
-- (Grand Audit R-05, R-06, R-24). 051 is reserved by another batch.
--
-- R-24: a cash entry paid/received in a shift that has since CLOSED
-- used to be a dead end ("record a correcting entry" with no way to
-- record one): voiding it was refused so the closed Z-report would
-- not be rewritten. Each such table gains void_shift_id: the shift
-- whose drawer physically takes the correcting cash. Voiding while
-- the original shift is still OPEN records void_shift_id = original
-- shift (same-shift net, DrawerCashHelper excludes the original
-- leg); voiding after it closed records the ADMIN's current OPEN
-- shift in the branch, the original leg stays counted in the closed
-- shift, and the correcting cash-in/out is counted in the current
-- shift. Legacy VOID rows keep void_shift_id NULL (they were voided
-- while open, or had no drawer leg) and keep the old drawer maths.
--
-- R-05: unticking (unpay) a Wadi receiver erased paid_at, so a
-- payout made yesterday and unticked today vanished from
-- yesterday's dashboard/daily/summary with no reversal leg today.
-- hawala_receiver_unpay_events is the dated record of every untick:
-- original_paid_at keeps the payout in its original period,
-- unpaid_at carries the negative leg in the untick period, and
-- correction_shift_id is the drawer shift that took the cash back
-- (original shift when still open, else the ADMIN's current open
-- shift; NULL for non-cash payouts).
--
-- R-06: a closed shift stored only some Z terms; shiftDetail mixed
-- those stored figures with live-recomputed terms, so the slip
-- could stop footing to the stored expected cash after later
-- reversals. z_metrics_snapshot stores the full DrawerCashHelper
-- metrics JSON at close; closed detail reads it verbatim. Legacy
-- closed shifts keep NULL and are flagged incomplete by the code.
--
-- Deploy order: run with (or before) the code. The code probes for
-- these columns/table, so code-first deployment keeps the old
-- blocked behaviour (with clearer guidance) until this runs.
-- database.sql parity (fresh install) must add the same table,
-- columns, indexes and FKs plus the migrations-ledger row.

CREATE TABLE IF NOT EXISTS `hawala_receiver_unpay_events` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `receiver_id` INT NOT NULL,
  `order_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `payment_method` VARCHAR(20) NOT NULL DEFAULT 'CASH',
  `original_paid_at` DATETIME DEFAULT NULL,
  `original_shift_id` INT DEFAULT NULL,
  `correction_shift_id` INT DEFAULT NULL,
  `unpaid_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `unpaid_by` INT DEFAULT NULL,
  `reason` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_unpay_receiver` (`receiver_id`),
  INDEX `idx_unpay_branch_original` (`branch_id`, `original_paid_at`),
  INDEX `idx_unpay_branch_unpaid` (`branch_id`, `unpaid_at`),
  INDEX `idx_unpay_original_shift` (`original_shift_id`),
  INDEX `idx_unpay_correction_shift` (`correction_shift_id`),
  CONSTRAINT `fk_unpay_receiver` FOREIGN KEY (`receiver_id`)
    REFERENCES `hawala_order_receivers` (`id`),
  CONSTRAINT `fk_unpay_order` FOREIGN KEY (`order_id`)
    REFERENCES `hawala_orders` (`id`),
  CONSTRAINT `fk_unpay_branch` FOREIGN KEY (`branch_id`)
    REFERENCES `branches` (`id`),
  CONSTRAINT `fk_unpay_original_shift` FOREIGN KEY (`original_shift_id`)
    REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_unpay_correction_shift` FOREIGN KEY (`correction_shift_id`)
    REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_unpay_user` FOREIGN KEY (`unpaid_by`)
    REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_unpay_amount` CHECK (`amount` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `hawala_payments`
  ADD COLUMN `void_shift_id` INT DEFAULT NULL,
  ADD INDEX `idx_hawala_payments_void_shift` (`void_shift_id`),
  ADD CONSTRAINT `fk_hawala_payments_void_shift`
    FOREIGN KEY (`void_shift_id`) REFERENCES `cash_drawer_shifts` (`id`)
    ON DELETE SET NULL;

ALTER TABLE `paint_card_returns`
  ADD COLUMN `void_shift_id` INT DEFAULT NULL,
  ADD INDEX `idx_paint_returns_void_shift` (`void_shift_id`),
  ADD CONSTRAINT `fk_paint_returns_void_shift`
    FOREIGN KEY (`void_shift_id`) REFERENCES `cash_drawer_shifts` (`id`)
    ON DELETE SET NULL;

ALTER TABLE `loading_fee_payments`
  ADD COLUMN `void_shift_id` INT DEFAULT NULL,
  ADD INDEX `idx_loading_payments_void_shift` (`void_shift_id`),
  ADD CONSTRAINT `fk_loading_payments_void_shift`
    FOREIGN KEY (`void_shift_id`) REFERENCES `cash_drawer_shifts` (`id`)
    ON DELETE SET NULL;

ALTER TABLE `general_loans`
  ADD COLUMN `void_shift_id` INT DEFAULT NULL,
  ADD INDEX `idx_general_loans_void_shift` (`void_shift_id`),
  ADD CONSTRAINT `fk_general_loans_void_shift`
    FOREIGN KEY (`void_shift_id`) REFERENCES `cash_drawer_shifts` (`id`)
    ON DELETE SET NULL;

ALTER TABLE `general_loan_repayments`
  ADD COLUMN `void_shift_id` INT DEFAULT NULL,
  ADD INDEX `idx_general_repayments_void_shift` (`void_shift_id`),
  ADD CONSTRAINT `fk_general_repayments_void_shift`
    FOREIGN KEY (`void_shift_id`) REFERENCES `cash_drawer_shifts` (`id`)
    ON DELETE SET NULL;

ALTER TABLE `cash_drawer_shifts`
  ADD COLUMN `z_metrics_snapshot` JSON DEFAULT NULL;
