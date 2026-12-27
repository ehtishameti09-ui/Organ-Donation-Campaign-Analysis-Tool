import { useCallback, useEffect, useState } from 'react';
import {
  downloadOutcomeCsvViaAPI,
  cancelOutcomeAppointmentViaAPI,
  getOutcomeDashboardViaAPI,
  getOutcomeRiskTrendsViaAPI,
  getOutcomeTransplantsViaAPI,
  recordOutcomeFollowUpViaAPI,
  scheduleOutcomeAppointmentViaAPI,
} from '../utils/api';
import { formatOrgan } from '../utils/organs';
import { toast } from '../utils/toast';
import { validateText, fieldErrorStyle, today } from '../utils/validation';
import HelpPanel from './HelpPanel';
import Pagination, { usePagination } from './Pagination';
import { CheckedInput } from './CheckedField';

const pct = (v) => v?.rate == null ? '—' : `${v.rate}%`;
const outcomeSampleLabel = (v) => v?.low_sample
  ? `Low sample · ${v.n ?? 0} known`
  : `${v?.n ?? 0} known`;

const toLocalDateTimeInput = (date) => {
  const d = new Date(date);
  const pad = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
};

const browserTimeZone = () => Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';

const toDateTimeInputInZone = (date, timeZone) => {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: timeZone || 'UTC',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  }).formatToParts(new Date(date));
  const values = Object.fromEntries(parts.map(part => [part.type, part.value]));
  return `${values.year}-${values.month}-${values.day}T${values.hour}:${values.minute}`;
};

const formatAppointmentDateTime = appointment => {
  const timeZone = appointment.timezone || 'UTC';
  return `${new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone,
  }).format(new Date(appointment.scheduled_at))} (${timeZone})`;
};

const appointmentDeliveryLabel = status => ({
  sent: 'sent',
  pending: 'sending',
  failed: 'delivery failed after 3 attempts',
  skipped_preference: 'disabled in patient preferences',
  skipped_unverified: 'patient email is not verified',
  skipped_missing_email: 'no email address on account',
  skipped_no_recipient: 'no patient account',
}[status] || status);

const defaultAppointmentDateTime = (checkpoint) => {
  const d = checkpoint?.due_on
    ? new Date(`${checkpoint.due_on}T09:00:00`)
    : new Date();
  if (d <= new Date()) {
    d.setDate(d.getDate() + 1);
    d.setHours(9, 0, 0, 0);
  }
  return toLocalDateTimeInput(d);
};

const SummaryCard = ({ label, value, sub, accent = '#1a5c9e', compact = false }) => (
  <div className="card" style={{
    padding: compact ? '16px' : '18px',
    borderTop: `3px solid ${accent}`,
    boxShadow: 'var(--shadow-sm)',
  }}>
    <div style={{ fontSize: '11px', color: 'var(--text3)', textTransform: 'uppercase', letterSpacing: '.55px', fontWeight: '700' }}>{label}</div>
    <div style={{ fontSize: compact ? '24px' : '28px', lineHeight: 1.15, fontWeight: '750', color: accent, marginTop: '8px' }}>{value}</div>
    {sub && <div style={{ fontSize: '11px', color: 'var(--text3)', marginTop: '6px', lineHeight: 1.35 }}>{sub}</div>}
  </div>
);

const SurvivalChart = ({ curve, selectedCheckpoint }) => {
  if (!curve?.length) return null;
  const selectedIndex = curve.findIndex(c => c.milestone === selectedCheckpoint);
  const patient = curve.map(c => c.patient?.rate ?? null);
  const graft = curve.map(c => c.graft?.rate ?? null);
  const known = [...patient, ...graft].filter(v => v != null);
  const rawMin = known.length ? Math.min(...known) : 0;
  const rawMax = known.length ? Math.max(...known) : 100;
  const yMin = Math.max(0, Math.floor(rawMin / 10) * 10 - (rawMax - rawMin < 15 ? 10 : 0));
  const yMax = Math.min(100, Math.max(100, Math.ceil(rawMax / 10) * 10));
  const effectiveMax = yMax === yMin ? yMax + 10 : yMax;
  const width = 480, height = 230, left = 56, right = 24, top = 18, bottom = 38;
  const plotW = width - left - right, plotH = height - top - bottom;
  const xFor = (i) => left + (curve.length === 1 ? plotW / 2 : i * plotW / (curve.length - 1));
  const yFor = (value) => top + plotH - ((value - yMin) / (effectiveMax - yMin) * plotH);
  const line = (values) => values.map((v, i) => v == null ? null : `${i ? 'L' : 'M'} ${xFor(i)} ${yFor(v)}`).filter(Boolean).join(' ');
  const gridValues = [0, 1, 2, 3, 4].map(i => yMin + ((effectiveMax - yMin) * i / 4));
  return (
    <div style={{ width: '100%', overflowX: 'auto', marginTop: '8px' }}>
      <svg viewBox={`0 0 ${width} ${height}`} role="img" aria-label="Patient and graft survival by follow-up checkpoint" style={{ width: '100%', minWidth: '380px', display: 'block' }}>
        {selectedIndex >= 0 && (
          <rect
            x={xFor(selectedIndex) - 42}
            y={top}
            width="84"
            height={plotH}
            rx="8"
            fill="var(--primary-light)"
            opacity=".7"
          />
        )}
        {gridValues.map(v => (
          <g key={v}>
            <line x1={left} x2={width-right} y1={yFor(v)} y2={yFor(v)} stroke="#edf0f4" />
            <text x="8" y={yFor(v) + 4} fill="#8494a8" fontSize="10">{Number(v.toFixed(1))}%</text>
          </g>
        ))}
        <path d={line(patient)} fill="none" stroke="#0eb07a" strokeWidth="3" strokeLinecap="round" strokeLinejoin="round" />
        <path d={line(graft)} fill="none" stroke="#1a5c9e" strokeWidth="3" strokeLinecap="round" strokeLinejoin="round" />
        {curve.map((c, i) => (
          <g key={c.milestone}>
            {patient[i] != null && <><circle cx={xFor(i)} cy={yFor(patient[i])} r={i === selectedIndex ? '7' : '4'} fill="#fff" stroke="#0eb07a" strokeWidth={i === selectedIndex ? '4' : '3'}/><text x={xFor(i)} y={yFor(patient[i]) - (i === selectedIndex ? 12 : 10)} textAnchor="middle" fill="#0eb07a" fontSize={i === selectedIndex ? '11' : '10'} fontWeight="700">{patient[i]}%</text></>}
            {graft[i] != null && <><circle cx={xFor(i)} cy={yFor(graft[i])} r={i === selectedIndex ? '7' : '4'} fill="#fff" stroke="#1a5c9e" strokeWidth={i === selectedIndex ? '4' : '3'}/><text x={xFor(i)} y={yFor(graft[i]) + (i === selectedIndex ? 18 : 16)} textAnchor="middle" fill="#1a5c9e" fontSize={i === selectedIndex ? '11' : '10'} fontWeight="700">{graft[i]}%</text></>}
            <text x={xFor(i)} y="224" textAnchor="middle" fill={i === selectedIndex ? 'var(--primary)' : '#48566b'} fontSize="11" fontWeight={i === selectedIndex ? '700' : '400'}>{c.label}</text>
          </g>
        ))}
      </svg>
      <div style={{ display: 'flex', justifyContent: 'center', gap: '18px', fontSize: '11px', color: 'var(--text2)', marginTop: '-2px' }}>
        <span><b style={{ color: '#0eb07a' }}>●</b> Patient survival</span>
        <span><b style={{ color: '#1a5c9e' }}>●</b> Graft survival</span>
      </div>
    </div>
  );
};

