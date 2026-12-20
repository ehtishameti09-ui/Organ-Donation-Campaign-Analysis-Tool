// CSV cells that are safe to open in a spreadsheet.
//
// Excel, LibreOffice and Google Sheets run a cell that starts with = + - @ (or a
// tab or carriage return) as a formula, so user-typed text such as
// =HYPERLINK("http://bad.example","Verify") would become a live link for
// whoever opens the file (CSV / formula injection). Such a value gets a leading
// apostrophe, which spreadsheets read as "this is text". Real numbers ("-3") are
// left alone. Same rule as the backend's App\Support\Csv.

const FORMULA_START = ['=', '+', '-', '@', '\t', '\r'];

const isNumber = (s) => s.trim() !== '' && !Number.isNaN(Number(s));

/** The value made formula-safe, unquoted. */
export const neutraliseCsvValue = (value) => {
  if (value === null || value === undefined) return '';
  const s = String(value);
  if (s === '' || typeof value === 'number' || isNumber(s)) return s;
  return FORMULA_START.includes(s[0]) ? `'${s}` : s;
};

/** One formula-safe, quoted cell. Quotes are escaped here, once. */
export const csvCell = (value) => `"${neutraliseCsvValue(value).replace(/"/g, '""')}"`;

/** Rows (arrays of values) to CSV text with Windows line endings, as Excel expects. */
export const toCsv = (rows) => rows.map((row) => row.map(csvCell).join(',')).join('\r\n');
