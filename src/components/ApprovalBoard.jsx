import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
  adminConfirmCaseViaAPI,
  doctorApproveCaseViaAPI,
  getApprovalMetricsViaAPI,
  getApprovalViaAPI,
  getApprovalsViaAPI,
  rejectCaseViaAPI,
  respondToOfferViaAPI,
  setApprovalChecklistItemViaAPI,
  setApprovalModeViaAPI,
} from '../utils/api';
import { toast } from '../utils/toast';
import { firstTextError } from '../utils/validation';
import HelpPanel from './HelpPanel';
import Pagination, { usePagination } from './Pagination';
import { CheckedArea } from './CheckedField';
import PatientContact, { ContactBadge } from './PatientContact';

const STAGE_META = {
  checklist: { label: 'Verification',   color: '#e8900a', hint: 'Checklist in progress' },
  offer:     { label: 'Offer Pending',  color: '#0d7f8c', hint: 'Awaiting the receiving hospital’s decision' },
  doctor:    { label: 'Doctor Review',  color: '#7c5cbf', hint: 'Awaiting clinical sign-off' },
  admin:     { label: 'Final Sign-off', color: '#1a5c9e', hint: 'Awaiting admin confirmation' },
  approved:  { label: 'Approved',       color: '#0eb07a', hint: 'Cleared for transplant' },
  rejected:  { label: 'Rejected',       color: '#c5371f', hint: 'Closed — not cleared by the procuring hospital' },
  released:  { label: 'Released',       color: '#8a6d3b', hint: 'Approved, then given up — organ passed on' },
  declined:  { label: 'Offer Declined', color: '#8a6d3b', hint: 'Receiving hospital declined — organ re-offered' },
};

const FILTERS = [
  // First chip is the actionable queue: cases where the ball is in THIS
  // hospital's court, on either side of the offer.
  { id: 'awaiting_us', label: 'Needs You' },
  // Approved, but the patient has not been reached or says they cannot come.
  { id: 'patient',     label: 'Reach Patient' },
  { id: 'open',        label: 'All Open' },
  { id: 'checklist',   label: 'Verification' },
  { id: 'offer',       label: 'Offer Pending' },
  { id: 'doctor',      label: 'Doctor Review' },
  { id: 'admin',       label: 'Final Sign-off' },
  { id: 'approved',    label: 'Approved' },
  { id: 'released',    label: 'Released' },
  { id: 'declined',    label: 'Declined' },
  { id: 'rejected',    label: 'Rejected' },
];

/** Human-readable duration. Seconds are only useful under a minute. */
const humanDuration = (secs) => {
  if (secs === null || secs === undefined) return '—';
  if (secs < 60) return `${secs}s`;
  const m = Math.floor(secs / 60);
  if (m < 60) return `${m}m`;
  const h = Math.floor(m / 60);
  if (h < 24) return `${h}h ${m % 60}m`;
  return `${Math.floor(h / 24)}d ${h % 24}h`;
};

/**
 * A donor or recipient cell. Across a hospital boundary the server sends `label`
 * as a match code and `name` as null, so the UI shows the code in a muted,
 * monospaced style rather than an empty cell - the absence is deliberate and
 * should look deliberate.
 */
const Party = ({ p }) => {
  if (!p) return <span style={{ color: 'var(--text3)' }}>—</span>;
  if (!p.withheld) return <span>{p.label || p.name}</span>;

  return (
    <span
      title="Identity withheld - this patient belongs to another hospital"
      style={{ fontFamily: 'ui-monospace, monospace', fontSize: '11.5px', color: 'var(--text3)' }}
    >
      {p.label} · withheld
    </span>
  );
};

/** Which side of the offer this hospital is on. */
const SideChip = ({ c }) => {
  if (!c.is_cross_hospital) {
    return <span style={{ fontSize: '11px', color: 'var(--text3)' }}>Internal</span>;
  }
  const receiving = c.side === 'recipient';
  return (
    <span style={{
      fontSize: '10.5px', fontWeight: '700', padding: '2px 7px', borderRadius: '10px',
      background: receiving ? '#e6f4f6' : '#eef2f8',
      color: receiving ? '#0d7f8c' : '#1a5c9e',
      border: `1px solid ${receiving ? '#bfe0e5' : '#ccd9ec'}`,
      whiteSpace: 'nowrap',
    }}>
      {receiving ? 'Receiving' : 'Procuring'}
    </span>
  );
};

const StageBadge = ({ stage }) => {
  const m = STAGE_META[stage] || { label: stage, color: 'var(--text3)' };
  return (
    <span style={{
      padding: '2px 9px', borderRadius: '10px', fontSize: '11px', fontWeight: '600',
      background: `${m.color}1e`, color: m.color, whiteSpace: 'nowrap',
    }}>
      {m.label}
    </span>
  );
};

const SummaryCard = ({ label, value, sub, accent }) => (
  <div className="card" style={{ padding: '12px 14px' }}>
    <div style={{ fontSize: '11px', color: 'var(--text3)', textTransform: 'uppercase', letterSpacing: '0.4px' }}>{label}</div>
    <div style={{ fontSize: '20px', fontWeight: '700', marginTop: '4px', color: accent || 'var(--text1)' }}>{value}</div>
    {sub && <div style={{ fontSize: '11px', color: 'var(--text3)', marginTop: '2px' }}>{sub}</div>}
  </div>
);

/**
 * Module 7 — Hospital Approval Board.
 *
 * The gate between "the engine picked someone" and "we are going to transplant".
 * Every rule shown here (checklist completeness, doctor-then-admin ordering, the
 * conflict-of-interest block) is enforced by the API; the UI mirrors it so the
 * reason an action is unavailable is visible before you click, not after.
 */
