import { useEffect, useState } from 'react';
import { getUserAppeals, submitAppeal, validateName, validatePhone } from '../utils/auth';
import {
  getMyCaseTimelineViaAPI, updateMyDonorDecisionViaAPI, withdrawMyDonorRegistrationViaAPI,
  rejoinDonorRegisterViaAPI, confirmMyContactDetailsViaAPI, updateMyNextOfKinViaAPI,
  updateMyReadinessViaAPI, reportMyCaseChangeViaAPI, uploadDocumentsViaAPI,
  getMyReportsViaAPI, resolveMyReportViaAPI,
} from '../utils/api';
import { toast } from '../utils/toast';
import { firstTextError, today } from '../utils/validation';
import { generateRegistrationPDF, generateDonorCardPDF } from '../utils/pdfReport';
import { ORGANS, formatOrgan } from '../utils/organs';
import { CheckedInput, CheckedArea } from './CheckedField';
import MatchStatus, { matchIsLive, matchReportRows } from './MatchStatus';

/*
 * The dashboard a donor or a recipient sees: one clear next step, where they
 * are in the process, their decision or case, their hospital, and a history
 * of what has happened. Clinical scores (urgency, comorbidity, survival
 * estimate) are for the care team and are not shown to the patient.
 */

// Same keys the registration wizard uploads under.
const DONOR_DOCS = [
  { key: 'cnic_front', label: 'CNIC, front', required: true },
  { key: 'cnic_back', label: 'CNIC, back', required: true },
  { key: 'medicalCertificate', label: 'Medical fitness certificate' },
  { key: 'bloodTypeReport', label: 'Blood group report' },
  { key: 'consentWitness', label: 'Witness-signed consent' },
];
const RECIPIENT_DOCS = [
  { key: 'cnic_front', label: 'CNIC, front', required: true },
  { key: 'cnic_back', label: 'CNIC, back', required: true },
  { key: 'medicalReport', label: 'Medical diagnosis report' },
  { key: 'labReports', label: 'Recent lab reports' },
  { key: 'doctorReferral', label: 'Doctor referral letter' },
  { key: 'insuranceProof', label: 'Treatment coverage' },
];

// A living person can give these; everything else is donated after death.
const LIVING_DONATABLE = ['kidney', 'liver', 'bone marrow'];
const DONATION_TYPES = {
  deceased: 'After my death',
  living: 'As a living donor',
  both: 'Living, and after my death',
};

const RECONFIRM_AFTER_DAYS = 90;

// Must match MyCaseController::KIN_RELATIONSHIPS.
const KIN_RELATIONSHIPS = ['Spouse', 'Parent', 'Son or daughter', 'Brother or sister', 'Other relative', 'Friend'];

const UPLOAD_TYPES = '.jpg,.jpeg,.png,.webp,.pdf';
const UPLOAD_MAX_MB = 10;

// ---- small helpers ----------------------------------------------------------

const PATHS = {
  check: <polyline points="20 6 9 17 4 12" />,
  x: <><line x1="18" y1="6" x2="6" y2="18" /><line x1="6" y1="6" x2="18" y2="18" /></>,
  clock: <><circle cx="12" cy="12" r="10" /><polyline points="12 6 12 12 16 14" /></>,
  alert: <><circle cx="12" cy="12" r="10" /><line x1="12" y1="8" x2="12" y2="12" /><line x1="12" y1="16" x2="12.01" y2="16" /></>,
  heart: <path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z" />,
  building: <><rect x="4" y="2" width="16" height="20" rx="2" /><line x1="9" y1="22" x2="9" y2="18" /><line x1="15" y1="22" x2="15" y2="18" /><line x1="12" y1="6" x2="12" y2="12" /><line x1="9" y1="9" x2="15" y2="9" /></>,
  phone: <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.91.34 1.85.57 2.81.7A2 2 0 0 1 22 16.92z" />,
  mail: <><rect x="2" y="4" width="20" height="16" rx="2" /><polyline points="22 6 12 13 2 6" /></>,
  pin: <><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z" /><circle cx="12" cy="10" r="3" /></>,
  download: <><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" /><polyline points="7 10 12 15 17 10" /><line x1="12" y1="15" x2="12" y2="3" /></>,
  file: <><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" /><polyline points="14 2 14 8 20 8" /></>,
  users: <><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2" /><circle cx="9" cy="7" r="4" /><path d="M23 21v-2a4 4 0 0 0-3-3.87" /><path d="M16 3.13a4 4 0 0 1 0 7.75" /></>,
  info: <><circle cx="12" cy="12" r="10" /><line x1="12" y1="16" x2="12" y2="12" /><line x1="12" y1="8" x2="12.01" y2="8" /></>,
  list: <><line x1="8" y1="6" x2="21" y2="6" /><line x1="8" y1="12" x2="21" y2="12" /><line x1="8" y1="18" x2="21" y2="18" /><line x1="3" y1="6" x2="3.01" y2="6" /><line x1="3" y1="12" x2="3.01" y2="12" /><line x1="3" y1="18" x2="3.01" y2="18" /></>,
  card: <><rect x="2" y="5" width="20" height="14" rx="2" /><line x1="2" y1="10" x2="22" y2="10" /></>,
  edit: <><path d="M12 20h9" /><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4z" /></>,
  bag: <><path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z" /><line x1="3" y1="6" x2="21" y2="6" /><path d="M16 10a4 4 0 0 1-8 0" /></>,
  upload: <><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" /><polyline points="17 8 12 3 7 8" /><line x1="12" y1="3" x2="12" y2="15" /></>,
  share: <><circle cx="18" cy="5" r="3" /><circle cx="6" cy="12" r="3" /><circle cx="18" cy="19" r="3" /><line x1="8.59" y1="13.51" x2="15.42" y2="17.49" /><line x1="15.41" y1="6.51" x2="8.59" y2="10.49" /></>,
  copy: <><rect x="9" y="9" width="13" height="13" rx="2" /><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1" /></>,
  help: <><circle cx="12" cy="12" r="10" /><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3" /><line x1="12" y1="17" x2="12.01" y2="17" /></>,
  bell: <><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9" /><path d="M13.73 21a2 2 0 0 1-3.46 0" /></>,
  route: <><circle cx="6" cy="19" r="3" /><path d="M9 19h8.5a3.5 3.5 0 0 0 0-7h-11a3.5 3.5 0 0 1 0-7H15" /><circle cx="18" cy="5" r="3" /></>,
};

const Icon = ({ name, size = 18, color = 'currentColor', style }) => (
  <svg viewBox="0 0 24 24" width={size} height={size} fill="none" stroke={color} strokeWidth="2"
    strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" style={{ flexShrink: 0, ...style }}>
    {PATHS[name]}
  </svg>
);

const TONES = {
  primary: { fg: 'var(--primary)', bg: 'var(--primary-light)' },
  success: { fg: 'var(--accent)', bg: 'var(--accent-light)' },
  warning: { fg: 'var(--warning)', bg: 'var(--warning-light)' },
  danger: { fg: 'var(--danger)', bg: 'var(--danger-light)' },
  neutral: { fg: 'var(--text2)', bg: 'var(--surface3)' },
};

const fmtDate = (iso, opts = { day: 'numeric', month: 'long', year: 'numeric' }) =>
  iso ? new Date(iso).toLocaleDateString('en-GB', opts) : null;

const daysSince = (iso) => (iso ? Math.max(0, Math.floor((Date.now() - new Date(iso).getTime()) / 86400000)) : null);

/** Where the person is: start | review | info | approved | rejected | withdrawn. */
const stageOf = (user) => {
  if (user.status === 'rejected') return 'rejected';
  if (user.status === 'info_requested') return 'info';
  if (user.status === 'submitted') return 'review';
  if (user.status === 'approved') return user.role === 'donor' && user.withdrawnAt ? 'withdrawn' : 'approved';
  return 'start';
};

const Section = ({ title, sub, icon, action, children, style }) => (
  <div className="card" style={{ marginBottom: '20px', ...style }}>
    <div className="card-header" style={{ display: 'flex', alignItems: 'flex-start', justifyContent: 'space-between', gap: '12px', flexWrap: 'wrap' }}>
      <div style={{ display: 'flex', gap: '10px', alignItems: 'flex-start' }}>
        {icon && <Icon name={icon} size={18} color="var(--primary)" style={{ marginTop: '2px' }} />}
        <div>
          <div className="card-title">{title}</div>
          {sub && <div className="card-sub">{sub}</div>}
        </div>
      </div>
      {action}
    </div>
    {children}
  </div>
);

