import { useState } from 'react';
import { respondToMyMatchViaAPI } from '../utils/api';
import { toast } from '../utils/toast';
import { firstTextError } from '../utils/validation';
import { formatOrgan } from '../utils/organs';
import { CheckedArea } from './CheckedField';

/*
 * What a patient sees once their match is approved: where it stands, a button
 * to tell the hospital they are ready (or cannot come), and what to do now.
 * The server decides the stage (MatchJourney.php) and never sends anything
 * about a match that is still being checked, or about the donor.
 *
 * NextStep, Section, Modal and Icon come from MyCaseDashboard as `ui`.
 */

// Must match CaseApproval::PATIENT_REASONS.
const REASONS = [
  ['unwell', 'I am unwell (infection or fever)'],
  ['admitted', 'I am in another hospital'],
  ['away', 'I am away from home'],
  ['transport', 'I have no way to get there'],
  ['other', 'Another reason'],
];

export const dayAndTime = (iso) => (iso ? new Date(iso).toLocaleString('en-GB', {
  weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit',
}) : null);
const day = (iso) => (iso ? new Date(iso).toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' }) : null);

const LIVE = ['approved', 'surgery'];
export const matchIsLive = (match) => LIVE.includes(match?.stage);

const CannotComeModal = ({ ui: { Modal }, hospitalName, onClose, onSend, busy }) => {
  const [reason, setReason] = useState('');
  const [note, setNote] = useState('');
  const needsNote = reason === 'other';
  const send = () => {
    if (note.trim() || needsNote) {
      const err = firstTextError([[note, 'Details', { min: 3, required: needsNote }]]);
      if (err) { toast(err, 'error'); return; }
    }
    onSend({ response: 'cannot_come', reason, ...(note.trim() ? { note: note.trim() } : {}) });
  };
  return (
    <Modal title="I can't come" onClose={onClose}
      footer={<>
        <button className="btn btn-ghost" onClick={onClose}>Go back</button>
        <button className="btn btn-danger" onClick={send} disabled={busy || !reason || (needsNote && !note.trim())}>
          {busy ? 'Sending…' : `Tell ${hospitalName}`}
        </button>
      </>}>
      <p style={{ fontSize: '13px', color: 'var(--text2)', margin: '0 0 12px', lineHeight: 1.6 }}>
        Your hospital will phone you before deciding anything. If you are not sure, tell them why and talk it through.
      </p>
      <fieldset style={{ border: 0, padding: 0, margin: '0 0 14px' }}>
        <legend className="form-label" style={{ padding: 0 }}>Why can't you come?</legend>
        {REASONS.map(([key, label]) => (
          <label key={key} style={{ display: 'flex', gap: '10px', alignItems: 'center', padding: '8px 0', fontSize: '13px', color: 'var(--text1)', cursor: 'pointer' }}>
            <input type="radio" name="cannot-come" checked={reason === key} onChange={() => setReason(key)} style={{ accentColor: 'var(--primary)' }} />
            {label}
          </label>
        ))}
      </fieldset>
      <label className="form-label" htmlFor="cannot-come-note">
        {needsNote ? 'What is the reason?' : <>Anything else they should know? <span style={{ color: 'var(--text3)', fontWeight: 400 }}>(optional)</span></>}
      </label>
      <CheckedArea label="Details" max={500} id="cannot-come-note" className="form-input" rows={3} value={note}
        onChange={(e) => setNote(e.target.value)} style={{ height: 'auto', padding: '10px 12px' }} />
    </Modal>
  );
};

const STEPS = ['Match approved', 'Surgery booked', 'Transplant', 'Follow-up care'];
const REACHED = { approved: 1, surgery: 2, in_surgery: 2, transplanted: 3 };

const MatchSteps = ({ ui: { Icon }, match }) => {
  const done = REACHED[match.stage];
  const when = [match.approvedAt, match.surgery?.start, match.transplantedAt, match.nextFollowUp?.at];
  return (
    <ol aria-label="Your match, step by step" style={{ listStyle: 'none', display: 'flex', margin: 0, padding: '8px 0 4px' }}>
      {STEPS.map((label, i) => {
        const state = i < done ? 'done' : i === done ? 'current' : 'todo';
        return (
          <li key={label} aria-current={state === 'current' ? 'step' : undefined} style={{ flex: 1, position: 'relative', textAlign: 'center', minWidth: 0 }}>
            {i > 0 && <span aria-hidden="true" style={{ position: 'absolute', top: '15px', right: '50%', width: '100%', height: '2px', background: i <= done ? 'var(--accent)' : 'var(--border)' }} />}
            <span style={{
              position: 'relative', zIndex: 1, width: '32px', height: '32px', borderRadius: '50%', margin: '0 auto 8px', display: 'flex', alignItems: 'center', justifyContent: 'center', fontSize: '13px', fontWeight: 700,
              background: state === 'done' ? 'var(--accent)' : state === 'current' ? 'var(--primary)' : 'var(--surface3)', color: state === 'todo' ? 'var(--text3)' : '#fff',
            }}>
              {state === 'done' ? <Icon name="check" size={16} /> : i + 1}
            </span>
            <div style={{ fontSize: '12px', fontWeight: 600, padding: '0 4px', lineHeight: 1.35, color: state === 'todo' ? 'var(--text3)' : 'var(--text1)' }}>{label}</div>
            <div style={{ fontSize: '11px', color: 'var(--text3)', marginTop: '2px' }}>
              {when[i] ? new Date(when[i]).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }) : state === 'current' ? (match.stage === 'in_surgery' ? 'Under way' : 'Next') : ' '}
            </div>
          </li>
        );
      })}
    </ol>
  );
};