const ApprovalBoard = ({ currentUser }) => {
  const [filter, setFilter] = useState('awaiting_us');
  const [board, setBoard] = useState({ data: [], counts: {}, awaiting_us: 0, read_only: false });
  const [metrics, setMetrics] = useState(null);
  const [metricsLoaded, setMetricsLoaded] = useState(false);
  const [loading, setLoading] = useState(true);
  const [selected, setSelected] = useState(null);   // full case detail
  const [busy, setBusy] = useState(false);
  const [notes, setNotes] = useState('');
  const [rejectOpen, setRejectOpen] = useState(false);
  const [rejectReason, setRejectReason] = useState('');
  const [offerOpen, setOfferOpen] = useState(false);
  const [offerReason, setOfferReason] = useState('');
  // Super admins supervise the network and are served aggregate figures only -
  // the case list carries named patients and clinical detail they have no
  // purpose for. The API enforces this; the UI just avoids asking.
  const supervisorOnly = currentUser?.role === 'super_admin';
  const [tab, setTab] = useState(supervisorOnly ? 'performance' : 'board');

  const role = currentUser?.role;
  const isDoctor = role === 'doctor';
  const isAdminSide = role === 'hospital' || role === 'admin';
  // Role-level capability. Per-CASE authority also depends on which side of the
  // offer this hospital is on, which only the server can say - so each case
  // carries can_act / can_answer_offer and the UI defers to those.
  const readOnly = board.read_only || (!isDoctor && !isAdminSide);

  const latestLoad = useRef(0);
  const load = useCallback(async () => {
    if (supervisorOnly) { setLoading(false); return; }
    // Only the newest request may fill the table: a slower answer for the
    // previous filter must not replace the list now on screen.
    const mine = ++latestLoad.current;
    setLoading(true);
    try {
      const next = await getApprovalsViaAPI({ stage: filter, limit: 100 });
      if (mine === latestLoad.current) setBoard(next);
    } catch (e) {
      if (mine === latestLoad.current) toast(e.message, 'error');
    } finally {
      if (mine === latestLoad.current) setLoading(false);
    }
  }, [filter, supervisorOnly]);

  useEffect(() => { load(); }, [load]);

  // Metrics power the Performance tab only, so they are fetched when that tab is
  // first opened rather than on every board load. The backend runs on PHP's
  // single-threaded dev server, where one avoidable request delays every other
  // one on the page — so not asking for data nobody is looking at is the single
  // cheapest speed-up available here.
  useEffect(() => {
    if (tab !== 'performance' || metricsLoaded) return;
    let cancelled = false;
    getApprovalMetricsViaAPI()
      .then(m => { if (!cancelled) { setMetrics(m); setMetricsLoaded(true); } })
      .catch(e => toast(e.message, 'error'));
    return () => { cancelled = true; };
  }, [tab, metricsLoaded]);

  // A completed approval changes the timings, so let the next visit refetch.
  const invalidateMetrics = () => setMetricsLoaded(false);

  // Free-text fields must be written in words; the server enforces the same rule.
  const textOk = (value, label, opts) => {
    const err = firstTextError([[value, label, { max: 2000, ...opts }]]);
    if (err) toast(err, 'error');
    return !err;
  };

  const openCase = async (id) => {
    try {
      const r = await getApprovalViaAPI(id);
      setSelected(r.data);
      setNotes('');
      setRejectOpen(false);
      setRejectReason('');
    } catch (e) {
      toast(e.message, 'error');
    }
  };

  /**
   * Ticking a checklist item applies immediately, then reconciles with the server.
   *
   * These are controlled checkboxes, so without an optimistic update the box does
   * not move until the round trip completes — which reads as a broken control and
   * invites repeat clicking. The local edit recomputes the same gate the server
   * enforces (all required items ticked), so the approve button enables at the
   * same instant the box does. Any failure rolls the whole panel back.
   *
   * Deliberately does not set `busy`: the checkboxes stay live so several items
   * can be ticked in a row without waiting on each other.
   */
  const toggleChecklistItem = async (key, checked) => {
    const previous = selected;

    setSelected(s => {
      const checklist = s.checklist.map(i => i.key === key ? {
        ...i,
        checked,
        checked_by: checked ? (currentUser?.name ?? null) : null,
        checked_at: checked ? new Date().toISOString() : null,
      } : i);
      const required = checklist.filter(i => i.required);
      return {
        ...s,
        checklist,
        checklist_done: required.filter(i => i.checked).length,
        checklist_complete: required.every(i => i.checked),
      };
    });

    try {
      const r = await setApprovalChecklistItemViaAPI(previous.id, key, checked);
      setSelected(r.data);
      load();
    } catch (e) {
      setSelected(previous);
      toast(e.message, 'error');
    }
  };

  /** Every mutation returns the refreshed case, so the panel updates without a refetch. */
  const act = async (fn, successMsg) => {
    setBusy(true);
    try {
      const r = await fn();
      setSelected(r.data);
      if (successMsg) toast(successMsg, 'success');
      load();
      invalidateMetrics();
      return true;
    } catch (e) {
      toast(e.message, 'error');
      return false;
    } finally {
      setBusy(false);
    }
  };

  const { page, setPage, totalPages, total, pageSize, slice } = usePagination(board.data || [], 12);

  const counts = board.counts || {};
  const openCount = (counts.checklist || 0) + (counts.offer || 0) + (counts.doctor || 0) + (counts.admin || 0);
  // Supplied by the API: offers waiting on us as the receiving centre, plus our
  // own donor-side work. Not derivable from the stage counts alone, because an
  // 'offer' case is actionable for one side and merely pending for the other.
  const awaitingUs = board.awaiting_us || 0;

  return (
    <div>
      <div style={{
        background: 'linear-gradient(135deg, #1a5c9e 0%, #2f7fd1 100%)',
        color: 'white', padding: '16px 20px', borderRadius: 'var(--radius)', marginBottom: '16px',
      }}>
        <div style={{ fontSize: '16px', fontWeight: '700' }}>🩺 Hospital Approval Board</div>
        <div style={{ fontSize: '12px', opacity: 0.9, marginTop: '3px' }}>
          Structured governance between allocation and transplant · checklist-gated, sequential sign-off, timed
        </div>
      </div>

      <HelpPanel title="How the Approval Board works">
        <p><strong>What this page is for:</strong> the Allocation Engine decides <em>who</em> an organ should go to. This board decides whether that match is actually cleared to proceed. A confirmed allocation is a recommendation; an approved case is a commitment.</p>

        <p style={{ marginTop: '8px' }}><strong>The four rules it enforces:</strong></p>
        <ul style={{ marginTop: '4px', paddingLeft: '20px' }}>
          <li><strong>Checklist gate</strong> — every required verification item must be ticked before any approve button becomes usable. The server refuses the action too, so this cannot be bypassed by the UI.</li>
          <li><strong>Sequential sign-off</strong> — a doctor records the clinical sign-off first, then the hospital admin gives final confirmation. An admin cannot confirm a case the doctor has not signed. The same person cannot supply both signatures.</li>
          <li><strong>Notification</strong> — the moment a case is approved or rejected, both the recipient and the donor are notified in-app and by email. These notices are marked persistent, so the nightly feed cleanup leaves them alone.</li>
          <li><strong>Timing</strong> — the clock starts at allocation and stops at approval. Those durations feed the hospital comparison in the Performance tab.</li>
          <li><strong>Reaching the patient</strong> — after approval the patient is asked to answer on their dashboard. If they stay silent, their hospital is alerted to phone them. Record every call on the case; <em>Reach Patient</em> lists everyone still to be reached, or who said they cannot come.</li>
          <li><strong>Releasing the organ</strong> — if the patient says no, cannot be reached or is not fit for surgery, <em>Release organ to next patient</em> cancels the booking, keeps the patient on the waiting list and opens a new case for the next suitable patient. The organ's cold clock keeps running. It is always a person's decision, never automatic.</li>
        </ul>

        <p style={{ marginTop: '8px' }}><strong>Single vs. dual approval:</strong> dual (doctor + admin) is the default. A hospital or hospital admin can switch an individual case to single sign-off using the <em>Approval mode</em> toggle — useful where no doctor account is attached to the hospital. The toggle locks once a doctor has signed.</p>

        <p style={{ marginTop: '8px' }}><strong>Unticking matters:</strong> removing a required item from a case that already reached a sign-off stage walks the case back to Verification and clears the doctor's signature. An approval cannot rest on evidence that has since been withdrawn.</p>

        <p style={{ marginTop: '8px', color: 'var(--text3)', fontSize: '12px' }}>Super admins and auditors see every hospital's board read-only — oversight without the ability to approve, which is what keeps the cross-hospital comparison honest.</p>
      </HelpPanel>

      {/* Tabs */}
      <div style={{ display: 'flex', gap: '6px', marginBottom: '12px', borderBottom: '1px solid var(--border)' }}>
        {[
          ...(supervisorOnly ? [] : [{ id: 'board', label: `📋 Board${openCount ? ` (${openCount})` : ''}` }]),
          { id: 'performance', label: '⏱ Performance' },
        ].map(t => (
          <button
            key={t.id}
            onClick={() => setTab(t.id)}
            style={{
              padding: '8px 14px', border: 'none', background: 'transparent', cursor: 'pointer',
              fontSize: '13px', fontWeight: tab === t.id ? '700' : '500',
              color: tab === t.id ? 'var(--accent)' : 'var(--text2)',
              borderBottom: tab === t.id ? '2px solid var(--accent)' : '2px solid transparent',
              marginBottom: '-1px',
            }}
          >
            {t.label}
          </button>
        ))}
        <div style={{ marginLeft: 'auto', alignSelf: 'center', fontSize: '12px', color: loading ? 'var(--accent)' : 'var(--text3)' }}>
          {supervisorOnly ? '👁 All hospitals' : loading ? '⏳ Loading…' : readOnly ? '👁 Read-only oversight view' : `✓ ${total} case${total === 1 ? '' : 's'}`}
        </div>
      </div>

      {supervisorOnly && (
        <div style={{
          padding: '10px 14px', borderRadius: '8px', marginBottom: '14px', fontSize: '12.5px',
          background: 'var(--surface2)', border: '1px solid var(--border)', color: 'var(--text2)',
        }}>
          👁 <strong>Network supervision view.</strong> You see aggregate performance across hospitals.
          Individual cases — patient names, verification checklists and clinical notes — stay with the
          treating hospital.
        </div>
      )}

      {tab === 'board' && !supervisorOnly && (
        <>
          <div style={{ display: 'flex', gap: '6px', marginBottom: '10px', flexWrap: 'wrap' }}>
            {FILTERS.map(f => {
              const n = f.id === 'awaiting_us' ? awaitingUs
                      : f.id === 'patient' ? (board.patients_to_reach || 0)
                      : f.id === 'open' ? openCount
                      : (counts[f.id] || 0);
              const active = filter === f.id;
              return (
                <button
                  key={f.id}
                  onClick={() => { setFilter(f.id); setPage(1); }}
                  style={{
                    padding: '5px 12px', borderRadius: '14px', fontSize: '12px', cursor: 'pointer',
                    border: `1px solid ${active ? 'var(--accent)' : 'var(--border)'}`,
                    background: active ? 'var(--accent)' : 'transparent',
                    color: active ? 'white' : 'var(--text2)',
                    fontWeight: active ? '600' : '500',
                  }}
                >
                  {f.label} ({n})
                </button>
              );
            })}
          </div>

          <div className="card" style={{ padding: 0, overflow: 'hidden' }}>
            <div className="table-wrap">
              <table style={{ fontSize: '12.5px' }}>
                <thead>
                  <tr>
                    <th>Case</th>
                    <th>Organ</th>
                    <th>Recipient</th>
                    <th>Donor</th>
                    <th>Counterparty</th>
                    <th>Your Side</th>
                    {board.read_only && <th>Hospital</th>}
                    <th>Checklist</th>
                    <th>Stage</th>
                    <th>Elapsed</th>
                  </tr>
                </thead>
                <tbody>
                  {slice.length === 0 && (
                    <tr>
                      <td colSpan={board.read_only ? 10 : 9} style={{ textAlign: 'center', padding: '28px', color: 'var(--text3)', fontSize: '13px' }}>
                        {loading ? 'Loading…' : 'No cases in this view.'}
                      </td>
                    </tr>
                  )}
                  {slice.map(c => {
                    const done = c.checklist_done, tot = c.checklist_total;
                    const pct = tot ? Math.round((done / tot) * 100) : 0;
                    return (
                      <tr
                        key={c.id}
                        onClick={() => openCase(c.id)}
                        style={{ cursor: 'pointer', background: selected?.id === c.id ? 'var(--surface2)' : undefined }}
                      >
                        <td style={{ fontWeight: '600' }}>#{c.id}</td>
                        <td style={{ textTransform: 'capitalize' }}>{c.organ || '—'}</td>
                        <td><Party p={c.recipient} /></td>
                        <td><Party p={c.donor} /></td>
                        <td style={{ fontSize: '11.5px', color: 'var(--text2)' }}>
                          {c.is_cross_hospital
                            ? (c.side === 'recipient' ? c.hospital_name : c.recipient_hospital_name) || '—'
                            : '—'}
                        </td>
                        <td><SideChip c={c} /></td>
                        {board.read_only && <td>{c.hospital_name || '—'}</td>}
                        <td>
                          <div style={{ display: 'flex', alignItems: 'center', gap: '6px' }}>
                            <div style={{ width: '54px', height: '5px', background: 'var(--border)', borderRadius: '3px', overflow: 'hidden' }}>
                              <div style={{ width: `${pct}%`, height: '100%', background: pct === 100 ? '#0eb07a' : '#e8900a' }} />
                            </div>
                            <span style={{ fontSize: '11px', color: 'var(--text3)' }}>{done}/{tot}</span>
                          </div>
                        </td>
                        <td><StageBadge stage={c.released ? 'released' : c.stage} /> {!c.released && <ContactBadge contact={c.patient_contact} />}</td>
                        <td style={{ fontSize: '12px', color: 'var(--text2)' }}>{humanDuration(c.elapsed_seconds)}</td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          </div>

          {totalPages > 1 && (
            <Pagination page={page} setPage={setPage} totalPages={totalPages} total={total} pageSize={pageSize} label="cases" />
          )}

          {selected && (
            <CaseDetail
              c={selected}
              busy={busy}
              readOnly={readOnly}
              isDoctor={isDoctor}
              isAdminSide={isAdminSide}
              notes={notes}
              setNotes={setNotes}
              rejectOpen={rejectOpen}
              setRejectOpen={setRejectOpen}
              rejectReason={rejectReason}
              setRejectReason={setRejectReason}
              offerOpen={offerOpen}
              setOfferOpen={setOfferOpen}
              offerReason={offerReason}
              setOfferReason={setOfferReason}
              onClose={() => setSelected(null)}
              onContactUpdated={(updated) => { setSelected(updated); load(); }}
              onToggleItem={toggleChecklistItem}
              onSetMode={(v) => act(() => setApprovalModeViaAPI(selected.id, v), v ? 'Dual sign-off required' : 'Switched to single sign-off')}
              onDoctorApprove={() => textOk(notes, 'Notes') && act(() => doctorApproveCaseViaAPI(selected.id, notes), 'Clinical sign-off recorded')}
              onAdminConfirm={() => textOk(notes, 'Notes') && act(() => adminConfirmCaseViaAPI(selected.id, notes), 'Case approved — donor and recipient notified')}
              onReject={async () => {
                if (!textOk(rejectReason, 'Rejection reason', { required: true })) return;
                const ok = await act(() => rejectCaseViaAPI(selected.id, rejectReason), 'Case rejected — donor and recipient notified');
                if (ok) { setRejectOpen(false); setRejectReason(''); }
              }}
              onRespondOffer={async (accept) => {
                // The API's own message is used verbatim on success: only the
                // server knows whether a decline found a next candidate, and
                // guessing here would risk telling the user the organ was passed
                // on when it was not.
                if (!(accept ? textOk(notes, 'Notes') : textOk(offerReason, 'Reason for declining', { required: true }))) return;
                let apiMessage = null;
                const ok = await act(async () => {
                  const r = await respondToOfferViaAPI(
                    selected.id, accept,
                    accept ? { notes } : { reason: offerReason },
                  );
                  apiMessage = r?.message || null;
                  return r;
                }, accept ? 'Offer accepted' : 'Offer declined');
                if (ok) {
                  if (apiMessage) toast.success(apiMessage);
                  setOfferOpen(false);
                  setOfferReason('');
                }
              }}
            />
          )}
        </>
      )}

      {tab === 'performance' && <PerformanceTab metrics={metrics} loading={loading} />}
    </div>
  );
};

/** Detail panel: checklist, stage trail, and whichever action this role may take. */
const CaseDetail = ({
  c, busy, readOnly, isDoctor, isAdminSide, notes, setNotes,
  rejectOpen, setRejectOpen, rejectReason, setRejectReason,
  offerOpen, setOfferOpen, offerReason, setOfferReason,
  onClose, onContactUpdated, onToggleItem, onSetMode, onDoctorApprove, onAdminConfirm, onReject, onRespondOffer,
}) => {
  const outstanding = (c.checklist || []).filter(i => i.required && !i.checked).length;
  const gateOpen = c.checklist_complete;
  const terminal = ['approved', 'rejected', 'declined'].includes(c.stage);

  // Which side of the offer we are. The server decides; these mirror its answer
  // so no button is shown that the API would refuse.
  const receiving = c.side === 'recipient';
  const canAnswerOffer = c.can_answer_offer && (isAdminSide || isDoctor);
  // The donor side owns the checklist and the sign-offs; the receiving side owns
  // only the offer answer.
  const donorSideLocked = readOnly || terminal || receiving;

  // Which button, if any, this user could press right now — and if not, why not.
  const doctorTurn = c.requires_multi_user && c.stage === 'doctor';
  const adminTurn  = c.stage === 'admin' || (!c.requires_multi_user && c.stage === 'checklist' && gateOpen);

  const blockedReason = () => {
    if (terminal) return null;
    if (receiving) {
      return canAnswerOffer
        ? null
        : 'The procuring hospital is still completing its verification checklist. You will be asked to accept or decline once it is done.';
    }
    if (!gateOpen) return `${outstanding} required checklist item${outstanding === 1 ? '' : 's'} still outstanding.`;
    if (c.stage === 'offer') {
      return `Offered to ${c.recipient_hospital_name || 'the receiving hospital'}, which holds the recipient's record. Sign-off cannot proceed until they accept.`;
    }
    if (isDoctor && !doctorTurn) return 'This case is waiting on the hospital admin, not clinical review.';
    if (isAdminSide && !adminTurn) return 'This case is waiting on clinical sign-off from a doctor.';
    if (!isDoctor && !isAdminSide) return 'Your role can view this case but not act on it.';
    return null;
  };
  const blocked = blockedReason();

  const minReason = 20;

  return (
    <div className="card" style={{ marginTop: '14px' }}>
      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', marginBottom: '12px' }}>
        <div>
          <div style={{ fontSize: '15px', fontWeight: '700' }}>
            Case #{c.id} · <span style={{ textTransform: 'capitalize' }}>{c.organ || 'organ'}</span> <StageBadge stage={c.released ? 'released' : c.stage} />
          </div>
          <div style={{ fontSize: '12px', color: 'var(--text3)', marginTop: '3px' }}>
            {c.recipient?.name || '—'} (recipient) ← {c.donor?.name || '—'} (donor)
            {c.decision?.was_override && (
              <span style={{ marginLeft: '8px', color: '#e8900a', fontWeight: '600' }}>
                ⚠ rank-{c.decision.selected_rank} override
              </span>
            )}
          </div>
        </div>
        <button className="btn btn-outline" onClick={onClose} style={{ padding: '4px 10px', fontSize: '12px' }}>✕ Close</button>
      </div>

      {c.decision?.was_override && c.decision.override_reason && (
        <div style={{
          padding: '8px 12px', background: '#fff8ec', border: '1px solid #f0d9a8',
          borderRadius: '6px', fontSize: '12px', marginBottom: '12px', color: '#7a5610',
        }}>
          <strong>Override justification from allocation:</strong> {c.decision.override_reason}
        </div>
      )}

      <PatientContact key={c.id} c={c} canWrite={isDoctor || isAdminSide} onUpdated={onContactUpdated} />

      <div className="stack-sm" style={{ display: 'grid', gridTemplateColumns: '1.5fr 1fr', gap: '16px' }}>
        {/* Checklist */}
        <div>
          <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '8px' }}>
            <div style={{ fontSize: '13px', fontWeight: '700' }}>Verification checklist</div>
            <div style={{ fontSize: '12px', color: gateOpen ? '#0eb07a' : '#e8900a', fontWeight: '600' }}>
              {gateOpen ? '✓ Complete' : `${outstanding} required outstanding`}
            </div>
          </div>

          <div style={{ display: 'flex', flexDirection: 'column', gap: '5px' }}>
            {(c.checklist || []).map(item => (
              <label
                key={item.key}
                style={{
                  display: 'flex', alignItems: 'flex-start', gap: '9px', padding: '7px 10px',
                  border: '1px solid var(--border)', borderRadius: '6px', fontSize: '12.5px',
                  cursor: donorSideLocked ? 'default' : 'pointer',
                  background: item.checked ? '#f2fbf7' : 'transparent',
                  opacity: donorSideLocked ? 0.85 : 1,
                }}
              >
                <input
                  type="checkbox"
                  checked={!!item.checked}
                  disabled={donorSideLocked}
                  onChange={e => onToggleItem(item.key, e.target.checked)}
                  style={{ marginTop: '2px' }}
                />
                <span style={{ flex: 1 }}>
                  {item.label}
                  {!item.required && <span style={{ color: 'var(--text3)', fontSize: '11px' }}> (optional)</span>}
                  {item.checked && item.checked_by && (
                    <div style={{ fontSize: '11px', color: 'var(--text3)', marginTop: '1px' }}>
                      ✓ {item.checked_by}
                      {item.checked_at ? ` · ${new Date(item.checked_at).toLocaleString()}` : ''}
                    </div>
                  )}
                </span>
              </label>
            ))}
          </div>
        </div>

        {/* Stage trail + actions */}
        <div>
          <div style={{ fontSize: '13px', fontWeight: '700', marginBottom: '8px' }}>Sign-off trail</div>

          <div style={{ display: 'flex', flexDirection: 'column', gap: '7px', marginBottom: '14px' }}>
            <TrailStep
              n="1" title="Verification"
              done={gateOpen}
              detail={gateOpen ? 'All required items confirmed' : `${outstanding} outstanding`}
            />
            {c.requires_multi_user && (
              <TrailStep
                n="2" title="Doctor sign-off"
                done={!!c.doctor_approved_at}
                detail={c.doctor_approved_at ? [c.doctor, new Date(c.doctor_approved_at).toLocaleString()].filter(Boolean).join(' · ') : 'Pending'}
              />
            )}
            <TrailStep
              n={c.requires_multi_user ? '3' : '2'} title="Final confirmation"
              done={!!c.admin_confirmed_at}
              detail={c.admin_confirmed_at ? [c.admin, new Date(c.admin_confirmed_at).toLocaleString()].filter(Boolean).join(' · ') : 'Pending'}
            />
          </div>

          <div style={{ fontSize: '12px', color: 'var(--text3)', marginBottom: '12px' }}>
            Allocated {c.allocated_at ? new Date(c.allocated_at).toLocaleString() : '—'}
            <br />
            {c.approved_at
              ? <>Approved in <strong style={{ color: 'var(--text1)' }}>{humanDuration(c.approval_seconds)}</strong></>
              : <>Open for <strong style={{ color: 'var(--text1)' }}>{humanDuration(c.elapsed_seconds)}</strong></>}
          </div>

          {/* Approval mode — the procuring hospital's own workflow choice */}
          {!terminal && !readOnly && isAdminSide && !receiving && (
            <div style={{
              padding: '8px 10px', border: '1px solid var(--border)', borderRadius: '6px',
              marginBottom: '12px', fontSize: '12px',
            }}>
              <label style={{ display: 'flex', alignItems: 'center', gap: '8px', cursor: c.doctor_approved_at ? 'not-allowed' : 'pointer' }}>
                <input
                  type="checkbox"
                  checked={c.requires_multi_user}
                  disabled={busy || !!c.doctor_approved_at}
                  onChange={e => onSetMode(e.target.checked)}
                />
                <span>
                  Require dual sign-off (doctor + admin)
                  {c.doctor_approved_at && <div style={{ color: 'var(--text3)', fontSize: '11px' }}>Locked — doctor has signed</div>}
                </span>
              </label>
            </div>
          )}

          {terminal ? (
            <div style={{
              padding: '10px 12px', borderRadius: '6px', fontSize: '12.5px',
              background: c.stage === 'approved' ? '#f2fbf7' : c.released || c.stage === 'declined' ? '#fdf9f0' : '#fdf3f1',
              border: `1px solid ${c.stage === 'approved' ? '#b8e6d2' : c.released || c.stage === 'declined' ? '#ead9b6' : '#f0c4bb'}`,
              color: c.stage === 'approved' ? '#0a6e4d' : c.released || c.stage === 'declined' ? '#7a5610' : '#8f2716',
            }}>
              {c.stage === 'approved' && <>✓ Approved. Donor and recipient have been notified.</>}
              {c.released && (
                <>
                  ↪ Released by {c.released.by || '—'} on {new Date(c.released.at).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })}.
                  <div style={{ marginTop: '4px', whiteSpace: 'pre-line' }}><strong>Reason:</strong> {c.rejection_reason}</div>
                  <div style={{ marginTop: '4px', fontSize: '11.5px' }}>
                    The patient stays on the waiting list.{c.side === 'donor' && (c.released.next_case_id
                      ? ` The organ was offered to the next patient, case #${c.released.next_case_id}.`
                      : ' The organ was not passed on automatically: run the allocation again, or record what happened to it in Organ Lifecycle.')}
                  </div>
                </>
              )}
              {c.stage === 'rejected' && !c.released && (
                <>✕ Rejected by {c.rejected_by || '—'}.<div style={{ marginTop: '4px' }}><strong>Reason:</strong> {c.rejection_reason}</div></>
              )}
              {c.stage === 'declined' && (
                <>
                  ↪ Offer declined by the receiving hospital.
                  <div style={{ marginTop: '4px' }}><strong>Reason:</strong> {c.offer_notes || '—'}</div>
                  <div style={{ marginTop: '4px', fontSize: '11.5px' }}>
                    The recipient stays on the waiting list. Where another suitable candidate
                    existed, the organ was offered on automatically.
                  </div>
                </>
              )}
            </div>
          ) : readOnly ? (
            <div style={{ fontSize: '12px', color: 'var(--text3)', fontStyle: 'italic' }}>
              👁 Oversight view — approval actions are disabled for your role.
            </div>
          ) : receiving ? (
            /* The receiving hospital's only action: answer the offer. It owns the
               patient's consent and fitness, not the procuring hospital's paperwork. */
            <>
              <div style={{
                padding: '10px 12px', borderRadius: '6px', fontSize: '12.5px', marginBottom: '10px',
                background: '#e9f6f8', border: '1px solid #bfe0e5', color: '#0b5d68',
              }}>
                <strong>Organ offered to your hospital.</strong>
                <div style={{ marginTop: '4px' }}>
                  {c.hospital_name || 'Another centre'} has matched a {c.organ || 'organ'} to your
                  patient {c.recipient?.label || ''}. Your hospital decides whether to accept it —
                  they cannot proceed without your answer.
                </div>
                <div style={{ marginTop: '5px', fontSize: '11.5px' }}>
                  Donor identity is not disclosed. Use the verification checklist for the
                  clinical facts you need.
                </div>
              </div>

              {blocked && (
                <div style={{
                  fontSize: '11.5px', color: '#8a6100', background: '#fff8ec',
                  border: '1px solid #f0d9a8', borderRadius: '5px', padding: '7px 9px', marginBottom: '8px',
                }}>
                  ⚠ {blocked}
                </div>
              )}

              {canAnswerOffer && (
                <>
                  <div style={{ display: 'flex', gap: '7px', flexWrap: 'wrap' }}>
                    <button
                      className="btn btn-primary"
                      disabled={busy}
                      onClick={() => onRespondOffer(true)}
                      style={{ fontSize: '12.5px' }}
                    >
                      {busy ? '…' : '✓ Accept offer'}
                    </button>
                    <button
                      className="btn btn-outline"
                      disabled={busy}
                      onClick={() => setOfferOpen(o => !o)}
                      style={{ fontSize: '12.5px', color: '#8a6d3b', borderColor: '#ead9b6' }}
                    >
                      ↪ Decline offer
                    </button>
                  </div>

                  {offerOpen && (
                    <div style={{ marginTop: '10px', padding: '10px', border: '1px solid #ead9b6', borderRadius: '6px', background: '#fdf9f0' }}>
                      <div style={{ fontSize: '12px', fontWeight: '600', marginBottom: '6px', color: '#7a5610' }}>
                        Why are you declining? (minimum {minReason} characters)
                      </div>
                      <CheckedArea label="Reason" min={minReason} max={2000}
                        className="form-input"
                        value={offerReason}
                        onChange={e => setOfferReason(e.target.value)}
                        rows={3}
                        placeholder="e.g. patient currently unfit for surgery, or has an active infection. Recorded permanently and sent to the procuring hospital."
                        style={{ width: '100%', fontSize: '12px', resize: 'vertical' }}
                        disabled={busy}
                      />
                      <div style={{ fontSize: '11px', color: 'var(--text3)', margin: '6px 0' }}>
                        Declining does not remove your patient from the waiting list. The organ
                        will be offered to the next-ranked candidate automatically.
                      </div>
                      <div style={{ display: 'flex', gap: '7px', alignItems: 'center' }}>
                        <button
                          className="btn btn-primary"
                          disabled={busy || offerReason.trim().length < minReason}
                          onClick={() => onRespondOffer(false)}
                          style={{ fontSize: '12.5px', background: '#8a6d3b', borderColor: '#8a6d3b' }}
                        >
                          {busy ? '…' : 'Confirm decline'}
                        </button>
                        <span style={{ fontSize: '11px', color: offerReason.trim().length < minReason ? '#c5371f' : 'var(--text3)' }}>
                          {offerReason.trim().length}/{minReason}
                        </span>
                      </div>
                    </div>
                  )}
                </>
              )}
            </>
          ) : (
            <>
              <CheckedArea label="Notes" max={2000}
                className="form-input"
                placeholder="Notes (optional) — recorded against your signature"
                value={notes}
                onChange={e => setNotes(e.target.value)}
                rows={2}
                style={{ width: '100%', marginBottom: '8px', fontSize: '12px', resize: 'vertical' }}
                disabled={busy}
              />

              {blocked && (
                <div style={{
                  fontSize: '11.5px', color: '#8a6100', background: '#fff8ec',
                  border: '1px solid #f0d9a8', borderRadius: '5px', padding: '7px 9px', marginBottom: '8px',
                }}>
                  ⚠ {blocked}
                </div>
              )}

              <div style={{ display: 'flex', gap: '7px', flexWrap: 'wrap' }}>
                {isDoctor && (
                  <button
                    className="btn btn-primary"
                    disabled={busy || !!blocked || !doctorTurn}
                    onClick={onDoctorApprove}
                    style={{ fontSize: '12.5px' }}
                  >
                    {busy ? '…' : '✓ Record clinical sign-off'}
                  </button>
                )}
                {isAdminSide && (
                  <button
                    className="btn btn-primary"
                    disabled={busy || !!blocked || !adminTurn}
                    onClick={onAdminConfirm}
                    style={{ fontSize: '12.5px' }}
                  >
                    {busy ? '…' : '✓ Confirm & approve'}
                  </button>
                )}
                <button
                  className="btn btn-outline"
                  disabled={busy}
                  onClick={() => setRejectOpen(o => !o)}
                  style={{ fontSize: '12.5px', color: '#c5371f', borderColor: '#e8b5ab' }}
                >
                  ✕ Reject case
                </button>
              </div>

              {rejectOpen && (
                <div style={{ marginTop: '10px', padding: '10px', border: '1px solid #e8b5ab', borderRadius: '6px', background: '#fdf7f6' }}>
                  <div style={{ fontSize: '12px', fontWeight: '600', marginBottom: '6px', color: '#8f2716' }}>
                    Rejection justification (minimum {minReason} characters)
                  </div>
                  <CheckedArea label="Reason" min={minReason} max={2000}
                    className="form-input"
                    value={rejectReason}
                    onChange={e => setRejectReason(e.target.value)}
                    rows={3}
                    placeholder="Explain why this match is not being cleared. This is recorded permanently and sent to the donor and recipient."
                    style={{ width: '100%', fontSize: '12px', resize: 'vertical' }}
                    disabled={busy}
                  />
                  <div style={{ display: 'flex', gap: '7px', alignItems: 'center', marginTop: '7px' }}>
                    <button
                      className="btn btn-primary"
                      disabled={busy || rejectReason.trim().length < minReason}
                      onClick={onReject}
                      style={{ fontSize: '12.5px', background: '#c5371f', borderColor: '#c5371f' }}
                    >
                      {busy ? '…' : 'Confirm rejection'}
                    </button>
                    <span style={{ fontSize: '11px', color: rejectReason.trim().length < minReason ? '#c5371f' : 'var(--text3)' }}>
                      {rejectReason.trim().length}/{minReason}
                    </span>
                  </div>
                </div>
              )}
            </>
          )}
        </div>
      </div>
    </div>
  );
};