const Field = ({ label, children }) => (
  <div style={{ background: 'var(--surface2)', padding: '12px 14px', borderRadius: 'var(--radius)' }}>
    <div style={{ fontSize: '11px', color: 'var(--text3)', marginBottom: '4px', textTransform: 'uppercase', fontWeight: 700, letterSpacing: '.3px' }}>{label}</div>
    <div style={{ fontSize: '13px', fontWeight: 600, color: 'var(--text1)', lineHeight: 1.5 }}>{children || '—'}</div>
  </div>
);

const Modal = ({ title, onClose, children, footer }) => (
  <div className="modal-overlay show" onClick={onClose} role="dialog" aria-modal="true" aria-label={title}>
    <div className="modal" style={{ maxWidth: '540px' }} onClick={(e) => e.stopPropagation()}>
      <div className="modal-header">
        <h3>{title}</h3>
        <button className="modal-close" onClick={onClose} aria-label="Close">×</button>
      </div>
      <div className="modal-body">{children}</div>
      {footer && <div className="modal-footer">{footer}</div>}
    </div>
  </div>
);

// ---- shared pieces ----------------------------------------------------------

/** The one thing to know or do now. */
const NextStep = ({ tone = 'primary', icon, eyebrow, title, children, actions }) => {
  const t = TONES[tone];
  return (
    <div className="card" style={{ marginBottom: '20px', padding: '22px 24px', borderLeft: `4px solid ${t.fg}` }}>
      <div style={{ display: 'flex', gap: '16px', alignItems: 'flex-start', flexWrap: 'wrap' }}>
        <div style={{ width: '44px', height: '44px', borderRadius: '12px', background: t.bg, display: 'flex', alignItems: 'center', justifyContent: 'center', flexShrink: 0 }}>
          <Icon name={icon} size={22} color={t.fg} />
        </div>
        <div style={{ flex: '1 1 260px', minWidth: 0 }}>
          {eyebrow && <div style={{ fontSize: '11px', fontWeight: 700, textTransform: 'uppercase', letterSpacing: '.5px', color: t.fg, marginBottom: '2px' }}>{eyebrow}</div>}
          <h3 style={{ margin: 0, fontSize: '17px', color: 'var(--text1)' }}>{title}</h3>
          <div style={{ fontSize: '13px', color: 'var(--text2)', lineHeight: 1.6, marginTop: '4px' }}>{children}</div>
          {actions && <div style={{ display: 'flex', gap: '10px', flexWrap: 'wrap', marginTop: '14px' }}>{actions}</div>}
        </div>
      </div>
    </div>
  );
};

/** Progress through registration: done, current, needs action, or stopped. */
const Journey = ({ steps, stage, dates, onReport }) => {
  const current = { start: 1, review: 2, info: 2, rejected: 2, approved: 4, withdrawn: 4 }[stage];
  const stateOf = (i) => {
    if (stage === 'withdrawn' && i === 3) return 'stopped';
    if (i < current) return 'done';
    if (i === current) return stage === 'info' ? 'action' : stage === 'rejected' ? 'stopped' : 'current';
    return 'todo';
  };
  const look = {
    done: { bg: 'var(--accent)', fg: '#fff', label: 'var(--text1)' },
    current: { bg: 'var(--primary)', fg: '#fff', label: 'var(--primary)' },
    action: { bg: 'var(--warning)', fg: '#fff', label: 'var(--warning)' },
    stopped: { bg: 'var(--danger)', fg: '#fff', label: 'var(--danger)' },
    todo: { bg: 'var(--surface3)', fg: 'var(--text3)', label: 'var(--text3)' },
  };
  const notes = {
    action: 'Action needed', current: 'In progress',
    stopped: stage === 'withdrawn' ? 'Withdrawn' : 'Not approved',
  };
  return (
    <Section title="Your progress" icon="route"
      action={onReport && (
        <button className="btn btn-ghost btn-sm" onClick={onReport} style={{ display: 'inline-flex', alignItems: 'center', gap: '6px' }}>
          <Icon name="download" size={14} /> Registration report
        </button>
      )}>
      <ol style={{ listStyle: 'none', display: 'flex', margin: 0, padding: '8px 0 4px' }}>
        {steps.map((label, i) => {
          const s = stateOf(i);
          return (
            <li key={label} style={{ flex: 1, position: 'relative', textAlign: 'center', minWidth: 0 }}>
              {i > 0 && (
                <span aria-hidden="true" style={{ position: 'absolute', top: '15px', right: '50%', width: '100%', height: '2px', background: i <= current && stateOf(i - 1) === 'done' ? 'var(--accent)' : 'var(--border)' }} />
              )}
              <span style={{ position: 'relative', zIndex: 1, width: '32px', height: '32px', borderRadius: '50%', margin: '0 auto 8px', display: 'flex', alignItems: 'center', justifyContent: 'center', background: look[s].bg, color: look[s].fg, fontSize: '13px', fontWeight: 700 }}>
                {s === 'done' ? <Icon name="check" size={16} /> : s === 'stopped' ? <Icon name="x" size={16} /> : s === 'action' ? <Icon name="alert" size={16} /> : i + 1}
              </span>
              <div style={{ fontSize: '12px', fontWeight: 600, color: look[s].label, padding: '0 4px', lineHeight: 1.35 }}>{label}</div>
              <div style={{ fontSize: '11px', color: 'var(--text3)', marginTop: '2px' }}>{notes[s] || (s === 'done' && dates[i]) || ' '}</div>
            </li>
          );
        })}
      </ol>
    </Section>
  );
};

const HospitalCard = ({ hospital, title = 'Your hospital' }) => {
  if (!hospital?.name) return null;
  const row = (icon, content) => content && (
    <div style={{ display: 'flex', gap: '10px', alignItems: 'flex-start', fontSize: '13px', color: 'var(--text2)', padding: '6px 0' }}>
      <Icon name={icon} size={16} color="var(--text3)" style={{ marginTop: '2px' }} />
      <span style={{ minWidth: 0, overflowWrap: 'anywhere' }}>{content}</span>
    </div>
  );
  return (
    <Section title={title} sub="Your case is handled by this transplant centre" icon="building" style={{ height: 'calc(100% - 20px)' }}>
      <div style={{ fontSize: '15px', fontWeight: 700, color: 'var(--text1)', marginBottom: '6px' }}>{hospital.name}</div>
      {row('pin', hospital.address && hospital.city && !hospital.address.includes(hospital.city)
        ? `${hospital.address}, ${hospital.city}` : (hospital.address || hospital.city))}
      {row('phone', hospital.phone && <a href={`tel:${hospital.phone.replace(/[^+\d]/g, '')}`} style={{ color: 'var(--primary)' }}>{hospital.phone}</a>)}
      {row('mail', hospital.email && <a href={`mailto:${hospital.email}`} style={{ color: 'var(--primary)' }}>{hospital.email}</a>)}
    </Section>
  );
};

/** One document type's state: missing, with the hospital, accepted, or sent back. */
const docState = (files) => {
  if (!files.length) return { key: 'missing' };
  const rejected = files.find((f) => f.status === 'rejected');
  if (rejected) return { key: 'rejected', notes: rejected.reviewNotes };
  if (files.every((f) => f.status === 'approved')) return { key: 'approved' };
  return { key: 'pending' };
};

const DOC_BADGES = {
  approved: ['badge-green', 'Accepted'],
  pending: ['badge-blue', 'With your hospital'],
  rejected: ['badge-red', 'Needs replacing'],
};

