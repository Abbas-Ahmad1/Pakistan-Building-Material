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
 * Compact money label without forced decimals ("Rs. 1,234" /
 * "Rs. 1,234.5"), for dense lists/cards that used local rs()/fmt()
 * copies. Same grouping as formatMoney; paisa still show when present.
 */
export const formatRsTrim = (amount: unknown): string =>
  `Rs. ${(Number(amount) || 0).toLocaleString('en-US', { maximumFractionDigits: 2 })}`;

/** Compact money number without the Rs. prefix or forced decimals. */
export const formatMoneyTrim = (amount: unknown): string =>
  (Number(amount) || 0).toLocaleString('en-US', { maximumFractionDigits: 2 });

/**
 * Escape a value interpolated into print-window HTML strings, where
 * React's own escaping does not apply (receipt/quotation/estimate).
 */
export const escapeHtml = (value: unknown): string =>
  String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');

/**
 * Printed-document footer rule (Abbas, 2026-12-20): no "Thank you
 * for your business!" on bills/quotations, even if an old settings
 * value still contains it; the rest of the footer stays.
 */
export const cleanInvoiceFooter = (value?: string | null): string =>
  (value || '')
    .replace(/thank you for your business!?/gi, '')
    .replace(/\s{2,}/g, ' ')
    .trim();

/**
 * Shop calendar date (Asia/Karachi) as YYYY-MM-DD, independent of the
 * device timezone (R-11): the backend dates every bill/expense/report
 * in Asia/Karachi, so a device set to another timezone must not
 * default a form or filter to its own local "today".
 */
export const karachiToday = (now: Date = new Date()): string => {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Karachi',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).formatToParts(now);
  const get = (type: string) => parts.find((p) => p.type === type)?.value ?? '';
  return `${get('year')}-${get('month')}-${get('day')}`;
};

/** Karachi today shifted by whole days (e.g. quotation validity +15). */
export const karachiDatePlus = (days: number, now: Date = new Date()): string => {
  const [y, m, d] = karachiToday(now).split('-').map(Number);
  const shifted = new Date(Date.UTC(y, m - 1, d + days));
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${shifted.getUTCFullYear()}-${pad(shifted.getUTCMonth() + 1)}-${pad(shifted.getUTCDate())}`;
};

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

/**
 * Amount in English words, Pakistani numbering (thousand / lakh /
 * crore), for printed receipts: 150000 -> "One Lakh Fifty Thousand
 * Rupees Only". Paisa are spelled out when present.
 */
export const amountInWords = (amount: unknown): string => {
  const n = Math.round(Math.abs(Number(amount) || 0) * 100) / 100;
  const rupees = Math.floor(n);
  const paisa = Math.round((n - rupees) * 100);
  const ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine',
    'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
  const tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
  const two = (v: number): string =>
    v < 20 ? ones[v] : tens[Math.floor(v / 10)] + (v % 10 ? ' ' + ones[v % 10] : '');
  const three = (v: number): string =>
    (v >= 100 ? ones[Math.floor(v / 100)] + ' Hundred' + (v % 100 ? ' ' : '') : '') + (v % 100 ? two(v % 100) : '');
  const words = (v: number): string => {
    if (v === 0) return 'Zero';
    const parts: string[] = [];
    const crore = Math.floor(v / 10000000);
    const lakh = Math.floor((v % 10000000) / 100000);
    const thousand = Math.floor((v % 100000) / 1000);
    const rest = v % 1000;
    if (crore) parts.push(words(crore) + ' Crore');
    if (lakh) parts.push(two(lakh) + ' Lakh');
    if (thousand) parts.push(two(thousand) + ' Thousand');
    if (rest) parts.push(three(rest));
    return parts.join(' ');
  };
  let out = words(rupees) + (rupees === 1 ? ' Rupee' : ' Rupees');
  if (paisa) out += ' and ' + two(paisa) + (paisa === 1 ? ' Paisa' : ' Paisa');
  return out + ' Only';
};