const WhatToDo = ({ ui: { Section, Icon }, match, hospital, hospitalName }) => {
  const tel = hospital?.phone && hospital.phone.replace(/[^+\d]/g, '');
  const steps = [
    ['phone', 'Keep your phone on, charged and with you', `${hospitalName} will call you with the next steps.`],
    ['file', 'Ask before you eat or drink', 'Your hospital will tell you when to stop. Do not stop your medicines unless they say so.'],
    ['bag', 'Take your bag and papers', 'CNIC, recent reports, your medicines list and a change of clothes.'],
    match.stage === 'surgery'
      ? ['route', 'Plan to arrive early', 'Your hospital will tell you when to come in. It is usually well before the surgery time.']
      : ['route', 'Stay close to home', 'Do not travel until your hospital has given you a surgery date.'],
    ['alert', 'If you feel unwell, call straight away', 'A fever or infection can change the plan, so your team needs to know.'],
  ];
  return (
    <Section title="What to do now" icon="list" action={(tel && (
      <a className="btn btn-primary btn-sm" href={`tel:${tel}`} style={{ display: 'inline-flex', alignItems: 'center', gap: '6px' }}>
        <Icon name="phone" size={14} /> Call {hospital.phone}
      </a>
    )) || (hospital?.email && (
      <a className="btn btn-outline btn-sm" href={`mailto:${hospital.email}`} style={{ display: 'inline-flex', alignItems: 'center', gap: '6px' }}>
        <Icon name="mail" size={14} /> Email {hospitalName}
      </a>
    ))}>
      <ul style={{ listStyle: 'none', margin: 0, padding: 0 }}>
        {steps.map(([icon, head, body]) => (
          <li key={head} style={{ display: 'flex', gap: '12px', padding: '9px 0', borderTop: '1px solid var(--border)' }}>
            <Icon name={icon} size={16} color="var(--primary)" style={{ marginTop: '3px' }} />
            <div style={{ fontSize: '13px', lineHeight: 1.55 }}>
              <div style={{ fontWeight: 600, color: 'var(--text1)' }}>{head}</div>
              <div style={{ color: 'var(--text2)' }}>{body}</div>
            </div>
          </li>
        ))}
      </ul>
    </Section>
  );
};