const DocumentChecklist = ({ user, docs, guardian, onChanged }) => {
  const [busyKey, setBusyKey] = useState(null);
  const byType = (user.uploadedDocuments || []).reduce((m, d) => ({ ...m, [d.documentType]: [...(m[d.documentType] || []), d] }), {});
  const states = Object.fromEntries(docs.map((d) => [d.key, docState(byType[d.key] || [])]));
  const missingRequired = docs.filter((d) => d.required && states[d.key].key === 'missing').length;
  const toReplace = docs.filter((d) => states[d.key].key === 'rejected').length;

  const upload = async (doc, file) => {
    if (!file) return;
    if (file.size > UPLOAD_MAX_MB * 1024 * 1024) {
      toast(`That file is larger than ${UPLOAD_MAX_MB} MB. Please choose a smaller file or a photo.`, 'error');
      return;
    }
    setBusyKey(doc.key);
    try {
      await uploadDocumentsViaAPI([file], doc.key);
      toast(`${doc.label} uploaded. Your hospital will check it.`, 'success');
      onChanged();
    } catch (e) {
      toast(e.message || 'The upload failed. Please try again.', 'error');
    } finally {
      setBusyKey(null);
    }
  };

  const sub = toReplace
    ? `${toReplace} document${toReplace === 1 ? '' : 's'} sent back by your hospital`
    : missingRequired ? `${missingRequired} required document${missingRequired === 1 ? '' : 's'} still needed` : 'All required documents received';

  return (
    <Section title="Documents" icon="file" sub={sub}>
      {docs.map((d) => {
        const st = states[d.key];
        const label = guardian && d.key.startsWith('cnic') ? d.label.replace('CNIC', "Parent or guardian's CNIC") : d.label;
        const inputId = `upload-${d.key}`;
        const [cls, text] = DOC_BADGES[st.key] || (d.required ? ['badge-red', 'Needed'] : ['badge-gray', 'Not added']);
        return (
          <div key={d.key} style={{ padding: '11px 0', borderBottom: '1px solid var(--border)' }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '10px', flexWrap: 'wrap' }}>
              <span style={{ fontSize: '13px', color: 'var(--text1)', flex: '1 1 160px' }}>
                {label}{!d.required && <span style={{ color: 'var(--text3)' }}> (optional)</span>}
              </span>
              <span style={{ display: 'flex', alignItems: 'center', gap: '8px' }}>
                <span className={`badge ${cls}`}>{text}</span>
                {st.key !== 'approved' && (
                  <>
                    <input id={inputId} type="file" accept={UPLOAD_TYPES} style={{ display: 'none' }}
                      onChange={(e) => { upload({ ...d, label }, e.target.files?.[0]); e.target.value = ''; }} />
                    <label htmlFor={inputId} className="btn btn-outline btn-xs"
                      style={{ display: 'inline-flex', alignItems: 'center', gap: '4px', cursor: busyKey ? 'wait' : 'pointer', opacity: busyKey && busyKey !== d.key ? 0.5 : 1, pointerEvents: busyKey ? 'none' : 'auto' }}>
                      <Icon name="upload" size={12} />
                      {busyKey === d.key ? 'Uploading…' : st.key === 'missing' ? 'Upload' : 'Replace'}
                    </label>
                  </>
                )}
              </span>
            </div>
            {st.key === 'rejected' && (
              <div style={{ marginTop: '6px', fontSize: '12px', color: 'var(--danger)', lineHeight: 1.5 }}>
                {st.notes ? `Reason: ${st.notes}` : 'Your hospital could not accept this file. Please upload a clearer copy.'}
              </div>
            )}
          </div>
        );
      })}
      <p style={{ fontSize: '12px', color: 'var(--text3)', margin: '10px 0 0' }}>
        Photos or PDF files up to {UPLOAD_MAX_MB} MB. A new file replaces the old one.
      </p>
    </Section>
  );
};

/** Plain answers to what people in this position ask most. */
const Questions = ({ items }) => (
  <Section title="Questions people ask" icon="help">
    {items.map(([q, a]) => (
      <details key={q} style={{ borderBottom: '1px solid var(--border)', padding: '10px 0' }}>
        <summary style={{ cursor: 'pointer', fontSize: '13px', fontWeight: 600, color: 'var(--text1)', listStylePosition: 'outside' }}>{q}</summary>
        <p style={{ fontSize: '13px', color: 'var(--text2)', lineHeight: 1.65, margin: '8px 0 2px' }}>{a}</p>
      </details>
    ))}
  </Section>
);

const DONOR_QUESTIONS = [
  ['Does registering change the care I get in hospital?',
    'No. Doctors treating you work only to save your life. Donation is considered only after death has been confirmed, by doctors who are not part of the transplant team.'],
  ['Can I change my mind?',
    'Yes, at any time, from this page. You can change what you donate, or withdraw completely. Your hospital is told straight away, and you can rejoin later without a new review.'],
  ['Why does my family need to know?',
    'At the time of donation, doctors speak to your family before anything goes ahead. Families who already know their loved one\'s wishes find the decision much easier, and are far more likely to honour it.'],
  ['Is anyone paid for an organ?',
    'No. Buying or selling human organs is a crime in Pakistan under the Transplantation of Human Organs and Tissues Act 2010. Donation is always a gift.'],
  ['I have questions about my faith.',
    'Many people do. It often helps to speak with a religious scholar you trust, and to talk it through with your family together.'],
  ['Who can see my decision?',
    'Your hospital\'s transplant team and the system\'s administrators. The public portal shows only totals, and hides any group of fewer than 10 people.'],
];

const RECIPIENT_QUESTIONS = [
  ['How long will I wait?',
    'No one can promise a date. It depends on your blood group, how closely an organ matches you, how urgent your need is, and how many organs are donated. Your waiting time keeps counting for as long as you are on the list.'],
  ['What happens when I get the call?',
    'Your hospital tells you when to come and whether to stop eating and drinking. Come straight away and bring your bag. Sometimes further tests show the organ is not suitable and you go home. That is normal, and you stay on the list.'],
  ['Can anyone move me up the list?',
    'No. No one can pay or ask to move up. Every offer follows the same rules, and every decision is recorded and checked. Keeping well and keeping your hospital informed helps you be ready when an offer comes.'],
  ['What if I am unwell, in hospital, or away?',
    'Use "Tell your hospital about a change" on this page. Telling them early means they can plan around it, and you do not miss a call.'],
  ['Will I know who the donor was?',
    'No. The identities of donors and recipients are kept from each other. Neither side can see the other in this system.'],
  ['Who can see my information?',
    'Your hospital\'s transplant team and the system\'s administrators. The public portal shows only totals, and hides any group of fewer than 10 people.'],
];

const TIMELINE_TONES = { done: 'var(--accent)', action: 'var(--warning)', negative: 'var(--danger)', info: 'var(--primary)' };

/** The case history, reloaded whenever `refreshKey` changes. */
const useTimeline = (refreshKey) => {
  const [events, setEvents] = useState(null);
  const [match, setMatch] = useState(null);
  const [failed, setFailed] = useState(false);
  useEffect(() => {
    let live = true;
    const load = () => getMyCaseTimelineViaAPI()
      .then((d) => { if (live) { setEvents(d.events || []); setMatch(d.match || null); setFailed(false); } })
      .catch(() => { if (live) setFailed(true); });
    load();
    // A page left open must not keep saying "waiting" after a match is approved.
    const onShow = () => { if (document.visibilityState === 'visible') load(); };
    document.addEventListener('visibilitychange', onShow);
    return () => { live = false; document.removeEventListener('visibilitychange', onShow); };
  }, [refreshKey]);
  return { events, match, failed };
};

/** What the hospital last asked for. Request-info notes live only in the history. */
const latestRequest = (events) => (events || []).find((e) => e.tone === 'action' && e.detail)?.detail;

const InfoNote = ({ notes, hospitalName }) => (notes
  ? <span><strong>Note from {hospitalName}:</strong> {notes}</span>
  : 'Open your registration to see what is missing, or check your notifications.');

const CaseTimeline = ({ events, failed }) => {
  const [showAll, setShowAll] = useState(false);

  const shown = events ? (showAll ? events : events.slice(0, 6)) : [];
  return (
    <Section title="Case history" sub="Everything that has happened on your case, newest first" icon="list">
      {failed && <p style={{ fontSize: '13px', color: 'var(--text3)' }}>Your case history could not be loaded. Please refresh the page.</p>}
      {!failed && events === null && <p style={{ fontSize: '13px', color: 'var(--text3)' }}>Loading…</p>}
      {events && events.length === 0 && <p style={{ fontSize: '13px', color: 'var(--text3)' }}>Nothing has happened on your case yet.</p>}
      <ol style={{ listStyle: 'none', margin: 0, padding: 0 }}>
        {shown.map((e, i) => (
          <li key={`${e.at}-${i}`} style={{ display: 'flex', gap: '14px', position: 'relative', paddingBottom: i === shown.length - 1 ? 0 : '16px' }}>
            {i < shown.length - 1 && <span aria-hidden="true" style={{ position: 'absolute', left: '5px', top: '14px', bottom: 0, width: '2px', background: 'var(--border)' }} />}
            <span aria-hidden="true" style={{ width: '12px', height: '12px', borderRadius: '50%', background: TIMELINE_TONES[e.tone] || 'var(--text3)', marginTop: '4px', flexShrink: 0, boxShadow: '0 0 0 3px var(--surface)' }} />
            <div style={{ minWidth: 0 }}>
              <div style={{ fontSize: '13px', fontWeight: 600, color: 'var(--text1)' }}>{e.title}</div>
              <div style={{ fontSize: '12px', color: 'var(--text3)' }}>{fmtDate(e.at, { day: 'numeric', month: 'short', year: 'numeric' })}</div>
              {e.detail && (
                <div style={{ marginTop: '6px', padding: '8px 12px', background: 'var(--surface2)', borderRadius: '8px', fontSize: '12px', color: 'var(--text2)', borderLeft: `3px solid ${TIMELINE_TONES[e.tone] || 'var(--border2)'}` }}>
                  {e.detail}
                </div>
              )}
            </div>
          </li>
        ))}
      </ol>
      {events && events.length > 6 && (
        <button className="btn btn-ghost btn-sm" style={{ marginTop: '12px' }} onClick={() => setShowAll((v) => !v)}>
          {showAll ? 'Show fewer' : `Show all ${events.length}`}
        </button>
      )}
    </Section>
  );
};

