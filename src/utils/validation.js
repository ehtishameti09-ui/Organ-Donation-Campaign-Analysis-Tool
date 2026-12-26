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
 * Both refuse control characters and one letter repeated ("aaaa").
 * Person names use validateName() in auth.js (PersonName.php on the server).
 */

const LETTER = /\p{L}/gu;
const DIGIT = /\p{N}/gu;
const CONTROL = /[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/; // eslint-disable-line no-control-regex
const LABEL_CHARS = /^[\p{L}\p{M}\p{N}\s.,'’"?!()\-/&:;+#%]+$/u;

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

/** Small inline message under a field. Renders nothing when there is no error. */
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
