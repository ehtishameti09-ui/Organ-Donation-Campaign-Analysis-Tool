import { useState } from 'react';
import { logPatientCallViaAPI, releaseMatchViaAPI } from '../utils/api';
import { toast } from '../utils/toast';
import { firstTextError } from '../utils/validation';
import { CheckedInput } from './CheckedField';

// Must match CaseApproval::RELEASE_REASONS.
const RELEASE_REASONS = {
  said_no: 'The patient said no or cannot come',
  unreachable: 'The patient could not be reached',
  unfit: 'The patient is not fit for surgery',
  other: 'Another reason',
};

/** One short label for where an approved case stands with its patient. */
export const contactState = (p) => {
  if (!p || (!p.live && !p.reached)) return null;
  if (p.response === 'cannot_come') return { label: 'Cannot come', color: '#c5371f' };
  if (p.response === 'ready') return { label: 'Patient ready', color: '#0eb07a' };
  if (p.reached) return { label: 'Reached by phone', color: '#0eb07a' };
  if (p.overdue) return { label: 'No reply: phone them', color: '#c5371f' };
  return { label: 'Waiting for reply', color: '#e8900a' };
};

export const ContactBadge = ({ contact }) => {
  const s = contactState(contact);
  return s && (
    <span style={{ display: 'inline-block', padding: '2px 9px', borderRadius: '10px', fontSize: '11px', fontWeight: 600, background: `${s.color}1e`, color: s.color, whiteSpace: 'nowrap' }}>
      {s.label}
    </span>
  );
};

const at = (iso) => new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });

/** Give the match up so the organ goes to the next patient. The server decides which reasons fit. */
const ReleaseOrgan = ({ c, own, onUpdated }) => {
  const { release, response } = c.patient_contact;
  const [open, setOpen] = useState(false);
  const [reason, setReason] = useState('');
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const { reasons, hint } = release;
  const chosen = reasons.includes(reason) ? reason : '';
  const organ = c.organ || 'organ';

  const submit = async () => {
    const err = firstTextError([[note, 'Reason', { max: 500, required: chosen === 'other' }]]);
    if ((note.trim() || chosen === 'other') && err) { toast(err, 'error'); return; }
    setBusy(true);
    try {
      const r = await releaseMatchViaAPI(c.id, chosen, note.trim());
      toast(r.message, 'success');
      onUpdated(r.data);
    } catch (e) {
      toast(e.message, 'error');
      setBusy(false);
    }
  };

  return (
    <div style={{ borderTop: '1px solid var(--border)', marginTop: '12px', paddingTop: '10px' }}>
      {!open ? (
        <>
          {reasons.length > 0 && <button className="btn btn-outline btn-sm" onClick={() => setOpen(true)}>Release organ to next patient</button>}
          {reasons.length === 0 && hint && <div style={{ color: 'var(--text3)' }}>{hint}</div>}
        </>
      ) : (
        <>
          <div style={{ fontWeight: 700, marginBottom: '4px' }}>Release organ to next patient</div>
          <p style={{ margin: '0 0 8px', color: 'var(--text2)', lineHeight: 1.6 }}>
            This patient loses this {organ} but stays on the waiting list, and any booked surgery is cancelled.
            {release.too_late
              ? <strong style={{ color: '#c5371f' }}> The {organ} is past its cold storage limit, so it will not be offered to anyone else.</strong>
              : ` The ${organ} is offered to the next suitable patient.`} This cannot be undone.
          </p>
          {response === 'ready' && <p style={{ margin: '0 0 8px', color: '#c5371f', fontWeight: 600 }}>This patient said they are ready. Speak to them before you release the {organ}.</p>}
          <label className="form-label" htmlFor={`release-${c.id}`}>Reason</label>
          <select id={`release-${c.id}`} className="form-input" value={chosen} onChange={(e) => setReason(e.target.value)} disabled={busy} style={{ width: '100%', fontSize: '12px', marginBottom: '8px' }}>
            <option value="">Select a reason…</option>
            {reasons.map((k) => <option key={k} value={k}>{RELEASE_REASONS[k]}</option>)}
          </select>
          {hint && <div style={{ color: 'var(--text3)', marginBottom: '8px' }}>{hint}</div>}
          {own && (
            <CheckedInput kind="text" label="Release note" max={500} className="form-input" value={note} onChange={(e) => setNote(e.target.value)}
              placeholder={chosen === 'other' ? 'Describe the reason' : 'Note (optional), for your hospital only'} aria-label="Release note" disabled={busy} style={{ width: '100%', fontSize: '12px', marginBottom: '8px' }} />
          )}
          <div style={{ display: 'flex', gap: '7px', flexWrap: 'wrap' }}>
            <button className="btn btn-danger btn-sm" disabled={busy || !chosen || (chosen === 'other' && !note.trim())} onClick={submit}>{busy ? 'Releasing…' : 'Release organ'}</button>
            <button className="btn btn-ghost btn-sm" disabled={busy} onClick={() => setOpen(false)}>Keep this match</button>
          </div>
        </>
      )}
    </div>
  );
};