/** Rejected case: the hospital's reason, and an appeal within 7 days. */
const RejectedWithAppeal = ({ user, onNavigate }) => {
  const [showForm, setShowForm] = useState(false);
  const [text, setText] = useState('');
  const [sending, setSending] = useState(false);
  const [appeals, setAppeals] = useState([]);

  useEffect(() => { getUserAppeals(user.id).then(setAppeals).catch(() => {}); }, [user.id]);

  const caseAppeals = appeals.filter((a) => (a.original_action || a.originalAction) === 'case_rejection');
  const pending = caseAppeals.find((a) => a.status === 'pending');
  const denied = caseAppeals.find((a) => a.status === 'denied');
  const decided = user.hospitalReviewDate ? new Date(user.hospitalReviewDate) : new Date();
  const daysLeft = Math.max(0, Math.ceil((decided.getTime() + 7 * 86400000 - Date.now()) / 86400000));

  const send = async () => {
    const err = firstTextError([[text, 'Appeal explanation', { min: 20 }]]);
    if (err) { toast(err, 'error'); return; }
    setSending(true);
    try {
      await submitAppeal(user.id, text, {}, 'case_rejection');
      toast('Appeal sent. A different reviewer will look at your case.', 'success');
      setShowForm(false);
      setText('');
      setAppeals(await getUserAppeals(user.id));
    } catch (e) {
      toast(e.message || 'Your appeal could not be sent.', 'error');
    } finally {
      setSending(false);
    }
  };

  return (
    <>
      <NextStep tone="danger" icon="x" eyebrow="Decision" title="Your registration was not approved"
        actions={!denied && !pending && daysLeft > 0 && (
          <>
            <button className="btn btn-danger" onClick={() => setShowForm(true)}>Appeal this decision</button>
            <button className="btn btn-outline" onClick={() => onNavigate?.('complete-registration')}>Correct and resubmit</button>
          </>
        )}>
        <p style={{ margin: 0 }}>{user.hospitalReviewNotes || 'The hospital did not give a reason.'}</p>
        <p style={{ margin: '8px 0 0', fontWeight: 600, color: denied ? 'var(--danger)' : pending ? 'var(--warning)' : 'var(--text2)' }}>
          {denied ? 'Your appeal was reviewed and the decision stands.'
            : pending ? 'Your appeal is with a different reviewer. You will be notified of the outcome.'
              : daysLeft > 0 ? `You can appeal for ${daysLeft} more day${daysLeft === 1 ? '' : 's'}.`
                : 'The 7-day appeal period has ended.'}
        </p>
      </NextStep>
      {showForm && (
        <Modal title="Appeal the decision" onClose={() => setShowForm(false)}
          footer={<>
            <button className="btn btn-ghost" onClick={() => setShowForm(false)}>Cancel</button>
            <button className="btn btn-danger" onClick={send} disabled={sending}>{sending ? 'Sending…' : 'Send appeal'}</button>
          </>}>
          <p style={{ fontSize: '13px', color: 'var(--text2)', marginBottom: '14px' }}>
            A different reviewer, not the person who made the decision, will look at your case again.
          </p>
          <div style={{ padding: '10px 12px', background: 'var(--danger-light)', borderRadius: 'var(--radius)', fontSize: '12px', marginBottom: '14px' }}>
            <strong>Reason given:</strong> {user.hospitalReviewNotes || 'Not specified'}
          </div>
          <div className="form-group">
            <label className="form-label" htmlFor="appeal-text">Why should the decision change?</label>
            <CheckedArea label="Appeal explanation" min={20} max={5000} id="appeal-text" className="form-input" rows={5} value={text} onChange={(e) => setText(e.target.value)}
              placeholder="Explain what was missing or wrong, and anything new your hospital should know." style={{ height: 'auto', padding: '10px 12px' }} />
          </div>
        </Modal>
      )}
    </>
  );
};

// ---- donor ------------------------------------------------------------------

