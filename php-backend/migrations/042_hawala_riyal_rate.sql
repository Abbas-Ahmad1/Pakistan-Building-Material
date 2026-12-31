-- Migration 042: hawala form — optional sender mobile + Riyal rate
-- (Abbas, 2026-12-31).
--
-- 1. Sender mobile on the public form is no longer mandatory:
--    hawala_requests.sender_mobile becomes NULLable (empty form
--    field stores NULL; a provided number is still validated).
-- 2. The assistant must enter the current Riyal rate (Rs. per
--    Riyal) he collected at, as proof. Stored on the request and
--    shown in Pending Requests with the implied Riyal amount
--    (total Rs. / rate). NULL for requests submitted before this
--    migration. On approve, the rate is also written into the
--    hawala order note so the proof survives approval.
--
-- Deploy order: run with (or before) the code. The code tolerates
-- the column being absent (rate validated but not stored, empty
-- mobile stored as '' for the old NOT NULL column), so code-first
-- deployment does not break the form, but the proof is only kept
-- once this has run.

ALTER TABLE `hawala_requests`
  MODIFY COLUMN `sender_mobile` VARCHAR(20) DEFAULT NULL,
  ADD COLUMN `riyal_rate` DECIMAL(10,4) DEFAULT NULL AFTER `total_amount`,
  ADD CONSTRAINT `chk_hawala_req_riyal_rate`
    CHECK (`riyal_rate` IS NULL OR (`riyal_rate` > 0 AND `riyal_rate` <= 1000));
