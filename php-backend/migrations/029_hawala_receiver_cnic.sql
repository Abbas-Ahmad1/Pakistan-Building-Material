-- Migration 029: Hawala receiver CNIC proof.
--
-- A checkbox tick alone is no proof the receiver got the cash, so
-- paying an order receiver now requires their CNIC number (13
-- digits, stored formatted #####-#######-#). It may be recorded
-- when the order is created, or entered at payment time; unticking
-- keeps it as the known identity. ADMIN sees the full number,
-- cashiers see it masked (enforced in HawalaController).

ALTER TABLE `hawala_order_receivers`
  ADD COLUMN `receiver_cnic` VARCHAR(15) DEFAULT NULL AFTER `receiver_mobile`,
  ADD INDEX `idx_hawala_receivers_cnic` (`receiver_cnic`);