const ChangeDecisionModal = ({ user, onClose, onSaved }) => {
  const [organs, setOrgans] = useState((user.pledgedOrgans || []).map((o) => String(o).toLowerCase()));
  const [type, setType] = useState(user.donationType || 'deceased');
  const [saving, setSaving] = useState(false);

  const notLiving = type === 'living' ? organs.filter((o) => !LIVING_DONATABLE.includes(o)) : [];
  const toggle = (o) => setOrgans((cur) => (cur.includes(o) ? cur.filter((x) => x !== o) : [...cur, o]));

  const save = async () => {
    setSaving(true);
    try {
      const res = await updateMyDonorDecisionViaAPI({ pledged_organs: organs, donation_type: type });
      toast(res.changed ? res.message : 'Nothing changed.', res.changed ? 'success' : 'info');
      onSaved();
    } catch (e) {
      toast(e.message, 'error');
      setSaving(false);
    }
  };

  return (
    <Modal title="Change my decision" onClose={onClose}
      footer={<>
        <button className="btn btn-ghost" onClick={onClose}>Cancel</button>
        <button className="btn btn-primary" onClick={save} disabled={saving || organs.length === 0 || notLiving.length > 0}>
          {saving ? 'Saving…' : 'Save my decision'}
        </button>
      </>}>
      <div className="form-group">
        <label className="form-label" htmlFor="donation-type">How do you want to donate?</label>
        <select id="donation-type" className="form-select" value={type} onChange={(e) => setType(e.target.value)}>
          {Object.entries(DONATION_TYPES).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
        </select>
      </div>
      <div className="form-group">
        <span className="form-label">What do you want to donate?</span>
        <div style={{ display: 'flex', flexWrap: 'wrap', gap: '8px', marginTop: '6px' }}>
          {ORGANS.map((label) => {
            const o = label.toLowerCase();
            const on = organs.includes(o);
            return (
              <button key={o} type="button" onClick={() => toggle(o)} aria-pressed={on}
                style={{ padding: '6px 14px', borderRadius: '999px', border: `1.5px solid ${on ? 'var(--primary)' : 'var(--border)'}`, background: on ? 'var(--primary)' : 'var(--surface)', color: on ? '#fff' : 'var(--text2)', fontSize: '12px', fontWeight: 600, cursor: 'pointer', display: 'inline-flex', alignItems: 'center', gap: '4px' }}>
                {on && <Icon name="check" size={12} />}{label}
              </button>
            );
          })}
        </div>
      </div>
      {type !== 'deceased' && (
        <p style={{ fontSize: '12px', color: notLiving.length ? 'var(--danger)' : 'var(--text3)', margin: 0 }}>
          {notLiving.length
            ? `${notLiving.map(formatOrgan).join(', ')} can only be donated after death. Choose "Living, and after my death", or remove ${notLiving.length === 1 ? 'it' : 'them'}.`
            : 'A living donor can give a kidney, part of the liver, or bone marrow. Your hospital will contact you before anything happens.'}
        </p>
      )}
      {organs.length === 0 && <p style={{ fontSize: '12px', color: 'var(--danger)', margin: '8px 0 0' }}>Choose at least one, or withdraw your registration instead.</p>}
    </Modal>
  );
};

const WithdrawModal = ({ onClose, onDone }) => {
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const submit = async () => {
    if (reason.trim()) {
      const err = firstTextError([[reason, 'Reason', { min: 3 }]]);
      if (err) { toast(err, 'error'); return; }
    }
    setBusy(true);
    try {
      const res = await withdrawMyDonorRegistrationViaAPI(reason.trim());
      toast(res.message, 'success');
      onDone();
    } catch (e) {
      toast(e.message, 'error');
      setBusy(false);
    }
  };
  return (
    <Modal title="Withdraw my registration" onClose={onClose}
      footer={<>
        <button className="btn btn-ghost" onClick={onClose}>Keep my registration</button>
        <button className="btn btn-danger" onClick={submit} disabled={busy}>{busy ? 'Withdrawing…' : 'Withdraw'}</button>
      </>}>
      <ul style={{ fontSize: '13px', color: 'var(--text2)', lineHeight: 1.7, paddingLeft: '18px', margin: '0 0 16px' }}>
        <li>You will no longer be considered for donation.</li>
        <li>Your hospital will be told.</li>
        <li>You can rejoin at any time, without a new review.</li>
      </ul>
      <div className="form-group" style={{ marginBottom: 0 }}>
        <label className="form-label" htmlFor="withdraw-reason">Reason (optional, only your hospital sees it)</label>
        <CheckedArea label="Reason" max={500} id="withdraw-reason" className="form-input" rows={3} value={reason} onChange={(e) => setReason(e.target.value)}
          style={{ height: 'auto', padding: '10px 12px' }} />
      </div>
    </Modal>
  );
};

/** Who the hospital calls at the time of donation. */
const NextOfKinModal = ({ user, onClose, onSaved }) => {
  const [kin, setKin] = useState({
    name: user.nextOfKin || '',
    relationship: user.nextOfKinRelationship || '',
    phone: user.nextOfKinPhone || '',
  });
  const [saving, setSaving] = useState(false);
  const set = (k) => (e) => setKin((v) => ({ ...v, [k]: e.target.value }));

  const save = async () => {
    const problem = validateName(kin.name).error || validatePhone(kin.phone).error;
    if (problem) { toast(problem, 'error'); return; }
    setSaving(true);
    try {
      const res = await updateMyNextOfKinViaAPI(kin);
      toast(res.message, 'success');
      onSaved();
    } catch (e) {
      toast(e.message, 'error');
      setSaving(false);
    }
  };

  return (
    <Modal title="Next of kin" onClose={onClose}
      footer={<>
        <button className="btn btn-ghost" onClick={onClose}>Cancel</button>
        <button className="btn btn-primary" onClick={save} disabled={saving || !kin.name.trim() || !kin.relationship || !kin.phone.trim()}>
          {saving ? 'Saving…' : 'Save'}
        </button>
      </>}>
      <p style={{ fontSize: '13px', color: 'var(--text2)', margin: '0 0 14px', lineHeight: 1.6 }}>
        The person your hospital speaks to at the time of donation. Choose someone who knows your wishes.
        Only your hospital sees their number.
      </p>
      <div className="form-group">
        <label className="form-label" htmlFor="kin-name">Full name</label>
        <CheckedInput kind="name" label="Name" maxLength={60} id="kin-name" className="form-input" value={kin.name} onChange={set('name')} autoComplete="off" />
      </div>
      <div className="grid2" style={{ gap: '12px' }}>
        <div className="form-group">
          <label className="form-label" htmlFor="kin-rel">Relationship to you</label>
          <select id="kin-rel" className="form-select" value={kin.relationship} onChange={set('relationship')}>
            <option value="">Choose…</option>
            {KIN_RELATIONSHIPS.map((r) => <option key={r} value={r}>{r}</option>)}
          </select>
        </div>
        <div className="form-group">
          <label className="form-label" htmlFor="kin-phone">Phone number</label>
          <CheckedInput kind="phone" id="kin-phone" className="form-input" type="tel" inputMode="tel" placeholder="03XX-XXXXXXX" value={kin.phone} onChange={set('phone')} />
        </div>
      </div>
    </Modal>
  );
};

/** A ready-made message the donor can send to their family, then mark as done. */
const TellFamilyModal = ({ user, onClose, onDone }) => {
  const organs = (user.pledgedOrgans || []).map(formatOrgan);
  const list = organs.length > 1 ? `${organs.slice(0, -1).join(', ')} and ${organs[organs.length - 1]}` : organs[0] || 'my organs';
  const how = { living: ' as a living donor', both: ', both as a living donor and after my death' }[user.donationType] || '';
  const [text, setText] = useState(
    `I want you to know that I have registered as an organ donor${how}. `
    + `If the time comes, I would like to donate my ${list.toLowerCase()}. `
    + `My decision is registered with ${user.preferredHospitalName || 'my hospital'}. `
    + `Please respect my wishes and support them if the doctors ask you.\n\n${user.name?.split(' ')[0] || ''}`,
  );
  const [busy, setBusy] = useState(false);

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(text);
      toast('Message copied. Paste it into a text, email or WhatsApp.', 'success');
    } catch {
      toast('Could not copy automatically. Please select the text and copy it.', 'error');
    }
  };
  const whatsapp = () => window.open(`https://wa.me/?text=${encodeURIComponent(text)}`, '_blank', 'noopener');
  const done = async () => {
    setBusy(true);
    try {
      await updateMyDonorDecisionViaAPI({ family_informed: true });
      toast('Thank you. Your record shows that your family knows.', 'success');
      onDone();
    } catch (e) {
      toast(e.message, 'error');
      setBusy(false);
    }
  };

  return (
    <Modal title="Tell your family" onClose={onClose}
      footer={<>
        <button className="btn btn-ghost" onClick={onClose}>Close</button>
        <button className="btn btn-primary" onClick={done} disabled={busy}>I have told my family</button>
      </>}>
      <p style={{ fontSize: '13px', color: 'var(--text2)', margin: '0 0 12px', lineHeight: 1.6 }}>
        Talking face to face is best. If that is hard, start with a message. You can edit this one before you send it.
      </p>
      <textarea className="form-input" rows={7} value={text} onChange={(e) => setText(e.target.value)}
        aria-label="Message to your family" style={{ height: 'auto', padding: '10px 12px', lineHeight: 1.55 }} />
      <div style={{ display: 'flex', gap: '8px', flexWrap: 'wrap', marginTop: '12px' }}>
        <button className="btn btn-outline btn-sm" onClick={copy} style={{ display: 'inline-flex', alignItems: 'center', gap: '6px' }}>
          <Icon name="copy" size={14} /> Copy message
        </button>
        <button className="btn btn-success btn-sm" onClick={whatsapp} style={{ display: 'inline-flex', alignItems: 'center', gap: '6px' }}>
          <Icon name="share" size={14} /> Send on WhatsApp
        </button>
      </div>
    </Modal>
  );
};

/** The card is for donation after death: it is what family and staff would find. */
const hasCard = (user) => user.donationType !== 'living';

const DecisionPanel = ({ user, stage, onChanged }) => {
  const [modal, setModal] = useState(null);
  const [busy, setBusy] = useState(false);
  const withdrawn = stage === 'withdrawn';
  const organs = (user.pledgedOrgans || []).map(formatOrgan);
  const close = () => setModal(null);
  const saved = () => { setModal(null); onChanged(); };

  const run = async (fn) => {
    setBusy(true);
    try {
      const res = await fn();
      toast(res.message, 'success');
      onChanged();
    } catch (e) {
      toast(e.message, 'error');
    } finally {
      setBusy(false);
    }
  };

  const kin = user.nextOfKin
    ? <>
      {user.nextOfKin}
      {user.nextOfKinRelationship && <span style={{ fontWeight: 400, color: 'var(--text3)' }}> ({user.nextOfKinRelationship.toLowerCase()})</span>}
      {user.nextOfKinPhone && <div style={{ fontWeight: 400, color: 'var(--text2)' }}>{user.nextOfKinPhone}</div>}
    </>
    : <span style={{ color: 'var(--warning)' }}>Not added</span>;

  return (
    <Section title="My decision" sub="What you have chosen to donate. You can change it at any time." icon="heart" style={{ height: 'calc(100% - 20px)' }}>
      <div style={{ display: 'flex', flexWrap: 'wrap', gap: '6px', marginBottom: '12px', opacity: withdrawn ? 0.5 : 1 }}>
        {organs.length ? organs.map((o) => <span key={o} className="badge badge-blue" style={{ fontSize: '12px', padding: '4px 10px' }}>{o}</span>)
          : <span style={{ fontSize: '13px', color: 'var(--text3)' }}>No organs chosen yet</span>}
      </div>
      <div className="grid2" style={{ gap: '10px', marginBottom: '14px' }}>
        <Field label="Donation">{DONATION_TYPES[user.donationType]}</Field>
        <Field label="Blood group">{user.bloodType}</Field>
        <div style={{ background: 'var(--surface2)', padding: '12px 14px', borderRadius: 'var(--radius)', position: 'relative' }}>
          <div style={{ fontSize: '11px', color: 'var(--text3)', marginBottom: '4px', textTransform: 'uppercase', fontWeight: 700, letterSpacing: '.3px' }}>Next of kin</div>
          <div style={{ fontSize: '13px', fontWeight: 600, color: 'var(--text1)', lineHeight: 1.5, paddingRight: '44px', overflowWrap: 'anywhere' }}>{kin}</div>
          {!withdrawn && (
            <button className="btn btn-ghost btn-xs" onClick={() => setModal('kin')} style={{ position: 'absolute', top: '8px', right: '8px' }}>
              {user.nextOfKin ? 'Edit' : 'Add'}
            </button>
          )}
        </div>
        <Field label="Family told">{user.familyInformed ? 'Yes' : 'Not yet'}</Field>
      </div>

      {!withdrawn && !user.familyInformed && (
        <div style={{ display: 'flex', gap: '12px', alignItems: 'flex-start', padding: '12px 14px', background: 'var(--warning-light)', borderRadius: 'var(--radius)', marginBottom: '14px' }}>
          <Icon name="users" size={18} color="var(--warning)" style={{ marginTop: '2px' }} />
          <div style={{ fontSize: '13px', color: 'var(--text1)', lineHeight: 1.55 }}>
            <strong>Have you told your family?</strong> Doctors speak to the family before any donation goes ahead.
            When they already know your wishes, they are far more likely to honour them.
            <div style={{ marginTop: '8px', display: 'flex', gap: '8px', flexWrap: 'wrap' }}>
              <button className="btn btn-primary btn-sm" onClick={() => setModal('family')}>Help me tell them</button>
              <button className="btn btn-outline btn-sm" disabled={busy}
                onClick={() => run(() => updateMyDonorDecisionViaAPI({ family_informed: true }))}>
                I have told my family
              </button>
            </div>
          </div>
        </div>
      )}

      <div style={{ display: 'flex', gap: '8px', flexWrap: 'wrap' }}>
        {withdrawn ? (
          <button className="btn btn-primary" disabled={busy} onClick={() => run(rejoinDonorRegisterViaAPI)}>Rejoin the register</button>
        ) : (
          <>
            {stage === 'approved' && hasCard(user) && (
              <button className="btn btn-primary btn-sm" onClick={() => generateDonorCardPDF(user)} style={{ display: 'inline-flex', alignItems: 'center', gap: '6px' }}>
                <Icon name="card" size={14} /> Donor card
              </button>
            )}
            <button className="btn btn-outline btn-sm" onClick={() => setModal('change')} style={{ display: 'inline-flex', alignItems: 'center', gap: '6px' }}>
              <Icon name="edit" size={14} /> Change
            </button>
            {user.familyInformed && (
              <button className="btn btn-ghost btn-sm" onClick={() => setModal('family')} style={{ display: 'inline-flex', alignItems: 'center', gap: '6px' }}>
                <Icon name="share" size={14} /> Message my family
              </button>
            )}
            <button className="btn btn-ghost btn-sm" onClick={() => setModal('withdraw')} style={{ color: 'var(--danger)' }}>Withdraw</button>
          </>
        )}
      </div>

      {modal === 'change' && <ChangeDecisionModal user={user} onClose={close} onSaved={saved} />}
      {modal === 'withdraw' && <WithdrawModal onClose={close} onDone={saved} />}
      {modal === 'kin' && <NextOfKinModal user={user} onClose={close} onSaved={saved} />}
      {modal === 'family' && <TellFamilyModal user={user} onClose={close} onDone={saved} />}
    </Section>
  );
};

