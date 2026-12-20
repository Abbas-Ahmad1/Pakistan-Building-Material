-- Migration 018: Batch 3 - cash drawer opening notes.
-- The POS open-shift form collects an opening note, but there was no
-- column to store it in, so it was silently dropped. Nullable TEXT,
-- mirroring closing_notes; existing shifts keep NULL (nothing invented).

ALTER TABLE `cash_drawer_shifts`
  ADD COLUMN `opening_notes` TEXT NULL AFTER `opening_balance`;