/** `patient` is the child's name on a guardian account, otherwise null. */
const MatchStatus = ({ ui, match, patient, hospital, hospitalName, onChanged }) => {
  const { NextStep, Section } = ui;
  const [busy, setBusy] = useState(false);
  const [declining, setDeclining] = useState(false);
  const organ = match.organ ? formatOrgan(match.organ).toLowerCase() : 'organ';

  const answer = async (body) => {
    setBusy(true);
    try {
      const res = await respondToMyMatchViaAPI(body);
      toast(res.message, 'success');
      setDeclining(false);
      onChanged();
    } catch (e) {
      toast(e.message, 'error');
    } finally {
      setBusy(false);
    }
  };

  if (match.stage === 'fell_through') {
    return (
      <NextStep tone="neutral" icon="heart" eyebrow={`Update, ${day(match.endedAt)}`} title={`This ${organ} match did not go ahead`}>
        We know this is hard news. {patient ? `${patient} is` : 'You are'} still on the waiting list, the waiting time still counts,
        and another match can be offered. {hospitalName} can explain what happened.
      </NextStep>
    );
  }

  const steps = <Section title={patient ? `${patient}'s match` : 'Your match'} icon="heart"><MatchSteps ui={ui} match={match} /></Section>;

  if (match.stage === 'transplanted') {
    return (
      <>
        <NextStep tone="success" icon="check" eyebrow="Transplant recorded" title={`${patient ? `${patient}'s` : 'Your'} ${organ} transplant was recorded on ${day(match.transplantedAt)}`}>
          {match.nextFollowUp
            ? <>Next follow-up visit: <strong>{dayAndTime(match.nextFollowUp.at)}</strong>{match.nextFollowUp.place ? `, ${match.nextFollowUp.place}` : ''}. </>
            : `${hospitalName} will contact you about follow-up visits. `}
          Keep taking the medicines exactly as prescribed, and call your hospital if anything feels wrong.
        </NextStep>
        {steps}
      </>
    );
  }

  if (match.stage === 'in_surgery') {
    return (
      <>
        <NextStep icon="heart" eyebrow="Surgery under way" title={`${patient ? `${patient}'s` : 'Your'} ${organ} transplant has started`}>
          {hospitalName} will speak to the family when it is over.
        </NextStep>
        {steps}
      </>
    );
  }

  const booked = match.stage === 'surgery' && match.surgery;
  const ready = match.response === 'ready';
  const cannot = match.response === 'cannot_come';
  const title = booked
    ? `${patient ? `${patient}'s` : 'Your'} surgery is booked for ${dayAndTime(match.surgery.start)}`
    : `A ${organ} match has been approved for ${patient || 'you'}`;

  return (
    <>
      <NextStep tone={ready ? 'success' : cannot ? 'danger' : 'warning'} icon={ready ? 'check' : cannot ? 'alert' : 'bell'}
        eyebrow={ready ? 'Your hospital knows you are ready' : cannot ? 'You said you cannot come' : 'Please answer now'}
        title={title}
        actions={<>
          {!ready && (
            <button className="btn btn-primary" onClick={() => answer({ response: 'ready' })} disabled={busy}>
              {busy ? 'Sending…' : cannot ? 'I can come after all' : "I've seen this, I'm ready"}
            </button>
          )}
          {!cannot && (
            <button className={ready ? 'btn btn-ghost btn-sm' : 'btn btn-outline'} onClick={() => setDeclining(true)} disabled={busy}>
              {ready ? "Something changed, I can't come" : "I can't come"}
            </button>
          )}
        </>}>
        {booked && <div>{match.surgery.place ? <>At <strong>{match.surgery.place}</strong>. </> : `${hospitalName} will tell you where to come. `}</div>}
        {ready ? `${hospitalName} will call you with the next steps. Keep your phone with you.`
          : cannot ? `${hospitalName} has been told and will phone you. If you can, call them now.`
            : `An organ stays usable for only a short time, so ${hospitalName} needs to know that you have seen this.`}
      </NextStep>
      {steps}
      <WhatToDo ui={ui} match={match} hospital={hospital} hospitalName={hospitalName} />
      {declining && <CannotComeModal ui={ui} hospitalName={hospitalName} busy={busy} onClose={() => setDeclining(false)} onSend={answer} />}
    </>
  );
};

/** The same facts as the card, as [label, value] rows for the PDF report. */
export const matchReportRows = (match) => {
  if (!match) return [];
  const status = {
    approved: 'Match approved, waiting for a surgery date',
    surgery: 'Match approved, surgery booked',
    in_surgery: 'Surgery under way',
    transplanted: 'Transplant completed',
    fell_through: 'The last match did not go ahead. Still on the waiting list.',
  }[match.stage];
  return [
    ['Status', status],
    ['Organ', match.organ && formatOrgan(match.organ)],
    ['Match Approved', day(match.approvedAt)],
    ['Patient Reply', { ready: `Ready, ${day(match.respondedAt)}`, cannot_come: `Cannot come, ${day(match.respondedAt)}` }[match.response]],
    ['Surgery', match.surgery && `${dayAndTime(match.surgery.start)}${match.surgery.place ? `, ${match.surgery.place}` : ''}`],
    ['Transplant Recorded', day(match.transplantedAt)],
    ['Next Follow-up', match.nextFollowUp && dayAndTime(match.nextFollowUp.at)],
    ['Match Ended', day(match.endedAt)],
  ];
};

export default MatchStatus;