export const DonorDashboard = ({ user, onNavigate, onUserUpdated }) => {
  const [refreshKey, setRefreshKey] = useState(0);
  const timeline = useTimeline(refreshKey);
  const stage = stageOf(user);
  const hospitalName = user.preferredHospitalName || 'your hospital';
  const changed = () => { onUserUpdated?.(); setRefreshKey((k) => k + 1); };
  const registered = user.registrationComplete || stage !== 'start';
  const firstName = user.name?.split(' ')[0] || 'donor';

  const next = {
    start: <NextStep icon="heart" eyebrow="Next step" title="Complete your donor registration"
      actions={<button className="btn btn-primary" onClick={() => onNavigate?.('complete-registration')}>Continue registration</button>}>
      Sign the consent form, add your medical details and documents, and send it to a hospital for review. It takes about 10 minutes.
    </NextStep>,
    review: <NextStep icon="clock" eyebrow="With your hospital" title={`${hospitalName} is reviewing your registration`}>
      You do not need to do anything now. We will notify you as soon as there is a decision.
    </NextStep>,
    info: <NextStep tone="warning" icon="alert" eyebrow="Action needed" title="Your hospital needs more information"
      actions={<button className="btn btn-warning" onClick={() => onNavigate?.('complete-registration')}>Send the information</button>}>
      <InfoNote notes={latestRequest(timeline.events)} hospitalName={hospitalName} />
    </NextStep>,
    approved: hasCard(user)
      ? <NextStep tone="success" icon="check" eyebrow="Registered donor" title={`Thank you, ${firstName}. You are on the donor register.`}
        actions={<button className="btn btn-success" onClick={() => generateDonorCardPDF(user)} style={{ display: 'inline-flex', alignItems: 'center', gap: '6px' }}><Icon name="card" size={16} /> Get your donor card</button>}>
        Your decision is recorded with {hospitalName}. Keep your donor card in your wallet, and make sure your family knows your wishes.
      </NextStep>
      : <NextStep tone="success" icon="check" eyebrow="Registered living donor" title={`Thank you, ${firstName}. You are registered as a living donor.`}>
        {hospitalName} will contact you before any living donation is considered. Nothing happens without detailed tests,
        and you can say no at any point.
      </NextStep>,
    withdrawn: <NextStep tone="neutral" icon="info" eyebrow="Withdrawn" title="You have withdrawn your registration">
      You will not be considered for donation{user.withdrawnAt ? ` (since ${fmtDate(user.withdrawnAt)})` : ''}. You can rejoin below at any time without a new review.
    </NextStep>,
    rejected: <RejectedWithAppeal user={user} onNavigate={onNavigate} />,
  }[stage];

  return (
    <div>
      {next}
      <Journey stage={stage}
        steps={['Create account', 'Submit registration', 'Hospital review', 'Registered donor']}
        dates={[fmtDate(user.registrationDate, { day: 'numeric', month: 'short' }), fmtDate(user.submissionDate, { day: 'numeric', month: 'short' })]}
        onReport={['review', 'approved', 'withdrawn'].includes(stage) ? () => generateRegistrationPDF(user) : null} />

      <div className="grid2" style={{ alignItems: 'stretch' }}>
        {registered && <DecisionPanel user={user} stage={stage} onChanged={changed} />}
        <HospitalCard hospital={user.preferredHospital} />
      </div>

      {['start', 'review', 'info', 'rejected'].includes(stage) && <DocumentChecklist user={user} docs={DONOR_DOCS} onChanged={changed} />}
      <CaseTimeline {...timeline} />
      <Questions items={DONOR_QUESTIONS} />
    </div>
  );
};

// ---- recipient --------------------------------------------------------------

const READINESS = (hospitalName) => [
  ['phone', 'phone', 'My phone is on and with me, day and night', 'An offer can come at any hour, and there is little time to answer.'],
  ['bag', 'bag', 'I have a bag packed', 'Medicines, CNIC, recent reports, and a change of clothes.'],
  ['transport', 'route', `I know how I will get to ${hospitalName} quickly`, 'Day or night, including who will take me.'],
  ['medicines', 'file', 'I have a written list of my medicines', 'Names and doses, to give to the transplant team.'],
  ['stand_in', 'users', 'Someone close to me knows I could be called', 'So they can help, and answer the phone if I cannot.'],
];

