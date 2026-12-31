-- Migration 044: hawala form — receiver amount entered in Riyal
-- (Abbas, 2026-12-31).
--
-- The Saudi assistant now enters each receiver's amount in Riyal;
-- the server converts to Rs. at the entered current Riyal rate
-- (Riyal x rate, rounded to 2dp per receiver) and stores the Rs.
-- amount in the existing amount/total_amount columns, so approve
-- -> hawala order is unchanged. The entered Riyal is kept as
-- proof: per receiver and as the request total. NULL for
-- requests submitted before this migration (Rs.-first form).
--
-- Deploy order: run with (or before) the code. The code probes
-- for these columns, so code-first deployment still works (Rs.
-- conversion stored, Riyal proof not kept) until this has run.

ALTER TABLE `hawala_requests`
  ADD COLUMN `riyal_total` DECIMAL(14,2) DEFAULT NULL AFTER `riyal_rate`,
  ADD CONSTRAINT `chk_hawala_req_riyal_total`
    CHECK (`riyal_total` IS NULL OR `riyal_total` > 0);

ALTER TABLE `hawala_request_receivers`
  ADD COLUMN `riyal_amount` DECIMAL(12,2) DEFAULT NULL AFTER `amount`,
  ADD CONSTRAINT `chk_hawala_req_recv_riyal`
    CHECK (`riyal_amount` IS NULL OR `riyal_amount` > 0);