const RiskChart = ({ series }) => {
  if (!series?.length) return null;
  const data = series.filter(q => q.rate != null);
  if (!data.length) return null;
  const width = 720, height = 220, left = 48, right = 18, top = 18, bottom = 38;
  const plotW = width - left - right, plotH = height - top - bottom;
  const rawMax = Math.max(...data.map(q => q.rate));
  const yMax = Math.min(100, Math.max(10, Math.ceil(rawMax / 10) * 10));
  const xFor = (i) => left + (data.length === 1 ? plotW / 2 : i * plotW / (data.length - 1));
  const yFor = (v) => top + plotH - (Math.min(yMax, v) / yMax * plotH);
  const path = data.map((q, i) => `${i ? 'L' : 'M'} ${xFor(i)} ${yFor(q.rate)}`).join(' ');
  return (
    <div style={{ width: '100%', overflowX: 'auto' }}>
      <svg viewBox={`0 0 ${width} ${height}`} role="img" aria-label="Complication rate by transplant quarter" style={{ width: '100%', minWidth: '620px', display: 'block' }}>
        {[0, 1, 2, 3, 4].map(i => yMax * i / 4).map(v => (
          <g key={v}>
            <line x1={left} x2={width-right} y1={yFor(v)} y2={yFor(v)} stroke="#edf0f4" />
            <text x="8" y={yFor(v)+4} fill="#8494a8" fontSize="10">{Number(v.toFixed(1))}%</text>
          </g>
        ))}
        <path d={path} fill="none" stroke="#e8900a" strokeWidth="3" strokeLinecap="round" strokeLinejoin="round" />
        {data.map((q, i) => (
          <g key={q.quarter}>
            <circle cx={xFor(i)} cy={yFor(q.rate)} r="4" fill="#fff" stroke="#e8900a" strokeWidth="3" />
            <text x={xFor(i)} y={yFor(q.rate)-9} textAnchor="middle" fill="#9a6700" fontSize="10" fontWeight="700">{q.rate}%</text>
            <text x={xFor(i)} y={height-10} textAnchor="middle" fill="#48566b" fontSize="10">{q.quarter}</text>
          </g>
        ))}
      </svg>
    </div>
  );
};

const CorrelationChart = ({ urgency, ischemia }) => {
  const items = [
    { label: 'Urgency', value: urgency?.r, n: urgency?.n ?? 0 },
    { label: 'Cold ischemia', value: ischemia?.r, n: ischemia?.n ?? 0 },
  ];
  return (
    <div style={{ marginTop: '10px' }}>
      {items.map(item => {
        const value = item.value;
        const usable = value != null;
        const width = usable ? Math.abs(value) * 50 : 0;
        const left = value != null && value < 0 ? 50 - width : 50;
        return (
          <div key={item.label} style={{ marginBottom: '14px' }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'baseline', fontSize: '12px' }}>
              <strong style={{ color: 'var(--text2)' }}>{item.label}</strong>
              <span style={{ color: usable ? (value < 0 ? '#d63e3e' : '#0eb07a') : 'var(--text3)', fontWeight: '700' }}>
                {usable ? value.toFixed(3) : '—'} <span style={{ fontWeight: '400', color: 'var(--text3)' }}>n={item.n}</span>
              </span>
            </div>
            <div style={{ position: 'relative', height: '18px', marginTop: '5px', background: '#f3f5f8', borderRadius: '999px', overflow: 'hidden' }}>
              <div style={{ position: 'absolute', left: '50%', top: 0, bottom: 0, width: '1px', background: 'var(--border2)', zIndex: 2 }} />
              {usable && <div style={{
                position: 'absolute',
                left: `${left}%`,
                width: `${width}%`,
                top: '5px',
                height: '8px',
                borderRadius: '999px',
                background: value < 0 ? '#d63e3e' : '#0eb07a',
              }} />}
            </div>
            <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: '9px', color: 'var(--text3)', marginTop: '2px' }}>
              <span>-1.0</span><span>0</span><span>+1.0</span>
            </div>
          </div>
        );
      })}
    </div>
  );
};