const ReadyForTheCall = ({ user, matched, hospitalName, onNavigate, onChanged }) => {
  const [busy, setBusy] = useState(false);
  const [ticks, setTicks] = useState(() => ({ ...(user.readinessChecklist || {}) }));
  // The page can first render from a cached copy of the user; follow the saved
  // list once the fresh one arrives.
  const savedTicks = JSON.stringify(user.readinessChecklist || {});
  useEffect(() => { setTicks(JSON.parse(savedTicks)); }, [savedTicks]);
  const phone = user.accountType === 'guardian' ? (user.guardianPhone || user.phone) : user.phone;
  const age = daysSince(user.contactConfirmedAt);
  const stale = age === null || age > RECONFIRM_AFTER_DAYS;
  const items = READINESS(hospitalName);
  const done = items.filter(([k]) => ticks[k]).length;

  const toggle = async (key) => {
    const value = !ticks[key];
    setTicks((t) => ({ ...t, [key]: value }));
    try {
      await updateMyReadinessViaAPI({ [key]: value });
    } catch (e) {
      setTicks((t) => ({ ...t, [key]: !value }));
      toast(e.message, 'error');
    }
  };

  const confirm = async () => {
    setBusy(true);
    try {
      const res = await confirmMyContactDetailsViaAPI();
      toast(res.message, 'success');
      onChanged();
    } catch (e) {
      toast(e.message, 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Section title={matched ? 'Get ready now' : 'Be ready for the call'}
      sub={matched ? 'Tick these off so nothing holds you up' : 'When an organ is offered, your hospital must reach you quickly'} icon="phone"
      action={<span className={`badge ${done === items.length ? 'badge-green' : 'badge-amber'}`} style={{ textTransform: 'none' }}>{done} of {items.length} ready</span>}>
      <div role="progressbar" aria-valuemin={0} aria-valuemax={items.length} aria-valuenow={done} aria-label="Readiness"
        style={{ height: '6px', background: 'var(--surface3)', borderRadius: '999px', overflow: 'hidden', marginBottom: '14px' }}>
        <div style={{ width: `${(done / items.length) * 100}%`, height: '100%', background: done === items.length ? 'var(--accent)' : 'var(--warning)', transition: 'width .3s ease' }} />
      </div>
      <div className="grid2" style={{ gap: '8px', marginBottom: '16px' }}>
        {items.map(([key, icon, head, body]) => {
          const on = !!ticks[key];
          return (
            <label key={key} style={{ display: 'flex', gap: '10px', alignItems: 'flex-start', padding: '10px 12px', borderRadius: 'var(--radius)', cursor: 'pointer', border: `1px solid ${on ? 'var(--accent)' : 'var(--border)'}`, background: on ? 'var(--accent-light)' : 'var(--surface)', transition: 'background .15s, border-color .15s' }}>
              <input type="checkbox" checked={on} onChange={() => toggle(key)} style={{ marginTop: '3px', accentColor: 'var(--accent)', width: '16px', height: '16px', flexShrink: 0 }} />
              <div style={{ fontSize: '13px', lineHeight: 1.5, minWidth: 0 }}>
                <div style={{ fontWeight: 600, color: 'var(--text1)', display: 'flex', alignItems: 'center', gap: '6px' }}>
                  <Icon name={icon} size={14} color={on ? 'var(--accent)' : 'var(--text3)'} />{head}
                </div>
                <div style={{ color: 'var(--text3)' }}>{body}</div>
              </div>
            </label>
          );
        })}
      </div>
      <div style={{ display: 'flex', flexWrap: 'wrap', gap: '12px', alignItems: 'center', justifyContent: 'space-between', padding: '14px 16px', borderRadius: 'var(--radius)', background: stale ? 'var(--warning-light)' : 'var(--accent-light)' }}>
        <div style={{ fontSize: '13px', lineHeight: 1.6, minWidth: 0 }}>
          <div style={{ fontWeight: 600, color: 'var(--text1)' }}>Can we reach you on these?</div>
          <div style={{ color: 'var(--text2)', overflowWrap: 'anywhere' }}>{phone || 'No phone number on file'} · {user.email}</div>
          <div style={{ fontSize: '12px', color: stale ? 'var(--warning)' : 'var(--accent)', fontWeight: 600 }}>
            {!phone ? 'Please add a phone number so your hospital can call you.'
              : age === null ? 'Not confirmed yet' : `Confirmed ${fmtDate(user.contactConfirmedAt)}${stale ? '. Please check again.' : ''}`}
          </div>
        </div>
        <div style={{ display: 'flex', gap: '8px', flexWrap: 'wrap' }}>
          <button className={`btn btn-sm ${phone ? 'btn-outline' : 'btn-primary'}`} onClick={() => onNavigate?.('settings')}>{phone ? 'Update' : 'Add phone number'}</button>
          {phone && <button className="btn btn-primary btn-sm" onClick={confirm} disabled={busy}>Yes, these are correct</button>}
        </div>
      </div>
    </Section>
  );
};

// Must match MyCaseController::CHANGE_KINDS. Which date fields each kind asks for.
const CHANGE_KINDS = [
  { key: 'admitted', label: 'I am in hospital', icon: 'building', dates: ['Admitted on', 'Expected home'] },
  { key: 'unwell', label: 'I am unwell', icon: 'alert', dates: ['Since'] },
  { key: 'away', label: 'I will be away', icon: 'route', dates: ['Leaving', 'Back'] },
  { key: 'medicines', label: 'My medicines changed', icon: 'file', dates: [] },
  { key: 'other', label: 'Something else', icon: 'edit', dates: [] },
];

const ReportChangeModal = ({ kind, hospitalName, onClose, onSent }) => {
  const [form, setForm] = useState({ from: '', until: '', note: '' });
  const [sending, setSending] = useState(false);
  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }));
  const noteRequired = kind.key === 'other';

  const send = async () => {
    if (form.note.trim()) {
      const err = firstTextError([[form.note, 'Details', { min: 3 }]]);
      if (err) { toast(err, 'error'); return; }
    }
    setSending(true);
    try {
      const body = { kind: kind.key };
      if (form.from) body.from = form.from;
      if (form.until) body.until = form.until;
      if (form.note.trim()) body.note = form.note.trim();
      const res = await reportMyCaseChangeViaAPI(body);
      toast(res.message, 'success');
      onSent();
    } catch (e) {
      toast(e.message, 'error');
      setSending(false);
    }
  };

  return (
    <Modal title={kind.label} onClose={onClose}
      footer={<>
        <button className="btn btn-ghost" onClick={onClose}>Cancel</button>
        <button className="btn btn-primary" onClick={send} disabled={sending || (noteRequired && !form.note.trim())}>
          {sending ? 'Sending…' : `Tell ${hospitalName}`}
        </button>
      </>}>
      {kind.dates.length > 0 && (
        <div className="grid2" style={{ gap: '12px' }}>
          {kind.dates.map((label, i) => {
            const k = i === 0 ? 'from' : 'until';
            return (
              <div className="form-group" key={k}>
                <label className="form-label" htmlFor={`change-${k}`}>{label} <span style={{ color: 'var(--text3)', fontWeight: 400 }}>(optional)</span></label>
                <CheckedInput kind="date" label="This date" id={`change-${k}`} type="date" className="form-input" value={form[k]} onChange={set(k)}
                  min={k === 'until' && form.from ? form.from : today(-364)} max={today(364)} />
              </div>
            );
          })}
        </div>
      )}
      <div className="form-group" style={{ marginBottom: 0 }}>
        <label className="form-label" htmlFor="change-note">
          {noteRequired ? 'What has changed?' : 'Anything else they should know?'}
          {!noteRequired && <span style={{ color: 'var(--text3)', fontWeight: 400 }}> (optional)</span>}
        </label>
        <CheckedArea label="Details" max={500} id="change-note" className="form-input" rows={3} value={form.note} onChange={set('note')}
          placeholder={kind.key === 'away' ? 'Where you will be, and the best number to reach you.' : kind.key === 'admitted' ? 'Which hospital, and why.' : ''}
          style={{ height: 'auto', padding: '10px 12px' }} />
      </div>
      <p style={{ fontSize: '12px', color: 'var(--text3)', margin: '12px 0 0', lineHeight: 1.5 }}>
        For an emergency, call {hospitalName} directly. This message is not watched around the clock.
      </p>
    </Modal>
  );
};

// What the patient says when a reported change is over.
const RESOLVE_LABELS = {
  admitted: ['I am home now', 'is home now'],
  unwell: ['I am feeling better', 'is feeling better'],
  away: ['I am back', 'is back'],
};
const KIND_NAMES = { admitted: 'In hospital', unwell: 'Unwell', away: 'Away', medicines: 'Medicines changed', other: 'Other change' };

const MyReport = ({ report, hospitalName, patient, onResolved }) => {
  const [busy, setBusy] = useState(false);
  const seen = !!report.acknowledgedAt;
  const resolve = RESOLVE_LABELS[report.kind];
  const canResolve = resolve && report.current && !report.resolvedAt;
  const doResolve = async () => {
    setBusy(true);
    try {
      const res = await resolveMyReportViaAPI(report.id);
      toast(res.message, 'success');
      onResolved();
    } catch (e) {
      toast(e.message, 'error');
    } finally {
      setBusy(false);
    }
  };
  return (
    <li style={{ padding: '12px 0', borderTop: '1px solid var(--border)' }}>
      <div style={{ display: 'flex', justifyContent: 'space-between', gap: '8px', flexWrap: 'wrap', alignItems: 'baseline' }}>
        <strong style={{ fontSize: '13px', color: 'var(--text1)' }}>{KIND_NAMES[report.kind] || 'Update'}</strong>
        <span style={{ fontSize: '11.5px', color: 'var(--text3)' }}>Sent {fmtDate(report.reportedAt, { day: 'numeric', month: 'short' })}</span>
      </div>
      <div style={{ fontSize: '12.5px', color: 'var(--text2)', lineHeight: 1.5, marginTop: '2px', overflowWrap: 'anywhere' }}>{report.summary}</div>
      <div style={{ display: 'flex', flexWrap: 'wrap', gap: '6px', alignItems: 'center', marginTop: '6px' }}>
        {seen
          ? <span className="badge badge-green" style={{ textTransform: 'none' }}>Seen by {hospitalName} · {fmtDate(report.acknowledgedAt, { day: 'numeric', month: 'short' })}</span>
          : <span className="badge badge-gray" style={{ textTransform: 'none' }}>Sent · not seen yet</span>}
        {report.resolvedAt && <span className="badge badge-blue" style={{ textTransform: 'none' }}>You said this is over · {fmtDate(report.resolvedAt, { day: 'numeric', month: 'short' })}</span>}
      </div>
      {seen && report.reply && (
        <div style={{ marginTop: '8px', fontSize: '12.5px', color: 'var(--text2)', background: 'var(--surface2)', borderLeft: '3px solid var(--accent)', padding: '7px 10px', borderRadius: '6px', lineHeight: 1.5 }}>
          <strong style={{ color: 'var(--text1)' }}>{hospitalName} replied:</strong> {report.reply}
        </div>
      )}
      {canResolve && (
        <button className="btn btn-outline btn-xs" style={{ marginTop: '8px' }} onClick={doResolve} disabled={busy}>
          {busy ? 'Telling them…' : patient ? `${patient} ${resolve[1]}` : resolve[0]}
        </button>
      )}
    </li>
  );
};

