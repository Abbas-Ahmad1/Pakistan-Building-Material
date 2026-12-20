// Shared display / contact helpers (Batch 3). One place for money
// formatting and WhatsApp number normalisation so every screen agrees.

/** Money number with thousands separators and always 2 decimals. */
export const formatMoney = (amount: unknown): string => {
  const n = Number(amount);
  return (Number.isFinite(n) ? n : 0).toLocaleString('en-US', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  });
};

/** "Rs. 1,234.50" style label. */
export const formatRs = (amount: unknown): string => `Rs. ${formatMoney(amount)}`;

/**
 * Normalise a Pakistani mobile to the international digits WhatsApp
 * expects (92xxxxxxxxxx, no + / 00 / leading 0):
 *   0300-1234567, +92 300 1234567, 0092 300 1234567, 923001234567
 * all become 923001234567. Returns '' when there is no usable number.
 */
export const normalizeWhatsAppNumber = (raw: unknown): string => {
  let digits = String(raw ?? '').replace(/\D/g, '');
  if (digits.startsWith('0092')) digits = digits.slice(2); // 0092… -> 92…
  if (digits.startsWith('0')) digits = '92' + digits.slice(1); // 03… -> 923…
  else if (digits.length === 10 && digits.startsWith('3')) digits = '92' + digits;
  return digits.length >= 11 ? digits : '';
};

/**
 * Truthiness for MySQL TINYINT flags, which may arrive as 1/0, "1"/"0"
 * or true/false depending on PDO settings. Boolean("0") is true, so a
 * plain Boolean() check marks every branch as main.
 */
export const isTruthyFlag = (value: unknown): boolean =>
  value === true || value === 1 || value === '1';