const TrailStep = ({ n, title, done, detail }) => (
  <div style={{ display: 'flex', gap: '9px', alignItems: 'flex-start' }}>
    <div style={{
      width: '20px', height: '20px', borderRadius: '50%', flexShrink: 0,
      display: 'flex', alignItems: 'center', justifyContent: 'center',
      fontSize: '11px', fontWeight: '700',
      background: done ? '#0eb07a' : 'var(--border)',
      color: done ? 'white' : 'var(--text3)',
    }}>
      {done ? '✓' : n}
    </div>
    <div style={{ fontSize: '12px' }}>
      <div style={{ fontWeight: '600' }}>{title}</div>
      <div style={{ color: 'var(--text3)', fontSize: '11px' }}>{detail}</div>
    </div>
  </div>
);

/** 7.4 — approval time tracking and hospital performance comparison. */
const PerformanceTab = ({ metrics, loading }) => {
  const bars = useMemo(() => {
    if (!metrics?.hospitals?.length) return [];
    // Bars measure the hospital's OWN time, matching how the API ranks them.
    // Charting wall-clock while ranking on own time would put the bars in a
    // different order from the numbers beside them.
    const own = (h) => h.own_avg_seconds ?? h.avg_seconds;
    const max = Math.max(...metrics.hospitals.map(own), 1);
    return metrics.hospitals.map(h => ({ ...h, pct: Math.round((own(h) / max) * 100) }));
  }, [metrics]);

  if (loading) return <div className="card" style={{ padding: '28px', textAlign: 'center', color: 'var(--text3)' }}>Loading…</div>;
  if (!metrics) return null;

  const n = metrics.network;
  const mine = metrics.mine;

  if (!n.approved) {
    return (
      <div className="card" style={{ padding: '28px', textAlign: 'center', color: 'var(--text3)', fontSize: '13px' }}>
        No cases have been approved yet — timing data appears here once the first case clears the board.
      </div>
    );
  }

  return (
    <>
      <div className="pairs-sm" style={{ display: 'grid', gridTemplateColumns: 'repeat(4, 1fr)', gap: '10px', marginBottom: '14px' }}>
        <SummaryCard label="Cases Approved" value={n.approved} sub={`across ${n.hospitals} hospital${n.hospitals === 1 ? '' : 's'}`} />
        <SummaryCard label="Network Median" value={humanDuration(n.median_seconds)} sub="allocation → approval" />
        <SummaryCard
          label="Cross-Hospital"
          value={n.total_cases ? `${Math.round((n.cross_hospital / n.total_cases) * 100)}%` : '—'}
          sub={`${n.cross_hospital ?? 0} of ${n.total_cases ?? 0} cases`}
        />
        {mine
          ? <SummaryCard
              label="Your Average"
              value={humanDuration(mine.own_avg_seconds ?? mine.avg_seconds)}
              sub={mine.offer_wait_avg
                ? `rank ${mine.rank} of ${n.hospitals} · excl. ${humanDuration(mine.offer_wait_avg)} offer wait`
                : `rank ${mine.rank} of ${n.hospitals} · ${mine.approved} approved`}
              accent={(mine.own_avg_seconds ?? mine.avg_seconds) <= n.avg_seconds ? '#0eb07a' : '#e8900a'}
            />
          : <SummaryCard label="Scope" value="All hospitals" sub="oversight view" />}
      </div>

      <HelpPanel title="Reading these numbers">
        <p><strong>What is measured:</strong> time from the moment the allocation decision was recorded to the moment the case received its final confirmation, <strong>minus</strong> any time spent waiting for another hospital to answer an organ offer. Allocation is cross-hospital, so wall-clock time would rank a hospital on how fast its partners reply rather than on its own process. The offer wait is shown separately where there was one.</p>
        <p style={{ marginTop: '8px' }}><strong>Median vs. average:</strong> the median is the more honest headline — one case left open over a weekend drags the average badly, while the median tells you what a typical case looks like. Compare your median against the network median first.</p>
        <p style={{ marginTop: '8px' }}><strong>Faster is not automatically better.</strong> A very low average alongside a high rejection rate can mean cases are being waved through. Read this next to the pipeline breakdown below.</p>
      </HelpPanel>

      <div className="card" style={{ marginBottom: '14px' }}>
        <div style={{ fontSize: '13px', fontWeight: '700', marginBottom: '10px' }}>Hospital comparison — own processing time</div>
        {bars.map(h => (
          <div key={h.hospital_id} style={{ marginBottom: '9px' }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: '12px', marginBottom: '3px' }}>
              <span style={{ fontWeight: h.is_you ? '700' : '500' }}>
                #{h.rank} {h.hospital_name}{h.is_you && <span style={{ color: 'var(--accent)' }}> (you)</span>}
              </span>
              <span style={{ color: 'var(--text3)' }}>
                own {humanDuration(h.own_avg_seconds ?? h.avg_seconds)}
                {h.offer_wait_avg != null && <> · offer wait {humanDuration(h.offer_wait_avg)}</>}
                {' · '}median {humanDuration(h.median_seconds)} · {h.approved} case{h.approved === 1 ? '' : 's'}
              </span>
            </div>
            <div style={{ height: '7px', background: 'var(--border)', borderRadius: '4px', overflow: 'hidden' }}>
              <div style={{
                width: `${h.pct}%`, height: '100%',
                background: h.is_you ? '#1a5c9e' : '#9db8d4',
              }} />
            </div>
          </div>
        ))}
      </div>

      <div className="card">
        <div style={{ fontSize: '13px', fontWeight: '700', marginBottom: '10px' }}>Pipeline breakdown</div>
        <div style={{ display: 'flex', gap: '8px', flexWrap: 'wrap' }}>
          {Object.entries(STAGE_META).map(([stage, meta]) => (
            <div key={stage} style={{
              padding: '8px 14px', borderRadius: '6px', minWidth: '110px',
              background: `${meta.color}14`, border: `1px solid ${meta.color}33`,
            }}>
              <div style={{ fontSize: '18px', fontWeight: '700', color: meta.color }}>{metrics.pipeline?.[stage] || 0}</div>
              <div style={{ fontSize: '11px', color: 'var(--text2)' }}>{meta.label}</div>
              <div style={{ fontSize: '10px', color: 'var(--text3)' }}>{meta.hint}</div>
            </div>
          ))}
        </div>
      </div>
    </>
  );
};

export default ApprovalBoard;