const ReportChange = ({ hospitalName, patient, refreshKey, onChanged }) => {
  const [kind, setKind] = useState(null);
  const [reports, setReports] = useState([]);
  const [showAll, setShowAll] = useState(false);

  useEffect(() => {
    let alive = true;
    getMyReportsViaAPI().then((d) => { if (alive) setReports(d.data || []); }).catch(() => {});
    return () => { alive = false; };
  }, [refreshKey]);

  const shown = showAll ? reports : reports.slice(0, 3);
  return (
    <Section title="Tell your hospital about a change" icon="bell"
      sub="Being in hospital, unwell or away can affect an offer. Let them know early.">
      <div style={{ display: 'flex', flexWrap: 'wrap', gap: '8px' }}>
        {CHANGE_KINDS.map((k) => (
          <button key={k.key} className="btn btn-outline btn-sm" onClick={() => setKind(k)} style={{ display: 'inline-flex', alignItems: 'center', gap: '6px' }}>
            <Icon name={k.icon} size={14} /> {k.label}
          </button>
        ))}
      </div>
      {reports.length > 0 && (
        <div style={{ marginTop: '16px' }}>
          <div style={{ fontSize: '11px', fontWeight: 700, color: 'var(--text3)', textTransform: 'uppercase', letterSpacing: '.4px', marginBottom: '2px' }}>What you have told them</div>
          <ul style={{ listStyle: 'none', margin: 0, padding: 0 }}>
            {shown.map((r) => <MyReport key={r.id} report={r} hospitalName={hospitalName} patient={patient} onResolved={onChanged} />)}
          </ul>
          {reports.length > 3 && (
            <button className="btn btn-ghost btn-xs" onClick={() => setShowAll((v) => !v)}>{showAll ? 'Show fewer' : `Show all ${reports.length}`}</button>
          )}
        </div>
      )}
      {kind && <ReportChangeModal kind={kind} hospitalName={hospitalName} onClose={() => setKind(null)} onSent={() => { setKind(null); onChanged(); }} />}
    </Section>
  );
};

export const RecipientDashboard = ({ user, onNavigate, onUserUpdated }) => {
  const [refreshKey, setRefreshKey] = useState(0);
  const timeline = useTimeline(refreshKey);
  const stage = stageOf(user);
  const guardian = user.accountType === 'guardian';
  const patient = guardian ? (user.patientName || 'your child') : null;
  const hospitalName = user.preferredHospitalName || 'your hospital';
  const organ = user.organNeeded ? formatOrgan(user.organNeeded).toLowerCase() : 'an organ';
  const waiting = stage === 'approved' ? daysSince(user.submissionDate) : null;
  const changed = () => { onUserUpdated?.(); setRefreshKey((k) => k + 1); };
  const whose = guardian ? `${patient}'s` : 'your';
  const match = stage === 'approved' ? timeline.match : null;
  const transplanted = match?.stage === 'transplanted';
  // A closed match says so above the usual "you are on the waiting list" card.
  const replacesWaiting = match && match.stage !== 'fell_through';

  const next = {
    start: <NextStep icon="file" eyebrow="Next step" title={guardian ? `Complete ${patient}'s registration` : 'Complete your registration'}
      actions={<button className="btn btn-primary" onClick={() => onNavigate?.('complete-registration')}>Continue registration</button>}>
      Sign the consent form, add the medical details and documents, and send the case to a transplant hospital for review.
    </NextStep>,
    review: <NextStep icon="clock" eyebrow="With your hospital" title={`${hospitalName} is reviewing ${whose} case`}>
      You do not need to do anything now. We will notify you as soon as there is a decision.
    </NextStep>,
    info: <NextStep tone="warning" icon="alert" eyebrow="Action needed" title="Your hospital needs more information"
      actions={<button className="btn btn-warning" onClick={() => onNavigate?.('complete-registration')}>Send the information</button>}>
      <InfoNote notes={latestRequest(timeline.events)} hospitalName={hospitalName} />
    </NextStep>,
    approved: <NextStep tone="success" icon="check" eyebrow="On the waiting list"
      title={guardian ? `${patient} is on the waiting list for ${organ === 'an organ' ? organ : `a ${organ}`}` : `You are on the waiting list for ${organ === 'an organ' ? organ : `a ${organ}`}`}>
      {waiting !== null && user.submissionDate ? `Listed since ${fmtDate(user.submissionDate)} (${waiting} day${waiting === 1 ? '' : 's'}). ` : ''}
      {hospitalName} will call you when a suitable organ is offered. Make sure they can reach you.
    </NextStep>,
    rejected: <RejectedWithAppeal user={user} onNavigate={onNavigate} />,
  }[stage];

  return (
    <div>
      {guardian && (
        <div style={{ fontSize: '13px', color: 'var(--text2)', marginBottom: '12px', display: 'flex', alignItems: 'center', gap: '8px' }}>
          <Icon name="users" size={16} color="var(--text3)" />
          <span>Case for <strong style={{ color: 'var(--text1)' }}>{patient}</strong>, managed by {user.guardianName || user.name}{user.guardianRelationship ? ` (${user.guardianRelationship.toLowerCase()})` : ''}</span>
        </div>
      )}
      {match && (
        <MatchStatus ui={{ NextStep, Section, Modal, Icon }} match={match} patient={patient}
          hospital={user.preferredHospital} hospitalName={hospitalName} onChanged={changed} />
      )}
      {/* While the first check is running, do not claim "waiting" to someone who has a match. */}
      {!replacesWaiting && (stage !== 'approved' || timeline.events || timeline.failed) && next}
      <Journey stage={stage}
        steps={['Create account', guardian ? 'Submit the case' : 'Submit your case', 'Hospital review', 'On the waiting list']}
        dates={[fmtDate(user.registrationDate, { day: 'numeric', month: 'short' }), fmtDate(user.submissionDate, { day: 'numeric', month: 'short' })]}
        onReport={['review', 'approved'].includes(stage) ? () => generateRegistrationPDF(user, matchReportRows(match)) : null} />

      <div className="grid2" style={{ alignItems: 'stretch' }}>
        <Section title={guardian ? `${patient}'s case` : 'Your case'} sub="Recorded by your hospital" icon="file" style={{ height: 'calc(100% - 20px)' }}>
          <div className="grid2" style={{ gap: '10px' }}>
            <Field label="Organ needed">{user.organNeeded && formatOrgan(user.organNeeded)}</Field>
            <Field label="Blood group">{user.bloodType}</Field>
            <Field label="On the list since">{stage === 'approved' ? fmtDate(user.submissionDate) : 'Not listed yet'}</Field>
            <Field label="Last updated">{fmtDate(user.lastCaseUpdate) || fmtDate(user.submissionDate)}</Field>
          </div>
          {user.diagnosis && <div style={{ marginTop: '10px' }}><Field label="Diagnosis">{user.diagnosis}</Field></div>}
          <p style={{ fontSize: '12px', color: 'var(--text3)', margin: '12px 0 0', lineHeight: 1.5 }}>
            If anything here is wrong, contact {hospitalName}. Your medical details can only be changed by your care team.
          </p>
        </Section>
        <HospitalCard hospital={user.preferredHospital} />
      </div>

      {stage === 'approved' && !transplanted && <ReadyForTheCall user={user} matched={matchIsLive(match)} hospitalName={hospitalName} onNavigate={onNavigate} onChanged={changed} />}
      {['approved', 'review'].includes(stage) && user.preferredHospital && (
        <ReportChange hospitalName={hospitalName} patient={patient} refreshKey={refreshKey} onChanged={changed} />
      )}

      {stage === 'approved' && !replacesWaiting && (
        <Section title="How the waiting list works" icon="info">
          <p style={{ fontSize: '13px', color: 'var(--text2)', lineHeight: 1.7, margin: 0 }}>
            Organs are not offered simply in the order people joined. Each offer weighs blood group and tissue match,
            how urgent the need is, time already waited, and how far the organ has to travel. The rules are the same for
            everyone, and each decision is checked for fairness.
          </p>
          <button className="btn btn-ghost btn-sm" style={{ marginTop: '10px', paddingLeft: 0 }} onClick={() => onNavigate?.('portal')}>
            See the figures on the public portal →
          </button>
        </Section>
      )}

      {['start', 'review', 'info', 'rejected'].includes(stage) && <DocumentChecklist user={user} docs={RECIPIENT_DOCS} guardian={guardian} onChanged={changed} />}
      <CaseTimeline {...timeline} />
      <Questions items={RECIPIENT_QUESTIONS} />
    </div>
  );
};
