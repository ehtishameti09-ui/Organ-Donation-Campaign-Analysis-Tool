import { useCallback, useEffect, useState } from 'react';
import { getPatientReportsViaAPI, acknowledgePatientReportViaAPI } from '../utils/api';
import { toast } from '../utils/toast';
import { firstTextError } from '../utils/validation';
import { formatOrgan } from '../utils/organs';
import { CheckedArea } from './CheckedField';

/*
 * The hospital's view of what waiting patients report: being in hospital,
 * unwell, away, a change of medicines. Used on the hospital dashboard (inbox),
 * in a recipient's case, and as small flags in lists and allocation results.
 */

const REVIEWER_ROLES = ['hospital', 'admin', 'doctor'];
export const canAcknowledgeReports = (user) => REVIEWER_ROLES.includes(user?.role);

const KIND_LABELS = {
  admitted: 'In hospital',
  unwell: 'Unwell',
  away: 'Away',
  medicines: 'Medicines changed',
  other: 'Other update',
};

const KIND_ICONS = {
  admitted: <><rect x="4" y="2" width="16" height="20" rx="2" /><line x1="12" y1="6" x2="12" y2="12" /><line x1="9" y1="9" x2="15" y2="9" /></>,
  unwell: <><circle cx="12" cy="12" r="10" /><line x1="12" y1="8" x2="12" y2="12" /><line x1="12" y1="16" x2="12.01" y2="16" /></>,
  away: <><circle cx="6" cy="19" r="3" /><path d="M9 19h8.5a3.5 3.5 0 0 0 0-7h-11a3.5 3.5 0 0 1 0-7H15" /><circle cx="18" cy="5" r="3" /></>,
  medicines: <><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" /><polyline points="14 2 14 8 20 8" /></>,
  other: <><path d="M12 20h9" /><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4z" /></>,
};

const TONE = {
  danger: { fg: 'var(--danger)', bg: 'var(--danger-light)' },
  warning: { fg: 'var(--warning)', bg: 'var(--warning-light)' },
  info: { fg: 'var(--primary)', bg: 'var(--primary-light)' },
};

const KindIcon = ({ kind, tone = 'info', size = 34 }) => {
  const t = TONE[tone] || TONE.info;
  return (
    <span aria-hidden="true" style={{ width: size, height: size, borderRadius: '10px', background: t.bg, color: t.fg, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', flexShrink: 0 }}>
      <svg viewBox="0 0 24 24" width={size * 0.5} height={size * 0.5} fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
        {KIND_ICONS[kind] || KIND_ICONS.other}
      </svg>
    </span>
  );
};

const ago = (iso) => {
  if (!iso) return '';
  const mins = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 60000));
  if (mins < 1) return 'just now';
  if (mins < 60) return `${mins} min ago`;
  const h = Math.round(mins / 60);
  if (h < 24) return `${h} h ago`;
  const d = Math.round(h / 24);
  return d < 14 ? `${d} day${d === 1 ? '' : 's'} ago` : new Date(iso).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
};
const shortDate = (iso) => (iso ? new Date(iso).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }) : '');

/** Small chips: "Away 20 Dec – 5 Jan", "In hospital since 15 Dec", "2 new updates". */
export const AvailabilityFlags = ({ flags = [], unseen = 0, style }) => {
  if (!flags.length && !unseen) return null;
  return (
    <div style={{ display: 'flex', flexWrap: 'wrap', gap: '4px', marginTop: '4px', ...style }}>
      {flags.map((f) => {
        const t = TONE[f.tone] || TONE.warning;
        return (
          <span key={f.label} title="Reported by the patient"
            style={{ fontSize: '10.5px', fontWeight: 700, color: t.fg, background: t.bg, padding: '2px 7px', borderRadius: '999px', whiteSpace: 'nowrap' }}>
            {f.label}
          </span>
        );
      })}
      {unseen > 0 && (
        <span title="Updates from the patient not yet marked as seen"
          style={{ fontSize: '10.5px', fontWeight: 700, color: '#fff', background: 'var(--primary)', padding: '2px 7px', borderRadius: '999px', whiteSpace: 'nowrap' }}>
          {unseen} new update{unseen === 1 ? '' : 's'}
        </span>
      )}
    </div>
  );
};

const READINESS_KEYS = ['phone', 'bag', 'transport', 'medicines', 'stand_in'];