/** Has the patient been reached? Their answer, their number, and the call log. */
const PatientContact = ({ c, canWrite, onUpdated }) => {
  const p = c.patient_contact;
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  if (!p) return null;

  const own = Array.isArray(p.calls);
  const log = async (outcome) => {
    if (note.trim()) {
      const err = firstTextError([[note, 'Call note', { max: 500 }]]);
      if (err) { toast(err, 'error'); return; }
    }
    setBusy(true);
    try {
      const r = await logPatientCallViaAPI(c.id, outcome, note.trim());
      setNote('');
      toast(outcome === 'answered' ? 'Call recorded' : 'Call recorded. The patient has been asked to call back.', 'success');
      onUpdated(r.data);
    } catch (e) {
      toast(e.message, 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div style={{ border: '1px solid var(--border)', borderRadius: '6px', padding: '12px 14px', marginBottom: '14px', fontSize: '12.5px' }}>
      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '8px', flexWrap: 'wrap', marginBottom: '6px' }}>
        <div style={{ fontSize: '13px', fontWeight: 700 }}>Reaching the patient</div>
        <ContactBadge contact={p} />
      </div>
      <div style={{ color: 'var(--text2)', lineHeight: 1.6 }}>
        {p.response === 'ready' && <>The patient said they are ready, {at(p.responded_at)}.</>}
        {p.response === 'cannot_come' && (
          <>The patient said they cannot come, {at(p.responded_at)}.{p.reason && <> <strong>Reason:</strong> {p.reason}.</>}{p.note && <> “{p.note}”</>}</>
        )}
        {!p.response && !p.live && <>The patient did not answer on the website.</>}
        {!p.response && p.live && p.reached && <>The patient was reached by phone. They have not answered on the website.</>}
        {!p.response && p.live && !p.reached && (p.overdue
          ? <>No answer on the website after more than {p.reply_minutes} minutes.</>
          : <>The patient has been notified and has not answered yet.</>)}
        {!own && <div style={{ color: 'var(--text3)' }}>{c.recipient_hospital_name || 'The receiving hospital'} looks after this patient and makes the calls{p.call_count ? ` (${p.call_count} so far)` : ''}.</div>}
      </div>

      {own && p.live && (
        <div style={{ marginTop: '8px' }}>
          {p.phone
            ? <>Phone <a href={`tel:${p.phone.replace(/[^+\d]/g, '')}`} style={{ color: 'var(--primary)', fontWeight: 700 }}>{p.phone}</a>{p.ask_for && <> and ask for {p.ask_for}</>}.</>
            : <span style={{ color: '#c5371f' }}>No phone number on file for this patient.</span>}
        </div>
      )}

      {p.can_log_call && canWrite && (
        <div style={{ marginTop: '10px' }}>
          <CheckedInput kind="text" label="Call note" max={500} className="form-input" value={note} onChange={(e) => setNote(e.target.value)}
            placeholder="Call note (optional), for staff only" aria-label="Call note" disabled={busy} style={{ width: '100%', fontSize: '12px', marginBottom: '8px' }} />
          <div style={{ display: 'flex', gap: '7px', flexWrap: 'wrap' }}>
            <button className="btn btn-primary btn-sm" disabled={busy} onClick={() => log('answered')}>Called, answered</button>
            <button className="btn btn-outline btn-sm" disabled={busy} onClick={() => log('no_answer')}>Called, no answer</button>
          </div>
        </div>
      )}

      {p.release && canWrite && <ReleaseOrgan c={c} own={own} onUpdated={onUpdated} />}

      {own && p.calls.length > 0 && (
        <ul style={{ listStyle: 'none', margin: '10px 0 0', padding: 0 }}>
          {p.calls.map((k) => (
            <li key={k.id} style={{ borderTop: '1px solid var(--border)', padding: '6px 0', color: 'var(--text2)', overflowWrap: 'anywhere' }}>
              <strong style={{ color: k.outcome === 'answered' ? '#0a6e4d' : '#8a6100' }}>{k.outcome === 'answered' ? 'Answered' : 'No answer'}</strong>
              {' '}· {at(k.at)}{k.by && ` · ${k.by}`}{k.note && <div>{k.note}</div>}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
};

export default PatientContact;
