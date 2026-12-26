import { useState } from 'react';
import { capitalizeName, validateName, validatePhone } from '../utils/auth';
import {
  cnicProblem, codeProblem, fieldErrorStyle, formatCNIC, formatHospitalNumber, formatPhone,
  hospitalNumberProblem, passwordProblem, validateText,
} from '../utils/validation';

/**
 * <input> and <textarea> that check what is typed, while it is typed.
 *
 *   <CheckedInput kind="phone" className="form-input" value={v} onChange={...} />
 *   <CheckedArea label="Reason" min={10} max={500} value={v} onChange={...} />
 *
 * Every form checked its fields only when it was sent, so letters could sit in a
 * phone field with no word of it. These take the props of the plain element and
 * add two things: characters that can never be right (letters in a phone number,
 * digits in a name) are not accepted, and what is wrong is said under the field
 * as soon as the person leaves it.
 *
 * The form's own check on submit stays, and the server has the last word.
 *
 * kind: name | phone | cnic | hospitalNumber | code | label | text | password | number | date
 */
const KINDS = {
  name: {
    wrong: /[^\p{L}\p{M}\s'’‘.-]/u,
    clean: (v) => capitalizeName(v.replace(/[’‘]/g, "'").replace(/[^\p{L}\p{M}\s'.-]/gu, '').replace(/\s{2,}/g, ' ')),
    hint: 'A name can only have letters, spaces, hyphens, apostrophes and periods.',
    problem: (v, { label }) => {
      const r = validateName(v);
      return r.ok ? null : r.error.replace(/^Name/, label || 'Name');
    },
  },
  phone: {
    wrong: /[^\d\s+().-]/,
    clean: formatPhone,
    hint: 'A phone number can only have digits, for example 0300-1234567.',
    problem: (v) => validatePhone(v).error || null,
  },
  cnic: {
    wrong: /[^\d\s-]/,
    clean: formatCNIC,
    hint: 'A CNIC can only have digits.',
    problem: cnicProblem,
  },
  hospitalNumber: {
    wrong: /[^A-Za-z0-9\-/\s]/,
    clean: formatHospitalNumber,
    hint: 'Only letters, digits and dashes can be used here.',
    problem: hospitalNumberProblem,
  },
  code: {
    wrong: /[^A-Za-z0-9 ._-]/,
    clean: (v) => v.replace(/[^A-Za-z0-9 ._-]/g, ''),
    hint: 'Only letters, numbers, spaces, dots and dashes can be used here.',
    problem: codeProblem,
  },
  label: {
    // Four or more digits and not one letter is already wrong, no need to wait.
    early: (v) => /^[\d\s\W]*$/.test(v) && !/\p{L}/u.test(v) && v.replace(/\D/g, '').length >= 4,
    problem: (v, { label, min, max }) => validateText(v, label || 'This', { mode: 'label', min, max }).error || null,
  },
  text: {
    problem: (v, { label, min, max }) => validateText(v, label || 'This', { min, max }).error || null,
  },
  password: { problem: passwordProblem },
  number: {
    early: (v, { min, max }) => (max !== undefined && Number(v) > Number(max)) || (Number(min) >= 0 && Number(v) < 0),
    problem: (v, { label, min, max }) => {
      const n = Number(v);
      const what = label || 'This';
      if (!Number.isFinite(n)) return `${what} must be a number.`;
      if (min !== undefined && max !== undefined && (n < Number(min) || n > Number(max))) return `${what} must be between ${min} and ${max}.`;
      if (min !== undefined && n < Number(min)) return `${what} must be ${min} or more.`;
      if (max !== undefined && n > Number(max)) return `${what} must be ${max} or less.`;
      return null;
    },
  },
  date: {
    problem: (v, { label, min, max }) => {
      const show = (d) => new Date(d.length > 10 ? d : `${d}T00:00`).toLocaleString(undefined, d.length > 10
        ? { dateStyle: 'medium', timeStyle: 'short' } : { dateStyle: 'medium' });
      if (min && v < min) return `${label || 'The date'} cannot be before ${show(min)}.`;
      if (max && v > max) return `${label || 'The date'} cannot be after ${show(max)}.`;
      return null;
    },
  },
};

const useChecked = ({ kind, value, onChange, onBlur, onKeyDown, disabled, label, min, max, step }) => {
  const k = KINDS[kind];
  const [left, setLeft] = useState(false);
  const [refused, setRefused] = useState(false);
  const v = String(value ?? '');

  let error = null;
  if (!disabled) {
    if (refused) error = k.hint;
    else if (v.trim() && (left || k.early?.(v, { min, max }))) error = k.problem(v, { label, min, max });
  }

  return {
    error,
    handlers: {
      onChange: (e) => {
        const raw = e.target.value;
        setRefused(!!k.wrong?.test(raw));
        const next = k.clean ? k.clean(raw) : raw;
        if (next !== raw) {
          // Keep the cursor where it was: setting the value sends it to the end.
          const at = e.target.selectionStart;
          e.target.value = next;
          if (at !== null && at < raw.length) {
            const to = k.clean(raw.slice(0, at)).length;
            e.target.setSelectionRange(to, to);
          }
        }
        onChange?.(e);
      },
      onBlur: (e) => { setLeft(true); setRefused(false); onBlur?.(e); },
      onKeyDown: (e) => {
        // A number box takes "e", "+" and "-" and then reports an empty value.
        if (kind === 'number' && (/^[eE+]$/.test(e.key) || (e.key === '-' && Number(min) >= 0) || (/^[.,]$/.test(e.key) && Number(step) === 1))) e.preventDefault();
        onKeyDown?.(e);
      },
    },
  };
};

const bad = (style, error) => (error ? { ...style, borderColor: 'var(--danger, #e15b64)' } : style);

const Problem = ({ error }) => (error ? <div role="alert" style={fieldErrorStyle}>{error}</div> : null);

export const CheckedInput = ({ kind = 'text', label, min, max, style, ...props }) => {
  const { error, handlers } = useChecked({ kind, label, min, max, ...props });
  const ranged = kind === 'number' || kind === 'date';
  const type = props.type || { phone: 'tel', number: 'number', date: 'date', password: 'password' }[kind] || 'text';
  return (
    <>
      <input {...props} {...handlers} type={type} style={bad(style, error)} aria-invalid={!!error}
        inputMode={props.inputMode || { phone: 'tel', cnic: 'numeric' }[kind]}
        {...(ranged ? { min, max } : { maxLength: props.maxLength ?? max })} />
      <Problem error={error} />
    </>
  );
};

export const CheckedArea = ({ label, min, max, style, ...props }) => {
  const { error, handlers } = useChecked({ kind: 'text', label, min, max, ...props });
  return (
    <>
      <textarea {...props} {...handlers} style={bad(style, error)} aria-invalid={!!error} maxLength={props.maxLength ?? max} />
      <Problem error={error} />
    </>
  );
};