const CentreComparisonChart = ({ hospitals }) => {
  const rows = (hospitals || [])
    .filter(h => h.transplants > 0)
    .slice()
    .sort((a, b) => Number(a.is_network) - Number(b.is_network) || a.hospital_name.localeCompare(b.hospital_name));
  if (!rows.length) return null;
  return (
    <div style={{ display: 'grid', gap: '10px', marginTop: '12px' }}>
      {rows.map((h, i) => (
        <div key={`${h.hospital_id ?? 'network'}-${i}`} style={{ display: 'grid', gridTemplateColumns: 'minmax(150px, 220px) 1fr', alignItems: 'center', gap: '12px' }}>
          <div style={{ fontSize: '12px', color: 'var(--text2)', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }} title={h.hospital_name}>
            <strong>{h.hospital_name}</strong>
            <div style={{ fontSize: '10px', color: 'var(--text3)' }}>{h.transplants} transplants</div>
          </div>
          <div>
            {[
              ['Patient', h.patient_survival?.rate, '#0eb07a'],
              ['Graft', h.graft_survival?.rate, '#1a5c9e'],
              ['Complications', h.complication_rate?.rate, '#e8900a'],
            ].map(([label, value, color]) => (
              <div key={label} style={{ display: 'grid', gridTemplateColumns: '76px 1fr 42px', alignItems: 'center', gap: '7px', minHeight: '22px' }}>
                <span style={{ fontSize: '10px', color: 'var(--text3)' }}>{label}</span>
                <div style={{ height: '7px', background: '#edf0f4', borderRadius: '999px', overflow: 'hidden' }}>
                  {value != null && <div style={{ width: `${Math.max(0, Math.min(100, value))}%`, height: '100%', background: color, borderRadius: '999px', transition: 'width .25s ease' }} />}
                </div>
                <span style={{ fontSize: '10px', color: 'var(--text2)', textAlign: 'right', fontWeight: '700' }}>{value == null ? '—' : `${value}%`}</span>
              </div>
            ))}
          </div>
        </div>
      ))}
    </div>
  );
};

