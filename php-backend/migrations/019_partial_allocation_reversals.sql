-- Migration 019: allow several REVERSAL rows per allocation.
-- A sales return credit can partially reverse a customer payment
-- allocation (e.g. Rs. 400 of a Rs. 1,000 allocation), leaving a
-- remaining net of Rs. 600 that a later payment reversal (or a second
-- return, or a sale void) must still be able to reverse. The unique
-- key on reversal_of_allocation_id allowed only ONE reversal row per
-- allocation, so that remainder could never be recorded and the money
-- disappeared from the khata. REVERSAL rows already carry their amount,
-- so the net allocated is ALLOCATION amount minus the SUM of REVERSAL
-- amounts pointing at it; only the uniqueness has to go. The supplier
-- allocation table gets the same change for symmetry. A plain index on
-- the same column replaces each unique key (the self-referencing
-- foreign key and the net-amount lookups still need it); it is added
-- before the unique key is dropped so the foreign key always has an
-- index. No existing rows are changed.

ALTER TABLE `customer_payment_allocations`
  ADD INDEX `idx_payment_alloc_reversal_of` (`reversal_of_allocation_id`);

ALTER TABLE `customer_payment_allocations`
  DROP INDEX `uq_payment_alloc_reversal_of`;

ALTER TABLE `supplier_payment_allocations`
  ADD INDEX `idx_sup_alloc_reversal_of` (`reversal_of_allocation_id`);

ALTER TABLE `supplier_payment_allocations`
  DROP INDEX `uq_sup_alloc_reversal_of`;