/** How reachable and prepared the patient says they are. */
export const ReadinessSummary = ({ recipient }) => {
  const ticks = recipient.readinessChecklist || {};
  const done = READINESS_KEYS.filter((k) => ticks[k]).length;
  const confirmed = recipient.contactConfirmedAt ? new Date(recipient.contactConfirmedAt) : null;
  const staleDays = confirmed ? Math.floor((Date.now() - confirmed.getTime()) / 86400000) : null;
  const phone = recipient.accountType === 'guardian' ? (recipient.guardianPhone || recipient.phone) : recipient.phone;
  const cell = (label, value, warn) => (
    <div style={{ background: 'var(--surface2)', borderRadius: 'var(--radius)', padding: '10px 12px' }}>
      <div style={{ fontSize: '10.5px', fontWeight: 700, color: 'var(--text3)', textTransform: 'uppercase', letterSpacing: '.3px' }}>{label}</div>
      <div style={{ fontSize: '13px', fontWeight: 600, color: warn ? 'var(--warning)' : 'var(--text1)', marginTop: '2px' }}>{value}</div>
    </div>
  );
  return (
    <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(140px, 1fr))', gap: '8px' }}>
      {cell('Ready for the call', `${done} of ${READINESS_KEYS.length} done`, done < 3)}
      {cell('Contact confirmed', confirmed ? `${shortDate(recipient.contactConfirmedAt)}${staleDays > 90 ? ' (over 90 days)' : ''}` : 'Never', !confirmed || staleDays > 90)}
      {cell('Phone', phone ? <a href={`tel:${phone.replace(/[^+\d]/g, '')}`} style={{ color: 'var(--primary)' }}>{phone}</a> : 'None on file', !phone)}
      {cell('Willing to travel', recipient.travelReady ? 'Yes' : 'Not stated')}
    </div>
  );
};

