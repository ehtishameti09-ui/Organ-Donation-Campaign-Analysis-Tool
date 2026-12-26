/**
 * Free-text validation shared by every form.
 *
 * Mirrors backend/app/Rules/MeaningfulText.php; keep the two in step. The
 * backend is the guarantee (the API can be called directly); this copy exists so
 * a user sees the problem under the field instead of after a round trip.
 *
 *   mode 'free'  - notes, reasons, addresses, histories. Numbers are allowed
 *                  ("BP 120/80, Cr 1.2"), but the text needs at least two
 *                  letters and letters must be at least a quarter of its letters
 *                  and digits.
 *   mode 'label' - short descriptive values: cause of death, diagnosis,
 *                  relationship, department, hospital name. At least as many
 *                  letters as digits, and ordinary punctuation only.
 *
 * Both refuse control characters, one letter repeated ("aaaa") and keys hit at
 * random ("dfsdgsdfg", see mashed()).
 * Person names use validateName() in auth.js (PersonName.php on the server).
 */

const LETTER = /\p{L}/gu;
const DIGIT = /\p{N}/gu;
const CONTROL = /[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/; // eslint-disable-line no-control-regex
const LABEL_CHARS = /^[\p{L}\p{M}\p{N}\s.,'’"?!()\-/&:;+#%]+$/u;

/**
 * Keys hit at random: one letter four times in a row, or a word of six or more
 * plain letters with no vowel. Capitals are left alone ("MBBS FCPS" is a real
 * answer). In a long note one odd word is a typing mistake, so there at least
 * half of the words have to be like that. Mirrors MeaningfulText::mashed().
 */
export const mashed = (value, anyWord = true) => {
  const words = (value || '').match(/\p{L}{2,}/gu) || [];
  const bad = words.filter((w) => /(\p{L})\1{3,}/iu.test(w)
    || (/^[A-Za-z]{6,}$/.test(w) && !/[aeiouy]/i.test(w) && w !== w.toUpperCase()));
  return bad.length > 0 && (anyWord || bad.length * 2 >= words.length);
};

/** Digits only, written as 0300-1234567 or +92 300 1234567. Other countries keep their "+". */
export const formatPhone = (value) => {
  const raw = (value || '').trim();
  let digits = raw.replace(/\D/g, '');
  let plus = raw.startsWith('+');
  if (!plus && digits.startsWith('00')) { plus = true; digits = digits.slice(2); }
  if (digits.startsWith('92')) {
    const rest = digits.slice(2, 13);
    if (!rest) return '+92';
    return rest.length <= 3 ? `+92 ${rest}` : `+92 ${rest.slice(0, 3)} ${rest.slice(3)}`;
  }
  if (plus) return `+${digits.slice(0, 15)}`;
  const local = digits.slice(0, 11);
  return local.length <= 4 ? local : `${local.slice(0, 4)}-${local.slice(4)}`;
};

export const formatCNIC = (value) => {
  const d = (value || '').replace(/\D/g, '').slice(0, 13);
  if (d.length <= 5) return d;
  if (d.length <= 12) return `${d.slice(0, 5)}-${d.slice(5)}`;
  return `${d.slice(0, 5)}-${d.slice(5, 12)}-${d.slice(12)}`;
};

/** Same rule as the server's ValidCnic. Returns an error message, or null. */
export const cnicProblem = (value) => {
  if (!/^\d{5}-\d{7}-\d$/.test(value || '')) return 'The CNIC must have 13 digits, in the format XXXXX-XXXXXXX-X.';
  if (new Set(value.replace(/-/g, '')).size === 1) return 'Please enter the real CNIC number.';
  return null;
};

export const formatHospitalNumber = (value) => (value || '').toUpperCase().replace(/[^A-Z0-9\-/]/g, '').slice(0, 50);

/** Same rule as the server's HospitalNumber. Returns an error message, or null. */
export const hospitalNumberProblem = (value) =>
  (/\d/.test(value || '') && /^[A-Z]{2,}[-/][A-Z0-9]+(?:[-/][A-Z0-9]+)+$/i.test((value || '').trim())
    ? null
    : 'Use a format like PMDC-AKU-1985-001: letters first, then parts joined by dashes, with at least one digit.');

/** Short codes and version labels: letters, numbers, spaces, dots and dashes. */
export const codeProblem = (value) =>
  (/^[A-Za-z0-9][A-Za-z0-9 ._-]*$/.test((value || '').trim()) ? null : 'Use letters, numbers, spaces, dots and dashes, starting with a letter or number.');

/**
 * @param {string} value
 * @param {string} label      Field name for the message, e.g. "Cause of death".
 * @param {object} [opts]
 * @param {'free'|'label'} [opts.mode='free']
 * @param {boolean} [opts.required=false]
 * @param {number} [opts.min]  Minimum length (characters, after trimming).
 * @param {number} [opts.max]  Maximum length.
 * @returns {{ ok: boolean, error?: string }}
 */
export const validateText = (value, label, { mode = 'free', required = false, min, max } = {}) => {
  const v = (value ?? '').toString().trim();
  if (!v) return required ? { ok: false, error: `${label} is required.` } : { ok: true };

  if (min && v.length < min) return { ok: false, error: `${label} must be at least ${min} characters.` };
  if (max && v.length > max) return { ok: false, error: `${label} must be ${max} characters or fewer.` };
  if (CONTROL.test(v)) return { ok: false, error: `${label} contains characters that are not allowed.` };

  const letters = (v.match(LETTER) || []).length;
  const digits = (v.match(DIGIT) || []).length;

  if (letters === 0) {
    return { ok: false, error: digits > 0 ? `${label} must be written in words, not only numbers.` : `${label} must be written in words.` };
  }
  if (letters < 2) return { ok: false, error: `${label} must be written in words.` };

  const distinct = new Set((v.toLowerCase().match(LETTER) || [])).size;
  if (distinct < 2) return { ok: false, error: `${label} does not look like real text.` };

  if (mashed(v, mode === 'label')) return { ok: false, error: `${label} does not look like real text.` };

  if (mode === 'label') {
    if (digits > letters) return { ok: false, error: `${label} is mostly numbers. Please describe it in words.` };
    if (!LABEL_CHARS.test(v)) return { ok: false, error: `${label} can only contain letters, numbers, spaces and basic punctuation.` };
    return { ok: true };
  }

  if (letters / (letters + digits) < 0.25) {
    return { ok: false, error: `${label} is mostly numbers. Please describe it in words.` };
  }
  return { ok: true };
};

/**
 * Validate several fields at once; returns the first error, or null.
 *
 *   const err = firstTextError([
 *     [form.cause, 'Cause of death', { mode: 'label', required: true }],
 *     [form.notes, 'Clinical notes'],
 *   ]);
 *   if (err) { toast(err, 'error'); return; }
 */
export const firstTextError = (checks) => {
  for (const [value, label, opts] of checks) {
    const r = validateText(value, label, opts);
    if (!r.ok) return r.error;
  }
  return null;
};

/** Same rule as the server's StrongPassword. Returns an error message, or null. */
export const passwordProblem = (pw = '') => {
  if (pw.length < 12) return 'Password must be at least 12 characters long.';
  if (!/[A-Z]/.test(pw)) return 'Password must contain at least one uppercase letter.';
  if (!/[a-z]/.test(pw)) return 'Password must contain at least one lowercase letter.';
  if (!/[0-9]/.test(pw)) return 'Password must contain at least one number.';
  if (!/[^A-Za-z0-9]/.test(pw)) return 'Password must contain at least one special character.';
  return null;
};

export const fieldErrorStyle = { color: 'var(--danger, #e15b64)', fontSize: '12px', marginTop: '4px', fontWeight: 500 };

/** Today, or some days from it, as a date field writes it: YYYY-MM-DD in local time. */
export const today = (days = 0) => {
  const d = new Date();
  d.setDate(d.getDate() + days);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};