const OutcomeAnalytics = ({ currentUser }) => {
  const isSupervisor = currentUser?.role === 'super_admin';
  const readOnly = currentUser?.role === 'auditor' || isSupervisor;
  const [tab, setTab] = useState(isSupervisor ? 'dashboard' : 'followups');
  const [loading, setLoading] = useState(true);
  const [filter, setFilter] = useState('all');
  const [followups, setFollowups] = useState(null);
  const [dashboard, setDashboard] = useState(null);
  const [trends, setTrends] = useState(null);
  const [horizon, setHorizon] = useState('1y');
  const [quarters, setQuarters] = useState(8);
  const [selected, setSelected] = useState(null);
  const [appointmentTarget, setAppointmentTarget] = useState(null);
  const [appointmentForm, setAppointmentForm] = useState({ scheduled_at: '', location: '', notes: '' });
  const [milestone, setMilestone] = useState('');
  const [saving, setSaving] = useState(false);
  const [scheduling, setScheduling] = useState(false);
  const [form, setForm] = useState({
    patient_status: 'alive',
    graft_status: 'functioning',
    complications: [],
    cause_of_death: '',
    notes: '',
    assessed_on: new Date().toISOString().slice(0, 10),
  });

  const load = useCallback(async () => {
    setLoading(true);
    try {
      if (isSupervisor) {
        const [d, t] = await Promise.all([
          getOutcomeDashboardViaAPI(horizon),
          getOutcomeRiskTrendsViaAPI(quarters),
        ]);
        setDashboard(d);
        setTrends(t);
      } else {
        const [f, d, t] = await Promise.all([
          getOutcomeTransplantsViaAPI(filter),
          getOutcomeDashboardViaAPI(horizon),
          getOutcomeRiskTrendsViaAPI(quarters),
        ]);
        setFollowups(f);
        setDashboard(d);
        setTrends(t);
      }
    } catch (e) {
      toast(e.message, 'error');
    } finally {
      setLoading(false);
    }
  }, [filter, horizon, quarters, isSupervisor]);

  useEffect(() => { load(); }, [load]);

  const transplants = followups?.data || [];
  const pagination = usePagination(transplants, 10);
  const riskPagination = usePagination(trends?.quarters || [], 5);
  const canSchedule = ['hospital', 'admin', 'doctor'].includes(currentUser?.role) && !readOnly;

  // Field errors for the two forms. Shown as soon as the user types something
  // invalid, and for empty required fields once they try to save.
  const [triedSave, setTriedSave] = useState(false);
  const recordErrors = (() => {
    if (!form) return {};
    const deceased = form.patient_status === 'deceased';
    const cause = validateText(form.cause_of_death, 'Cause of death', { mode: 'label', required: deceased, min: 3, max: 500 });
    const notes = validateText(form.notes, 'Clinical notes', { max: 2000 });
    const show = (r, value) => (!r.ok && (triedSave || (value || '').trim()) ? r.error : null);
    return {
      cause_of_death: deceased ? show(cause, form.cause_of_death) : null,
      notes: show(notes, form.notes),
    };
  })();
  const appointmentErrors = (() => {
    const loc = validateText(appointmentForm.location, 'Clinic or location', { max: 180 });
    const notes = validateText(appointmentForm.notes, 'Appointment notes', { max: 1000 });
    return { location: loc.ok ? null : loc.error, notes: notes.ok ? null : notes.error };
  })();

  const openRecord = (row, m) => {
    setTriedSave(false);
    setAppointmentTarget(null);
    setSelected(row);
    setMilestone(m.key);
    setForm({
      patient_status: m.follow_up?.patient_status || 'alive',
      graft_status: m.follow_up?.graft_status || 'functioning',
      complications: m.follow_up?.complications || [],
      cause_of_death: m.follow_up?.cause_of_death || '',
      notes: m.follow_up?.notes || '',
      assessed_on: m.follow_up?.assessed_on || new Date().toISOString().slice(0, 10),
    });
  };

  const save = async () => {
    if (!selected || !milestone) return;
    setTriedSave(true);
    const deceased = form.patient_status === 'deceased';
    const check = [
      deceased && validateText(form.cause_of_death, 'Cause of death', { mode: 'label', required: true, min: 3, max: 500 }),
      validateText(form.notes, 'Clinical notes', { max: 2000 }),
    ].find(r => r && !r.ok);
    if (check) { toast(check.error, 'error'); return; }
    setSaving(true);
    try {
      await recordOutcomeFollowUpViaAPI(selected.organ_id, {
        milestone,
        ...form,
        complications: form.complications,
        cause_of_death: form.patient_status === 'deceased' ? form.cause_of_death : undefined,
      });
      toast('Follow-up saved', 'success');
      setSelected(null);
      await load();
    } catch (e) {
      toast(e.message, 'error');
    } finally {
      setSaving(false);
    }
  };

  const openAppointment = (row, checkpoint) => {
    setSelected(null);
    setAppointmentTarget({ row, checkpoint });
    setAppointmentForm({
      scheduled_at: checkpoint.appointment?.status === 'scheduled'
        ? toDateTimeInputInZone(checkpoint.appointment.scheduled_at, browserTimeZone())
        : defaultAppointmentDateTime(checkpoint),
      location: checkpoint.appointment?.location || '',
      notes: checkpoint.appointment?.notes || '',
    });
  };

  const saveAppointment = async () => {
    if (!appointmentTarget || !appointmentForm.scheduled_at) return;
    const apptError = appointmentErrors.location || appointmentErrors.notes;
    if (apptError) { toast(apptError, 'error'); return; }
    setScheduling(true);
    try {
      const result = await scheduleOutcomeAppointmentViaAPI(appointmentTarget.row.organ_id, {
        milestone: appointmentTarget.checkpoint.key,
        timezone: browserTimeZone(),
        ...appointmentForm,
      });
      toast(
        !result.changed
          ? 'This appointment is already scheduled for those details'
          : result.event === 'booked'
            ? 'Follow-up appointment booked'
            : 'Follow-up appointment updated',
        'success',
      );
      setAppointmentTarget(null);
      await load();
    } catch (e) {
      toast(e.message, 'error');
    } finally {
      setScheduling(false);
    }
  };

  const cancelAppointment = async (row, checkpoint) => {
    if (!window.confirm(`Cancel the ${checkpoint.label} follow-up appointment for ${row.recipient?.name || 'this patient'}?`)) return;
    try {
      const result = await cancelOutcomeAppointmentViaAPI(row.organ_id, checkpoint.key);
      toast(result.changed ? 'Follow-up appointment cancelled' : 'Appointment was already cancelled', 'success');
      await load();
    } catch (e) {
      toast(e.message, 'error');
    }
  };

  const summary = dashboard?.summary;
  const meta = followups?.meta || dashboard?.meta;
  const minimumSample = dashboard?.meta?.min_sample_rate || 5;
  const csvScopeLabel = isSupervisor
    ? 'Network-wide records'
    : currentUser?.role === 'auditor'
      ? 'Your linked hospital'
      : 'Your hospital or linked hospital';

  const downloadCsv = async () => {
    try {
      await downloadOutcomeCsvViaAPI();
      toast('De-identified CSV downloaded', 'success');
    } catch (e) {
      toast(e.message, 'error');
    }
  };

  const tabs = [
    ...(!isSupervisor ? [{ id: 'followups', label: 'Follow-up Clinic' }] : []),
    { id: 'dashboard', label: 'Outcome Dashboard' },
    { id: 'trends', label: 'Risk Trends' },
  ];

  return (
    <div>
      <HelpPanel title="About post-transplant outcomes" defaultOpen={false}>
        {isSupervisor ? (
          <>
            <p><strong>Network overview:</strong> this page combines outcomes from completed transplants across the hospitals. It shows summary statistics and hospital-level totals, not patient records. Super Admins cannot book appointments or record follow-ups.</p>
            <p><strong>Outcome Dashboard:</strong> <strong>Transplants</strong> counts completed transplants. <strong>Follow-up coverage</strong> is the share with at least one assessment. Choose a <strong>survival checkpoint</strong> to update the dashboard rates and survival chart. <strong>Patient survival</strong> means the patient was alive at that checkpoint; <strong>graft survival</strong> means the transplanted organ was working. <strong>Unknown</strong> means no result was recorded, so it is excluded from the rate.</p>
            <p><strong>Hospital outcomes:</strong> each row summarizes one transplant centre; the network row combines all centres. Percentages use only cases with known outcomes. Values for a hospital are withheld when fewer than {minimumSample} outcomes are known. Bars use the same scale, and hospitals are listed alphabetically—not ranked. The number below a rate is its known sample size.</p>
            <p><strong>Risk correlations:</strong> <strong>Urgency</strong> is the recipient's recorded need level. <strong>Cold ischemia</strong> is how long the organ is outside the body before transplant. <strong>Correlation</strong> (from −1 to +1) shows whether a factor and an outcome tend to move together; it does not prove cause. <strong>n</strong> is the number of cases included, so read results with small n cautiously.</p>
            <p><strong>Risk Trends:</strong> the history window selects how many transplant <strong>quarters</strong> to show. The trend uses the 30-day checkpoint so each group has the same follow-up period. <strong>Followed transplants</strong> counts cases with at least one assessment. <strong>Rising</strong> or <strong>falling</strong> describes the direction of the recent complication rate; <strong>stable</strong> means it changed by no more than 5 percentage points. A percentage point is the direct difference between two rates. These trends show association over time, not proof of cause.</p>
            <p><strong>Complications:</strong> <strong>delayed graft function</strong> means the organ was slow to start working; <strong>acute rejection</strong> is a sudden immune attack on the organ; <strong>chronic rejection</strong> is gradual immune-related damage.</p>
          </>
        ) : (
          <>
            <p><strong>Follow-up Clinic:</strong> hospital staff, linked admins, and doctors at the transplant centre can book, reschedule, or cancel follow-up appointments. Patients receive an in-account notice and, if their email is verified and email alerts are enabled, a confirmation email. <strong>Due</strong> means the check is open now, <strong>overdue</strong> means it was not completed in time, <strong>recorded</strong> means an assessment is saved, <strong>upcoming</strong> means the window has not started, and <strong>closed</strong> means no later check is needed after death.</p>
            <p><strong>Outcome Dashboard:</strong> <strong>patient survival</strong> means the patient is alive at the selected checkpoint. <strong>Graft survival</strong> means the transplanted organ is still working; death or graft failure is a loss. <strong>Unknown</strong> means no result is known, and unknown cases are left out rather than guessed. <strong>Horizon</strong> is the follow-up point used for the rates.</p>
            <p><strong>Cold ischemia</strong> is the time an organ spends outside the body before transplant. <strong>Urgency</strong> is the recipient's recorded need level. <strong>Correlation</strong> describes whether these factors move together with outcomes; it does not prove cause. A <strong>low-sample</strong> result has too few known cases for a reliable conclusion.</p>
            <p><strong>Risk Trends:</strong> a <strong>quarter</strong> groups transplants by the quarter in which they occurred. <strong>Followed transplants</strong> counts all cases with at least one assessment. The trend uses the 30-day checkpoint so each transplant cohort is compared over the same follow-up period; it compares the latest two quarters with follow-up data against the previous two. Percentage-point change is the direct difference between those rates (not percent growth). <strong>Rising</strong> means the rate went up, <strong>falling</strong> means it went down, and <strong>stable</strong> means the change was within 5 points. Results do not prove that conditions improved or worsened.</p>
            <p><strong>Complication terms:</strong> <strong>delayed graft function</strong> means the transplanted organ takes longer than expected to start working; <strong>acute rejection</strong> is a sudden immune response against the organ; <strong>chronic rejection</strong> is gradual, long-term damage caused by the immune system.</p>
            <p><strong>Hospital comparison:</strong> each hospital is a transplant centre; the network total combines all centres. Bars compare outcome rates on the same scale, and hospital names are listed alphabetically rather than ranked. A withheld value means fewer than {minimumSample} outcomes were known for that measure. Unknown outcomes are excluded from rates.</p>
            <p><strong>De-identified CSV:</strong> the export uses pseudonymous codes and excludes patient names and exact transplant dates.</p>
            <p><strong>Transplant reference:</strong> a code such as <code>ORG-2026-0041</code> identifies an organ/transplant record, not the patient's ID. The recipient is shown separately to authorized hospital staff.</p>
          </>
        )}
      </HelpPanel>

      <div style={{ display: 'flex', gap: '8px', marginBottom: '16px', flexWrap: 'wrap', alignItems: 'center' }}>
        {tabs.map(t => (
          <button
            key={t.id}
            className={`btn ${tab === t.id ? 'btn-primary' : 'btn-secondary'}`}
            style={{
              minHeight: '38px',
              padding: '8px 16px',
              borderRadius: '8px',
              boxShadow: tab === t.id ? '0 2px 8px rgba(26,92,158,.16)' : 'none',
              fontWeight: tab === t.id ? '700' : '600',
            }}
            onClick={() => setTab(t.id)}
          >
            {t.label}
          </button>
        ))}
      </div>

      {loading ? (
        <div className="card" style={{ padding: '30px', textAlign: 'center', color: 'var(--text3)' }}>Loading outcomes…</div>
      ) : (
        <>
          {tab === 'followups' && (
            <div>
              <div style={{ display: 'flex', justifyContent: 'space-between', gap: '8px', marginBottom: '12px', alignItems: 'center', flexWrap: 'wrap' }}>
                <div style={{ display: 'flex', gap: '8px', flexWrap: 'wrap' }}>
                  {['all', 'due', 'overdue'].map(v => (
                    <button key={v} className={`btn ${filter === v ? 'btn-primary' : 'btn-secondary'}`} style={{ borderRadius: '18px', padding: '7px 13px' }} onClick={() => setFilter(v)}>
                      {v[0].toUpperCase() + v.slice(1)}
                      {followups?.counts && v !== 'all' ? ` (${followups.counts[v] || 0})` : ''}
                    </button>
                  ))}
                </div>
                <button className="btn btn-secondary" style={{ borderColor: 'var(--primary)', color: 'var(--primary)' }} onClick={downloadCsv} disabled={loading} title={`CSV scope: ${csvScopeLabel}`}>
                  ↓ Download de-identified CSV
                </button>
              </div>

              {transplants.length === 0 ? (
                <div className="card" style={{ padding: '24px', textAlign: 'center', color: 'var(--text3)' }}>No transplanted cases match this view.</div>
              ) : (
                <div className="card" style={{ padding: 0, overflowX: 'auto' }}>
                  <table style={{ width: '100%', borderCollapse: 'collapse', fontSize: '13px' }}>
                    <thead>
                      <tr style={{ textAlign: 'left', borderBottom: '1px solid var(--border)' }}>
                        <th style={{ padding: '12px' }}>Transplant</th>
                        <th style={{ padding: '12px' }}>Recipient</th>
                        <th style={{ padding: '12px' }}>Follow-up checkpoints</th>
                      </tr>
                    </thead>
                    <tbody>
                      {pagination.slice.map(row => (
                        <tr key={row.organ_id} style={{ borderBottom: '1px solid var(--border)' }}>
                          <td style={{ padding: '12px', verticalAlign: 'top' }} title="Organ/transplant record reference — not a patient ID">
                            <strong>{row.reference}</strong>
                            <div style={{ color: 'var(--text3)', fontSize: '11px', marginTop: '3px' }}>
                              {formatOrgan(row.organ_type)} · {new Date(row.transplanted_at).toLocaleDateString()}
                            </div>
                          </td>
                          <td style={{ padding: '12px', verticalAlign: 'top' }}>{row.recipient?.name || '—'}</td>
                          <td style={{ padding: '12px' }}>
                            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(170px,1fr))', gap: '8px' }}>
                              {row.milestones.map(m => {
                                const color = m.state === 'recorded' ? '#0eb07a' : m.state === 'overdue' ? '#e15b64' : m.state === 'due' ? '#e8900a' : '#8494a8';
                                const canRecord = !readOnly && ['due', 'overdue', 'recorded'].includes(m.state);
                                return (
                                  <div key={m.key} style={{ padding: '8px', border: '1px solid var(--border)', borderRadius: '8px', background: 'var(--surface2)', minWidth: 0 }}>
                                    <button
                                      className="btn btn-secondary"
                                      style={{ fontSize: '11px', borderColor: color, color, width: '100%', justifyContent: 'center' }}
                                      disabled={!canRecord}
                                      title={`${m.label}; due ${m.due_on}`}
                                      onClick={() => openRecord(row, m)}
                                    >
                                      {m.label}: {m.state}
                                    </button>
                                    {m.follow_up && (
                                      <div style={{ marginTop: '7px', fontSize: '10px', lineHeight: 1.5, color: 'var(--text2)' }}>
                                        <strong>Saved:</strong> Patient {m.follow_up.patient_status} · Graft {m.follow_up.graft_status}
                                        <div style={{ color: 'var(--text3)' }}>Assessed {m.follow_up.assessed_on || 'date unavailable'}</div>
                                      </div>
                                    )}

                                    {m.appointment && (
                                      <div style={{ marginTop: '7px', fontSize: '10px', lineHeight: 1.5, color: m.appointment.status === 'cancelled' ? 'var(--text3)' : 'var(--primary-dark)' }}>
                                        <strong>{m.appointment.status === 'cancelled' ? 'Appointment cancelled' : 'Appointment'}</strong>
                                        <div>{formatAppointmentDateTime(m.appointment)}</div>
                                        {m.appointment.location && <div>{m.appointment.location}</div>}
                                        {m.appointment.status !== 'cancelled' && m.appointment.email_status && (
                                          <div style={{ color: m.appointment.email_status === 'failed' ? 'var(--danger)' : 'var(--text3)' }}>
                                            Email: {appointmentDeliveryLabel(m.appointment.email_status)}
                                          </div>
                                        )}
                                        {m.appointment.status !== 'cancelled' && m.appointment.in_app_status && (
                                          <div style={{ color: 'var(--text3)' }}>
                                            Account notice: {m.appointment.in_app_status === 'sent' ? 'sent' : appointmentDeliveryLabel(m.appointment.in_app_status)}
                                          </div>
                                        )}
                                      </div>
                                    )}
                                    {canSchedule && m.state !== 'recorded' && m.state !== 'closed' && (
                                      <div style={{ display: 'grid', gap: '3px', marginTop: '5px' }}>
                                        <button
                                          className="btn btn-ghost"
                                          style={{ width: '100%', padding: '5px 7px', fontSize: '10px', color: 'var(--primary)' }}
                                          onClick={() => openAppointment(row, m)}
                                        >
                                          {m.appointment?.status === 'scheduled' ? 'Reschedule appointment' : '＋ Schedule appointment'}
                                        </button>
                                        {m.appointment?.status === 'scheduled' && (
                                          <button
                                            className="btn btn-ghost"
                                            style={{ width: '100%', padding: '5px 7px', fontSize: '10px', color: 'var(--danger)' }}
                                            onClick={() => cancelAppointment(row, m)}
                                          >
                                            Cancel appointment
                                          </button>
                                        )}
                                      </div>
                                    )}
                                  </div>
                                );
                              })}
                            </div>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                  <div style={{ padding: '0 12px' }}>
                    <Pagination {...pagination} label="transplants" />
                  </div>
                </div>
              )}
            </div>
          )}

          {tab === 'dashboard' && summary && (
            <div>
              {isSupervisor && (
                <div className="card" style={{ marginBottom: '12px', borderLeft: '3px solid var(--primary)', background: 'var(--primary-light)' }}>
                  <strong style={{ color: 'var(--primary-dark)' }}>Network-wide view</strong>
                  <div style={{ marginTop: '4px', fontSize: '12px', lineHeight: 1.5, color: 'var(--text2)' }}>
                    Aggregated outcomes across transplant hospitals. Patient-level records are not shown; hospital comparison rates below the minimum sample are suppressed.
                  </div>
                </div>
              )}
              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '12px', flexWrap: 'wrap', gap: '8px' }}>
                <label style={{ display: 'flex', alignItems: 'center', gap: '8px', fontSize: '12px', color: 'var(--text2)', fontWeight: '600' }}>
                  Survival checkpoint
                  <select
                    className="form-input"
                    style={{ width: '150px', height: '38px', borderRadius: '8px' }}
                    value={horizon}
                    onChange={(e) => setHorizon(e.target.value)}
                    title="Choose the follow-up point used to calculate survival"
                  >
                    {(meta?.milestones || []).map(m => <option key={m.key} value={m.key}>{m.label}</option>)}
                  </select>
                </label>
              </div>
              <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(180px,1fr))', gap: '10px', marginBottom: '14px' }}>
                <SummaryCard label="Transplants" value={summary.transplants} sub={`${summary.with_follow_up} with follow-up`} />
                {isSupervisor && (
                  <SummaryCard
                    label="Follow-up coverage"
                    value={summary.transplants ? `${((summary.with_follow_up / summary.transplants) * 100).toFixed(1)}%` : '—'}
                    sub={`${summary.with_follow_up} of ${summary.transplants} have at least one follow-up`}
                    accent="#57779a"
                  />
                )}
                <SummaryCard label="Patient survival" value={pct(summary.patient_survival)} sub={outcomeSampleLabel(summary.patient_survival)} accent="#0eb07a" />
                <SummaryCard label="Graft survival" value={pct(summary.graft_survival)} sub={outcomeSampleLabel(summary.graft_survival)} accent="#1a5c9e" />
                <SummaryCard label="Complications" value={pct(summary.complication_rate)} sub={outcomeSampleLabel(summary.complication_rate)} accent="#e8900a" />
              </div>

              <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(300px,1fr))', gap: '12px' }}>
                <div className="card">
                  <h3 style={{ marginTop: 0 }}>Survival over time</h3>
                  <div style={{
                    display: 'flex',
                    alignItems: 'center',
                    gap: '6px',
                    marginTop: '8px',
                    padding: '7px 10px',
                    borderRadius: '6px',
                    background: 'var(--primary-light)',
                    color: 'var(--primary-dark)',
                    fontSize: '11px',
                  }}>
                    Selected checkpoint: <strong>{meta?.milestones?.find(m => m.key === horizon)?.label || horizon}</strong>
                    <span style={{ marginLeft: 'auto' }}>Patient {pct(summary.patient_survival)} · Graft {pct(summary.graft_survival)}</span>
                  </div>
                  <SurvivalChart curve={summary.curve} selectedCheckpoint={horizon} />
                  <table style={{ width: '100%', fontSize: '12px', borderCollapse: 'collapse', marginTop: '12px' }}>
                    <thead><tr><th style={{ textAlign: 'left', padding: '7px' }}>Checkpoint</th><th style={{ textAlign: 'center' }}>Patient</th><th style={{ textAlign: 'center' }}>Graft</th></tr></thead>
                    <tbody>{summary.curve.map(c => <tr key={c.milestone} style={{ borderTop: '1px solid var(--border)', background: c.milestone === horizon ? 'var(--primary-light)' : 'transparent', fontWeight: c.milestone === horizon ? '700' : '400' }}><td style={{ padding: '7px' }}>{c.label}{c.milestone === horizon ? ' · selected' : ''}</td><td style={{ textAlign: 'center' }}>{pct(c.patient)}</td><td style={{ textAlign: 'center' }}>{pct(c.graft)}</td></tr>)}</tbody>
                  </table>
                </div>
                <div className="card">
                  <h3 style={{ marginTop: 0 }}>Risk correlations</h3>
                  <CorrelationChart urgency={dashboard.urgency?.correlation} ischemia={dashboard.ischemia?.correlation} />
                  <div style={{ fontSize: '11px', color: 'var(--text3)', marginTop: '10px', lineHeight: 1.5 }}>
                    Values near 0 indicate little relationship. Correlation does not prove that one factor caused the outcome.
                  </div>
                </div>
              </div>

              <div className="card" style={{ marginTop: '12px', overflowX: 'auto' }}>
                <h3 style={{ marginTop: 0 }}>{isSupervisor ? 'Hospital outcomes (aggregate comparison)' : 'Centre comparison'}</h3>
                {isSupervisor && (
                  <p style={{ margin: '-4px 0 8px', fontSize: '11px', color: 'var(--text3)' }}>
                    Hospitals are listed alphabetically, not ranked. Rates with fewer than {minimumSample} known outcomes are withheld; other rates show their known sample size.
                  </p>
                )}
                <CentreComparisonChart hospitals={dashboard.hospitals} />
                <table style={{ width: '100%', fontSize: '12px', borderCollapse: 'collapse' }}>
                  <thead><tr><th style={{ textAlign: 'left', padding: '7px' }}>Centre</th><th style={{ textAlign: 'center', padding: '7px' }}>Transplants</th><th style={{ textAlign: 'center', padding: '7px' }}>Patient</th><th style={{ textAlign: 'center', padding: '7px' }}>Graft</th><th style={{ textAlign: 'center', padding: '7px' }}>Complications</th></tr></thead>
                  <tbody>{(dashboard.hospitals || []).map((h, i) => {
                    const outcomeCell = rate => (
                      <td style={{ textAlign: 'center', padding: '7px' }}>
                        {pct(rate)}
                        <div style={{ fontSize: '10px', color: rate?.low_sample ? 'var(--warning, #9a6700)' : 'var(--text3)' }}>
                          {rate?.suppressed ? `Below ${minimumSample} known` : rate?.low_sample ? `Low sample · n=${rate?.n ?? 0}` : `n=${rate?.n ?? 0} known`}
                        </div>
                      </td>
                    );
                    return (
                      <tr key={`${h.hospital_id ?? 'network'}-${i}`} style={{ borderTop: '1px solid var(--border)', background: h.is_network ? 'var(--primary-light)' : 'transparent', fontWeight: h.is_network ? '700' : '400' }}>
                        <td style={{ padding: '7px' }}>{h.hospital_name}</td>
                        <td style={{ textAlign: 'center', padding: '7px' }}>{h.transplants}</td>
                        {outcomeCell(h.patient_survival)}
                        {outcomeCell(h.graft_survival)}
                        {outcomeCell(h.complication_rate)}
                      </tr>
                    );
                  })}</tbody>
                </table>
              </div>
            </div>
          )}

          {tab === 'trends' && trends && (
            <div>
              <div style={{ display: 'flex', gap: '8px', marginBottom: '12px', alignItems: 'center', flexWrap: 'wrap' }}>
                <label style={{ fontSize: '12px', color: 'var(--text2)', fontWeight: '600' }}>History window</label>
                <select
                  className="form-input"
                  style={{ width: '132px', height: '38px', borderRadius: '8px' }}
                  value={quarters}
                  onChange={(e) => setQuarters(Number(e.target.value))}
                  title="Number of transplant quarters included in the trend"
                >
                  {[4, 8, 12, 16, 20].map(q => <option key={q} value={q}>{q} quarters</option>)}
                </select>
              </div>
              <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(180px,1fr))', gap: '10px', marginBottom: '12px' }}>
                <SummaryCard label="Followed transplants" value={trends.followed_transplants} />
                <SummaryCard label="Trend" value={trends.trend.direction} sub={trends.trend.change_pp == null ? 'Insufficient change data' : `${trends.trend.change_pp} percentage points`} accent={trends.trend.direction === 'rising' ? '#e15b64' : '#0eb07a'} />
                {trends.types.slice(0, 3).map(t => <SummaryCard key={t.key} label={t.label} value={t.rate == null ? '—' : `${t.rate}%`} sub={`${t.count} cases`} />)}
              </div>
              <div className="card" style={{ overflowX: 'auto' }}>
                <h3 style={{ marginTop: 0 }}>Complication rate by transplant quarter</h3>
                <RiskChart series={trends.quarters} />
                <div style={{ padding: '0 12px 8px' }}>
                  <Pagination {...riskPagination} label="quarters" />
                </div>
                <table style={{ width: '100%', fontSize: '12px', borderCollapse: 'collapse' }}>
                  <thead><tr><th style={{ textAlign: 'left', padding: '7px' }}>Quarter</th><th style={{ textAlign: 'center' }}>Transplants</th><th style={{ textAlign: 'center' }}>Followed</th><th style={{ textAlign: 'center' }}>Complication rate</th></tr></thead>
                  <tbody>{riskPagination.slice.map(q => <tr key={q.quarter} style={{ borderTop: '1px solid var(--border)' }}><td style={{ padding: '7px' }}>{q.quarter}</td><td style={{ textAlign: 'center' }}>{q.transplants}</td><td style={{ textAlign: 'center' }}>{q.followed}</td><td style={{ textAlign: 'center' }}>{q.rate == null ? '—' : `${q.rate}%`}</td></tr>)}</tbody>
                </table>
                <div style={{ padding: '0 12px 10px' }}>
                  <Pagination {...riskPagination} label="quarters" />
                </div>
              </div>
            </div>
          )}
        </>
      )}

      {selected && (
        <div className="modal-overlay show" onClick={() => setSelected(null)}>
          <div
            className="modal outcome-assessment-modal"
            style={{ maxWidth: '680px', width: '95%' }}
            onClick={(e) => e.stopPropagation()}
          >
            <div className="modal-header">
              <div>
                <h3>Transplant Outcome Assessment</h3>
                <div className="outcome-assessment-subtitle">
                  {selected.reference} · {formatOrgan(selected.organ_type)}
                </div>
              </div>
              <button className="modal-close" onClick={() => setSelected(null)} aria-label="Close">×</button>
            </div>
            <div className="modal-body outcome-assessment-body">
              <div className="outcome-assessment-context">
                <div>
                  <span>Follow-up checkpoint</span>
                  <strong>{meta?.milestones?.find(m => m.key === milestone)?.label || milestone}</strong>
                </div>
                {selected.recipient?.name && (
                  <div>
                    <span>Recipient</span>
                    <strong>{selected.recipient.name}</strong>
                  </div>
                )}

              </div>

            <div className="outcome-assessment-grid">
              <div className="form-group">
                <label className="form-label">Patient status</label>
                <select className="form-input" value={form.patient_status} onChange={e => setForm(p => ({ ...p, patient_status: e.target.value }))}>
                  <option value="alive">Alive</option>
                  <option value="deceased">Deceased</option>
                </select>
              </div>
              <div className="form-group">
                <label className="form-label">Graft status <span className="label-hint">(organ)</span></label>
                <select className="form-input" value={form.graft_status} onChange={e => setForm(p => ({ ...p, graft_status: e.target.value }))}>
                  <option value="functioning">Working / functioning</option>
                  <option value="failed">Failed</option>
                </select>
              </div>
              <div className="form-group">
                <label className="form-label">Assessment date</label>
                <CheckedInput kind="date" label="Assessment date" min={selected?.transplanted_at ? String(selected.transplanted_at).slice(0, 10) : undefined} max={today()} className="form-input" type="date" value={form.assessed_on} onChange={e => setForm(p => ({ ...p, assessed_on: e.target.value }))} />
              </div>
              {form.patient_status === 'deceased' ? (
                <div className="form-group">
                  <label className="form-label">Cause of death</label>
                  <input
                    className="form-input"
                    value={form.cause_of_death}
                    maxLength={500}
                    placeholder="e.g. Sepsis, cardiac arrest"
                    aria-invalid={!!recordErrors.cause_of_death}
                    style={recordErrors.cause_of_death ? { borderColor: 'var(--danger, #e15b64)' } : undefined}
                    onChange={e => setForm(p => ({ ...p, cause_of_death: e.target.value }))}
                  />
                  {recordErrors.cause_of_death && <div role="alert" style={fieldErrorStyle}>{recordErrors.cause_of_death}</div>}
                </div>
              ) : (
                <div aria-hidden="true" />
              )}
            </div>
            <div className="outcome-complications-section">
              <div className="form-label">Complications <span className="label-hint">— select all that apply</span></div>
              <div className="outcome-complication-grid">
                {(meta?.complications || []).map(c => (
                  <label key={c.key} className={`outcome-complication-option ${form.complications.includes(c.key) ? 'selected' : ''}`}>
                    <input
                      type="checkbox"
                      checked={form.complications.includes(c.key)}
                      onChange={e => setForm(p => ({
                        ...p,
                        complications: e.target.checked
                          ? [...p.complications, c.key]
                          : p.complications.filter(k => k !== c.key),
                      }))}
                    />
                    <span>{c.label}</span>
                  </label>
                ))}
              </div>
            </div>
            <div className="form-group outcome-notes-group">
              <label className="form-label">Clinical notes <span className="label-hint">(optional)</span></label>
              <textarea
                className="form-input"
                rows="3"
                value={form.notes}
                placeholder="Add relevant clinical observations..."
                maxLength={2000}
                aria-invalid={!!recordErrors.notes}
                onChange={e => setForm(p => ({ ...p, notes: e.target.value }))}
              />
              {recordErrors.notes && <div role="alert" style={fieldErrorStyle}>{recordErrors.notes}</div>}
            </div>
            </div>
            <footer className="modal-footer">
              <button className="btn btn-ghost" onClick={() => setSelected(null)}>Cancel</button>
              <button className="btn btn-primary" onClick={save} disabled={saving}>{saving ? 'Saving…' : 'Save follow-up'}</button>
            </footer>
          </div>
        </div>
      )}

      {appointmentTarget && (
        <div className="modal-overlay show" onClick={() => setAppointmentTarget(null)}>
          <div
            className="modal"
            style={{ maxWidth: '520px', width: '95%' }}
            onClick={e => e.stopPropagation()}
          >
            <header className="modal-header">
              <div>
                <h3>{appointmentTarget.checkpoint.appointment?.status === 'scheduled' ? 'Reschedule follow-up' : 'Book follow-up appointment'}</h3>
                <div style={{ fontSize: '12px', color: 'var(--text3)', marginTop: '3px' }}>
                  {appointmentTarget.row.reference} · {appointmentTarget.row.recipient?.name || 'Recipient'} · {appointmentTarget.checkpoint.label}
                </div>
              </div>
              <button className="modal-close" onClick={() => setAppointmentTarget(null)} aria-label="Close">×</button>
            </header>
            <div className="modal-body">
              <div className="form-group">
                <label className="form-label">Appointment date and time</label>
                <div style={{ color: 'var(--text3)', fontSize: '11px', marginBottom: '6px' }}>
                  Times use your local timezone: {browserTimeZone()}
                </div>
                <CheckedInput kind="date" label="The appointment" max={`${today(2190)}T23:59`}
                  type="datetime-local"
                  className="form-input"
                  min={toLocalDateTimeInput(new Date())}
                  value={appointmentForm.scheduled_at}
                  onChange={e => setAppointmentForm(p => ({ ...p, scheduled_at: e.target.value }))}
                />
              </div>
              <div className="form-group">
                <label className="form-label">Clinic or location <span className="label-hint">(optional)</span></label>
                <input
                  className="form-input"
                  maxLength="180"
                  placeholder="e.g. Transplant clinic, Room 3"
                  value={appointmentForm.location}
                  aria-invalid={!!appointmentErrors.location}
                  onChange={e => setAppointmentForm(p => ({ ...p, location: e.target.value }))}
                />
                {appointmentErrors.location && <div role="alert" style={fieldErrorStyle}>{appointmentErrors.location}</div>}
              </div>
              <div className="form-group" style={{ marginBottom: 0 }}>
                <label className="form-label">Appointment notes <span className="label-hint">(optional)</span></label>
                <textarea
                  className="form-input"
                  rows="3"
                  maxLength="1000"
                  placeholder="Preparation or visit instructions"
                  value={appointmentForm.notes}
                  aria-invalid={!!appointmentErrors.notes}
                  onChange={e => setAppointmentForm(p => ({ ...p, notes: e.target.value }))}
                />
                {appointmentErrors.notes && <div role="alert" style={fieldErrorStyle}>{appointmentErrors.notes}</div>}
              </div>
            </div>
            <footer className="modal-footer">
              <button className="btn btn-ghost" onClick={() => setAppointmentTarget(null)}>Cancel</button>
              <button className="btn btn-primary" onClick={saveAppointment} disabled={scheduling || !appointmentForm.scheduled_at}>
                {scheduling ? 'Saving…' : appointmentTarget.checkpoint.appointment?.status === 'scheduled' ? 'Save new time' : 'Book appointment'}
              </button>
            </footer>
          </div>
        </div>
      )}
    </div>
  );
};

export default OutcomeAnalytics;
