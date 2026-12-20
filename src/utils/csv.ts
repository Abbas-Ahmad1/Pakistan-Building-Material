// CSV export helper (Batch 3): proper quoting/escaping plus spreadsheet
// formula-injection defence.

const escapeCell = (value: string | number | null | undefined): string => {
  if (value === null || value === undefined) return '""';
  // Real numbers stay numeric (a negative balance is not a formula).
  if (typeof value === 'number') {
    return Number.isFinite(value) ? `"${value}"` : '""';
  }
  let text = String(value);
  // Formula injection: a cell starting with = + - @ (or tab/CR before
  // one) is executed as a formula by Excel/Sheets. Prefix an apostrophe
  // so it is treated as plain text.
  if (/^[\t\r]*[=+\-@]/.test(text)) {
    text = "'" + text;
  }
  // Quote the cell and double any embedded quotes (RFC 4180); commas and
  // newlines inside the quotes are then safe.
  return `"${text.replace(/"/g, '""')}"`;
};

export const buildCsv = (
  headers: string[],
  rows: (string | number | null | undefined)[][]
): string =>
  [headers, ...rows].map((row) => row.map(escapeCell).join(',')).join('\r\n');

export const downloadCsv = (
  filename: string,
  headers: string[],
  rows: (string | number | null | undefined)[][]
): void => {
  // BOM so Excel opens Urdu/special characters as UTF-8, not mojibake.
  const blob = new Blob(['\uFEFF' + buildCsv(headers, rows)], {
    type: 'text/csv;charset=utf-8',
  });
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = filename.endsWith('.csv') ? filename : `${filename}.csv`;
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  setTimeout(() => URL.revokeObjectURL(url), 1000);
};