/** One report, with "Mark as seen" and an optional reply. */
const ReportRow = ({ report, first, showPatient, canAck, onAcknowledged }) => {
  const [replying, setReplying] = useState(false);
  const [reply, setReply] = useState('');
  const [busy, setBusy] = useState(false);
  const seen = !!report.acknowledgedAt;
  const tone = report.current ? report.tone : 'info';
  const p = report.patient || {};

  const acknowledge = async () => {
    if (reply.trim()) {
      const err = firstTextError([[reply, 'Reply', { min: 3 }]]);
      if (err) { toast(err, 'error'); return; }
    }
    setBusy(true);
    try {
      const res = await acknowledgePatientReportViaAPI(report.id, reply.trim());
      toast(res.message, 'success');
      setReplying(false);
      setReply('');
      onAcknowledged?.(res.report);
    } catch (e) {
      toast(e.message, 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <li style={{ display: 'flex', gap: '12px', padding: '14px 0', borderTop: first ? 'none' : '1px solid var(--border)' }}>
      <KindIcon kind={report.kind} tone={tone} />
      <div style={{ flex: 1, minWidth: 0 }}>
        <div style={{ display: 'flex', justifyContent: 'space-between', gap: '8px', flexWrap: 'wrap', alignItems: 'baseline' }}>
          <div style={{ fontSize: '13px', fontWeight: 700, color: 'var(--text1)' }}>
            {showPatient ? (p.name || 'Patient') : KIND_LABELS[report.kind]}
            {showPatient && (
              <span style={{ fontWeight: 400, color: 'var(--text3)' }}>
                {' '}· {KIND_LABELS[report.kind]}{p.organNeeded ? ` · waiting for ${formatOrgan(p.organNeeded).toLowerCase()}` : ''}
              </span>
            )}
          </div>
          <span style={{ fontSize: '11.5px', color: 'var(--text3)', whiteSpace: 'nowrap' }} title={new Date(report.reportedAt).toLocaleString()}>{ago(report.reportedAt)}</span>
        </div>
        {showPatient && p.guardian && <div style={{ fontSize: '11.5px', color: 'var(--text3)' }}>Guardian: {p.guardian}</div>}
        <div style={{ fontSize: '13px', color: 'var(--text2)', lineHeight: 1.55, marginTop: '3px', overflowWrap: 'anywhere' }}>{report.summary}</div>

        <div style={{ display: 'flex', flexWrap: 'wrap', gap: '6px', alignItems: 'center', marginTop: '8px' }}>
          {report.current && report.flag && <AvailabilityFlags flags={[{ label: report.flag, tone: report.tone }]} style={{ marginTop: 0 }} />}
          {report.resolvedAt && <span className="badge badge-gray" style={{ textTransform: 'none' }}>Patient says this is over · {shortDate(report.resolvedAt)}</span>}
          {seen
            ? <span className="badge badge-green" style={{ textTransform: 'none' }}>Seen · {shortDate(report.acknowledgedAt)}</span>
            : <span className="badge badge-blue" style={{ textTransform: 'none' }}>New</span>}
          {showPatient && p.phone && (
            <a href={`tel:${p.phone.replace(/[^+\d]/g, '')}`} className="btn btn-ghost btn-xs" style={{ textDecoration: 'none' }}>Call {p.phone}</a>
          )}
        </div>

        {seen && report.reply && (
          <div style={{ marginTop: '8px', fontSize: '12px', color: 'var(--text2)', background: 'var(--surface2)', borderLeft: '3px solid var(--accent)', padding: '7px 10px', borderRadius: '6px' }}>
            <strong style={{ color: 'var(--text1)' }}>Reply sent:</strong> {report.reply}
          </div>
        )}

        {!seen && canAck && (
          replying ? (
            <div style={{ marginTop: '10px' }}>
              <CheckedArea label="Reply" min={3} className="form-input" rows={2} value={reply} onChange={(e) => setReply(e.target.value)} maxLength={500}
                placeholder="Optional reply to the patient, e.g. “Thank you. We will call you on Monday.”"
                aria-label="Reply to the patient" style={{ height: 'auto', padding: '8px 10px', fontSize: '13px' }} />
              <div style={{ display: 'flex', gap: '8px', marginTop: '8px', flexWrap: 'wrap' }}>
                <button className="btn btn-primary btn-sm" onClick={acknowledge} disabled={busy}>
                  {busy ? 'Saving…' : reply.trim() ? 'Send reply and mark seen' : 'Mark as seen'}
                </button>
                <button className="btn btn-ghost btn-sm" onClick={() => { setReplying(false); setReply(''); }} disabled={busy}>Cancel</button>
              </div>
            </div>
          ) : (
            <div style={{ display: 'flex', gap: '8px', marginTop: '10px', flexWrap: 'wrap' }}>
              <button className="btn btn-primary btn-xs" onClick={acknowledge} disabled={busy}>Mark as seen</button>
              <button className="btn btn-outline btn-xs" onClick={() => setReplying(true)} disabled={busy}>Reply…</button>
            </div>
          )
        )}
      </div>
    </li>
  );
};

/**
 * A list of reports. Without `patientId` it is the hospital's inbox of
 * unseen updates; with it, one patient's full history.
 */
export const PatientUpdatesPanel = ({ user, patientId, onChanged, embedded = false, pollMs = 60000 }) => {
  const inbox = !patientId;
  const [reports, setReports] = useState(null);
  const [unseen, setUnseen] = useState(0);
  const [failed, setFailed] = useState(false);
  const canAck = canAcknowledgeReports(user);

  const load = useCallback(() => getPatientReportsViaAPI(inbox ? { status: 'unseen' } : { patientId })
    .then((d) => { setReports(d.data || []); setUnseen(d.unseen || 0); setFailed(false); })
    .catch(() => setFailed(true)), [inbox, patientId]);

  useEffect(() => {
    load();
    if (!inbox) return undefined;
    const id = setInterval(load, pollMs);
    window.addEventListener('focus', load);
    return () => { clearInterval(id); window.removeEventListener('focus', load); };
  }, [load, inbox, pollMs]);

  const acknowledged = (updated) => {
    setReports((list) => (inbox ? list.filter((r) => r.id !== updated.id) : list.map((r) => (r.id === updated.id ? updated : r))));
    setUnseen((n) => Math.max(0, n - 1));
    onChanged?.();
  };

  const body = (
    <>
      {failed && <p style={{ fontSize: '13px', color: 'var(--text3)' }}>Updates could not be loaded. They will retry shortly.</p>}
      {!failed && reports === null && <p style={{ fontSize: '13px', color: 'var(--text3)' }}>Loading…</p>}
      {reports && reports.length === 0 && (
        <p style={{ fontSize: '13px', color: 'var(--text3)', margin: '4px 0' }}>
          {inbox ? 'No new updates. When a waiting patient reports being in hospital, unwell or away, it appears here.' : 'This patient has not sent any updates.'}
        </p>
      )}
      {reports && reports.length > 0 && (
        <ul style={{ listStyle: 'none', margin: 0, padding: 0 }}>
          {reports.map((r, i) => <ReportRow key={r.id} report={r} first={i === 0} showPatient={inbox} canAck={canAck} onAcknowledged={acknowledged} />)}
        </ul>
      )}
    </>
  );

  if (embedded) return body;

  return (
    <div className="card" style={{ marginBottom: '20px' }}>
      <div className="card-header" style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', gap: '12px', flexWrap: 'wrap' }}>
        <div>
          <div className="card-title" style={{ display: 'flex', alignItems: 'center', gap: '8px' }}>
            Patient updates
            {unseen > 0 && <span className="badge badge-blue" style={{ textTransform: 'none' }}>{unseen} new</span>}
          </div>
          <div className="card-sub">What waiting patients have told you about their health or whereabouts</div>
        </div>
      </div>
      {body}
    </div>
  );
};
