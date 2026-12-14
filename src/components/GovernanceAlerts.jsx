import { useCallback, useEffect, useRef, useState } from 'react';
import {
  acknowledgeGovernanceAlertViaAPI,
  getGovernanceAlertsViaAPI,
  getGovernanceDashboardViaAPI,
  getGovernanceSettingsViaAPI,
  updateGovernanceSettingsViaAPI,
} from '../utils/api';
import { toast } from '../utils/toast';
import { validateText } from '../utils/validation';
import HelpPanel from './HelpPanel';

/**
 * Module 11 — Governance alerts.
 *
 * Not live-pushed: the page polls about once a minute (and on tab focus), and
 * the server re-evaluates when its last evaluation is older than that. A minute
 * of staleness is fine for every rule here; live push would be extra machinery
 * for no benefit.
 */

const SEVERITY = {
  critical: { label: 'Critical', color: 'var(--danger)', bg: 'var(--danger-light)' },
  warning:  { label: 'Warning',  color: 'var(--warning)', bg: 'var(--warning-light)' },
};

const STATUS = {
  open:         { label: 'Open',          badge: 'badge-red',   help: 'Condition holds and nobody has acknowledged it.' },
  acknowledged: { label: 'Acknowledged',  badge: 'badge-amber', help: 'Someone has acknowledged it; the condition still holds.' },
  cleared:      { label: 'Cleared',       badge: 'badge-blue',  help: 'The condition cleared by itself, but nobody has acknowledged it yet.' },
  closed:       { label: 'Closed',        badge: 'badge-green', help: 'Cleared and acknowledged.' },
};

const fmtDate = (iso) => iso ? new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '—';

const ago = (iso, now) => {
  if (!iso) return '—';
  const s = Math.max(0, Math.round((now - new Date(iso).getTime()) / 1000));
  if (s < 60) return `${s}s ago`;
  if (s < 3600) return `${Math.floor(s / 60)} min ago`;
  if (s < 86400) return `${Math.floor(s / 3600)} h ago`;
  return `${Math.floor(s / 86400)} d ago`;
};

const fmtValue = (v, unit) => {
  if (v == null) return '—';
  if (unit === '%') return `${v}%`;
  if (unit === 'years') return `${v > 0 ? '+' : ''}${v} yrs`;
  return `${v} ${unit || ''}`.trim();
};

const StatCard = ({ label, value, sub, accent }) => (
  <div className="card" style={{ padding: '16px', borderTop: `3px solid ${accent}`, boxShadow: 'var(--shadow-sm)' }}>
    <div style={{ fontSize: '11px', color: 'var(--text3)', textTransform: 'uppercase', letterSpacing: '.55px', fontWeight: 700 }}>{label}</div>
    <div style={{ fontSize: '26px', fontWeight: 750, color: accent, marginTop: '6px', lineHeight: 1.15 }}>{value}</div>
    {sub && <div style={{ fontSize: '11px', color: 'var(--text3)', marginTop: '5px' }}>{sub}</div>}
  </div>
);

const SeverityPill = ({ severity }) => {
  const s = SEVERITY[severity] || SEVERITY.warning;
  return (
    <span style={{ fontSize: '11px', fontWeight: 700, color: s.color, background: s.bg, borderRadius: '10px', padding: '2px 8px', whiteSpace: 'nowrap' }}>
      {s.label}
    </span>
  );
};

const StatusBadge = ({ status }) => {
  const s = STATUS[status] || STATUS.open;
  return <span className={`badge ${s.badge}`} title={s.help}>{s.label}</span>;
};

/** One alert, with the acknowledge form inline. */
const AlertCard = ({ alert, network, canAcknowledge, noteMin, onAcknowledged }) => {
  const [open, setOpen] = useState(false);
  const [note, setNote] = useState('');
  const [saving, setSaving] = useState(false);
  const sev = SEVERITY[alert.severity] || SEVERITY.warning;

  const submit = async () => {
    const check = validateText(note, 'Acknowledgement note', { required: true, min: noteMin, max: 2000 });
    if (!check.ok) { toast(check.error, 'error'); return; }
    setSaving(true);
    try {
      await acknowledgeGovernanceAlertViaAPI(alert.id, note.trim());
      toast('Alert acknowledged', 'success');
      setOpen(false);
      setNote('');
      onAcknowledged();
    } catch (e) {
      toast(e.message, 'error');
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="card" style={{ padding: '14px 16px', borderLeft: `4px solid ${sev.color}`, marginBottom: '10px' }}>
      <div style={{ display: 'flex', gap: '8px', alignItems: 'center', flexWrap: 'wrap', marginBottom: '6px' }}>
        <SeverityPill severity={alert.severity} />
        <StatusBadge status={alert.status} />
        <span style={{ fontSize: '12px', color: 'var(--text3)' }}>{alert.rule_label}</span>
        {network && <span style={{ fontSize: '12px', color: 'var(--text2)', fontWeight: 600 }}>· {alert.hospital_name}</span>}
      </div>
      <div style={{ fontWeight: 700, fontSize: '14px', color: 'var(--text1)' }}>{alert.title}</div>
      <div style={{ fontSize: '13px', color: 'var(--text2)', marginTop: '4px', lineHeight: 1.5 }}>{alert.message}</div>
      <div style={{ fontSize: '11px', color: 'var(--text3)', marginTop: '8px', display: 'flex', gap: '14px', flexWrap: 'wrap' }}>
        <span>First detected {fmtDate(alert.first_detected_at)}</span>
        {alert.resolved_at
          ? <span>Cleared {fmtDate(alert.resolved_at)}{alert.resolved_reason ? ` — ${alert.resolved_reason}` : ''}</span>
          : <span>Last confirmed {fmtDate(alert.last_detected_at)}</span>}
      </div>

      {alert.acknowledged_at && (
        <div style={{ marginTop: '10px', padding: '8px 10px', background: 'var(--surface2)', borderRadius: '6px', fontSize: '12px', color: 'var(--text2)' }}>
          <strong>Acknowledged by {alert.acknowledged_by || 'a former user'}</strong> on {fmtDate(alert.acknowledged_at)}:
          <div style={{ marginTop: '3px', whiteSpace: 'pre-wrap' }}>{alert.acknowledgement_note}</div>
        </div>
      )}

      {!alert.acknowledged_at && canAcknowledge && (
        open ? (
          <div style={{ marginTop: '10px' }}>
            <label style={{ fontSize: '12px', fontWeight: 600, color: 'var(--text2)' }} htmlFor={`ack-${alert.id}`}>
              What was done about it?
            </label>
            <textarea
              id={`ack-${alert.id}`}
              className="form-input"
              rows={3}
              value={note}
              onChange={e => setNote(e.target.value)}
              placeholder="e.g. Reviewed the overrides with the transplant committee; two were documented donor-quality decisions."
              style={{ width: '100%', marginTop: '4px', resize: 'vertical' }}
            />
            <div style={{ display: 'flex', gap: '8px', alignItems: 'center', marginTop: '6px', flexWrap: 'wrap' }}>
              <button className="btn btn-primary" onClick={submit} disabled={saving || note.trim().length < noteMin}>
                {saving ? 'Saving…' : 'Acknowledge'}
              </button>
              <button className="btn btn-secondary" onClick={() => setOpen(false)} disabled={saving}>Cancel</button>
              <span style={{ fontSize: '11px', color: 'var(--text3)' }}>
                {note.trim().length < noteMin ? `At least ${noteMin} characters` : 'Saved permanently with your name'}
              </span>
            </div>
          </div>
        ) : (
          <button className="btn btn-secondary" style={{ marginTop: '10px' }} onClick={() => setOpen(true)}>Acknowledge…</button>
        )
      )}
    </div>
  );
};

/** One rule's measurements against its limit. */
const RuleIndicator = ({ rule, network }) => {
  const sev = SEVERITY[rule.severity] || SEVERITY.warning;
  const limitText = rule.params
    .filter(p => p.type === 'number' || p.type === 'select')
    .map(p => `${p.label}: ${p.type === 'select' ? (p.options?.[p.value] ?? p.value) : `${p.value} ${p.unit || ''}`}`.trim())
    .join(' · ');

  return (
    <div className="card" style={{ padding: '16px', marginBottom: '12px', opacity: rule.enabled ? 1 : 0.65 }}>
      <div style={{ display: 'flex', justifyContent: 'space-between', gap: '8px', flexWrap: 'wrap', alignItems: 'flex-start' }}>
        <div style={{ minWidth: 0 }}>
          <div style={{ display: 'flex', gap: '8px', alignItems: 'center', flexWrap: 'wrap' }}>
            <span style={{ fontWeight: 700, fontSize: '14px' }}>{rule.label}</span>
            <SeverityPill severity={rule.severity} />
            {!rule.enabled && <span className="badge badge-blue">Switched off</span>}
            {rule.error && <span className="badge badge-red">Could not be measured</span>}
          </div>
          <div style={{ fontSize: '12px', color: 'var(--text3)', marginTop: '3px' }}>{rule.source} · {limitText}</div>
        </div>
        {rule.enabled && (
          <div style={{ fontSize: '13px', fontWeight: 700, color: rule.breaching ? sev.color : 'var(--accent)' }}>
            {rule.breaching ? `${rule.breaching} over the limit` : 'All within limits'}
          </div>
        )}
      </div>

      {rule.enabled && (
        rule.measurements.length === 0 ? (
          <div style={{ fontSize: '12px', color: 'var(--text3)', marginTop: '10px' }}>
            {rule.key === 'failed_logins'
              ? 'No failed sign-in attempts in the current window.'
              : rule.key === 'pending_approvals'
                ? 'No approval cases are past the limit.'
                : 'No data in the current window.'}
          </div>
        ) : (
          <div style={{ overflowX: 'auto', marginTop: '10px' }}>
            <table style={{ width: '100%', borderCollapse: 'collapse', fontSize: '12px' }}>
              <thead>
                <tr style={{ textAlign: 'left', color: 'var(--text3)', borderBottom: '1px solid var(--border)' }}>
                  <th style={{ padding: '6px 8px' }}>{rule.key === 'failed_logins' ? 'Account' : (network ? 'Hospital' : 'Your hospital')}</th>
                  <th style={{ padding: '6px 8px' }}>Value</th>
                  <th style={{ padding: '6px 8px' }}>Limit</th>
                  <th style={{ padding: '6px 8px' }}>Basis</th>
                  <th style={{ padding: '6px 8px' }}>State</th>
                </tr>
              </thead>
              <tbody>
                {rule.measurements.map((m, i) => (
                  <tr key={i} style={{ borderBottom: '1px solid var(--border)' }}>
                    <td style={{ padding: '6px 8px', fontWeight: 600 }}>{m.subject_label}</td>
                    <td style={{ padding: '6px 8px', fontWeight: 700, color: m.breached ? sev.color : 'var(--text1)' }}>{fmtValue(m.value, m.unit)}</td>
                    <td style={{ padding: '6px 8px', color: 'var(--text2)' }}>
                      {rule.key === 'age_deviation' ? `±${m.threshold} yrs`
                        : rule.key === 'survival_below_baseline' ? (m.threshold == null ? '—' : `≥ ${m.threshold}%`)
                        : rule.key === 'override_rate' ? `≤ ${m.threshold}%`
                        : `< ${m.threshold} ${m.unit}`}
                    </td>
                    <td style={{ padding: '6px 8px', color: 'var(--text3)' }}>{m.summary}</td>
                    <td style={{ padding: '6px 8px' }}>
                      {m.breached
                        ? <span style={{ color: sev.color, fontWeight: 700 }}>Over limit</span>
                        : !m.enough
                          ? <span style={{ color: 'var(--text3)' }} title="Below the minimum sample, so it is not judged">Too few to judge</span>
                          : <span style={{ color: 'var(--accent)' }}>Within limit</span>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )
      )}
    </div>
  );
};

/** Threshold editor. Read-only for everyone but the super admin. */
const Thresholds = ({ canConfigure, onSaved }) => {
  const [data, setData] = useState(null);
  const [draft, setDraft] = useState({});
  const [saving, setSaving] = useState(false);

  const load = useCallback(async () => {
    try {
      const d = await getGovernanceSettingsViaAPI();
      setData(d);
      setDraft({});
    } catch (e) {
      toast(e.message, 'error');
    }
  }, []);
  useEffect(() => { load(); }, [load]);

  if (!data) return <div className="card" style={{ padding: '24px', color: 'var(--text3)' }}>Loading thresholds…</div>;

  const valueOf = (rule, key, current) => draft[rule]?.[key] ?? current;
  const change = (rule, key, value) => setDraft(d => ({ ...d, [rule]: { ...(d[rule] || {}), [key]: value } }));
  const dirty = Object.keys(draft).length > 0;

  const save = async () => {
    // Numbers go as numbers so the server's whole-number check sees them as typed.
    const payload = {};
    for (const [rule, values] of Object.entries(draft)) {
      payload[rule] = {};
      for (const [k, v] of Object.entries(values)) {
        const param = data.rules.find(r => r.key === rule)?.params.find(p => p.key === k);
        payload[rule][k] = param?.type === 'number' && v !== '' ? Number(v) : v;
      }
    }
    setSaving(true);
    try {
      const r = await updateGovernanceSettingsViaAPI(payload);
      toast(r.changed ? `${r.changed} threshold${r.changed === 1 ? '' : 's'} saved and applied` : 'Nothing changed', 'success');
      setData(d => ({ ...d, rules: r.rules, history: r.history }));
      setDraft({});
      onSaved();
    } catch (e) {
      toast(e.message, 'error');
    } finally {
      setSaving(false);
    }
  };

  return (
    <div>
      {!canConfigure && (
        <div className="card" style={{ padding: '12px 14px', marginBottom: '12px', fontSize: '13px', color: 'var(--text2)', background: 'var(--surface2)' }}>
          These are the limits your hospital is measured against. Only the super admin can change them, so a hospital cannot adjust the limits it is held to.
        </div>
      )}

      {data.rules.map(rule => {
        const enabled = valueOf(rule.key, 'enabled', rule.enabled);
        return (
          <div key={rule.key} className="card" style={{ padding: '16px', marginBottom: '12px' }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', gap: '8px', flexWrap: 'wrap', alignItems: 'center' }}>
              <div style={{ display: 'flex', gap: '8px', alignItems: 'center', flexWrap: 'wrap' }}>
                <span style={{ fontWeight: 700, fontSize: '14px' }}>{rule.label}</span>
                <SeverityPill severity={rule.severity} />
              </div>
              <label style={{ display: 'flex', gap: '6px', alignItems: 'center', fontSize: '13px', cursor: canConfigure ? 'pointer' : 'default' }}>
                <input type="checkbox" checked={!!enabled} disabled={!canConfigure} onChange={e => change(rule.key, 'enabled', e.target.checked)} />
                {enabled ? 'On' : 'Off'}
              </label>
            </div>
            <div style={{ fontSize: '12px', color: 'var(--text3)', marginTop: '4px', lineHeight: 1.5 }}>{rule.description}</div>
            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(210px, 1fr))', gap: '10px', marginTop: '12px' }}>
              {rule.params.map(p => (
                <label key={p.key} style={{ fontSize: '12px', color: 'var(--text2)', fontWeight: 600 }}>
                  {p.label}
                  <div style={{ display: 'flex', gap: '6px', alignItems: 'center', marginTop: '4px' }}>
                    {p.type === 'select' ? (
                      <select className="form-input" value={valueOf(rule.key, p.key, p.value)} disabled={!canConfigure || !enabled}
                        onChange={e => change(rule.key, p.key, e.target.value)}>
                        {Object.entries(p.options).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
                      </select>
                    ) : (
                      <input className="form-input" type="number" min={p.min} max={p.max} step={p.integer ? 1 : 'any'}
                        value={valueOf(rule.key, p.key, p.value)} disabled={!canConfigure || !enabled}
                        onChange={e => change(rule.key, p.key, e.target.value)} style={{ maxWidth: '120px' }} />
                    )}
                    {p.unit && <span style={{ fontWeight: 400, color: 'var(--text3)' }}>{p.unit}</span>}
                  </div>
                  {p.type === 'number' && (
                    <div style={{ fontWeight: 400, color: 'var(--text3)', fontSize: '11px', marginTop: '2px' }}>
                      Default {p.default} · allowed {p.min}–{p.max}
                    </div>
                  )}
                </label>
              ))}
            </div>
          </div>
        );
      })}

      {canConfigure && (
        <div style={{ display: 'flex', gap: '8px', marginBottom: '16px' }}>
          <button className="btn btn-primary" onClick={save} disabled={!dirty || saving}>{saving ? 'Saving…' : 'Save and apply'}</button>
          <button className="btn btn-secondary" onClick={() => setDraft({})} disabled={!dirty || saving}>Discard changes</button>
        </div>
      )}

      <div className="card" style={{ padding: '16px' }}>
        <div style={{ fontWeight: 700, fontSize: '14px', marginBottom: '8px' }}>Change history</div>
        {data.history.length === 0 ? (
          <div style={{ fontSize: '12px', color: 'var(--text3)' }}>No threshold has been changed from its default.</div>
        ) : (
          <ul style={{ listStyle: 'none', margin: 0, padding: 0, fontSize: '12px' }}>
            {data.history.map(h => (
              <li key={h.id} style={{ padding: '6px 0', borderBottom: '1px solid var(--border)' }}>
                <span style={{ color: 'var(--text1)' }}>{h.description}</span>
                <span style={{ color: 'var(--text3)' }}> — {h.changed_by || 'unknown'}, {fmtDate(h.changed_at)}</span>
              </li>
            ))}
          </ul>
        )}
      </div>
    </div>
  );
};

/** Full alert record with filters and server-side paging. */
const History = ({ rules, network, canAcknowledge, noteMin, refreshKey, onAcknowledged }) => {
  const [filters, setFilters] = useState({ status: 'all', rule: 'all', severity: 'all', page: 1 });
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      setData(await getGovernanceAlertsViaAPI(filters));
    } catch (e) {
      toast(e.message, 'error');
    } finally {
      setLoading(false);
    }
  }, [filters]);
  useEffect(() => { load(); }, [load, refreshKey]);

  const set = (k, v) => setFilters(f => ({ ...f, [k]: v, page: k === 'page' ? v : 1 }));

  return (
    <div>
      <div style={{ display: 'flex', gap: '8px', flexWrap: 'wrap', marginBottom: '12px' }}>
        <select className="form-input" style={{ width: 'auto' }} value={filters.status} onChange={e => set('status', e.target.value)} aria-label="Status">
          <option value="all">All statuses</option>
          {Object.entries(STATUS).map(([k, s]) => <option key={k} value={k}>{s.label}</option>)}
        </select>
        <select className="form-input" style={{ width: 'auto' }} value={filters.rule} onChange={e => set('rule', e.target.value)} aria-label="Rule">
          <option value="all">All rules</option>
          {rules.map(r => <option key={r.key} value={r.key}>{r.short}</option>)}
        </select>
        <select className="form-input" style={{ width: 'auto' }} value={filters.severity} onChange={e => set('severity', e.target.value)} aria-label="Severity">
          <option value="all">All severities</option>
          <option value="critical">Critical</option>
          <option value="warning">Warning</option>
        </select>
      </div>

      {!data || loading ? (
        <div className="card" style={{ padding: '24px', color: 'var(--text3)' }}>Loading…</div>
      ) : data.data.length === 0 ? (
        <div className="card" style={{ padding: '24px', color: 'var(--text3)' }}>No alerts match these filters.</div>
      ) : (
        <>
          {data.data.map(a => (
            <AlertCard key={a.id} alert={a} network={network} canAcknowledge={canAcknowledge} noteMin={noteMin}
              onAcknowledged={() => { load(); onAcknowledged(); }} />
          ))}
          <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', fontSize: '12px', color: 'var(--text3)', gap: '8px', flexWrap: 'wrap' }}>
            <span>{data.meta.total} alert{data.meta.total === 1 ? '' : 's'} · page {data.meta.current_page} of {data.meta.last_page}</span>
            <div style={{ display: 'flex', gap: '6px' }}>
              <button className="btn btn-secondary" disabled={data.meta.current_page <= 1} onClick={() => set('page', data.meta.current_page - 1)}>Previous</button>
              <button className="btn btn-secondary" disabled={data.meta.current_page >= data.meta.last_page} onClick={() => set('page', data.meta.current_page + 1)}>Next</button>
            </div>
          </div>
        </>
      )}
    </div>
  );
};

const GovernanceAlerts = () => {
  const [tab, setTab] = useState('alerts');
  const [dash, setDash] = useState(null);
  const [loading, setLoading] = useState(true);
  const [now, setNow] = useState(Date.now());
  const [refreshKey, setRefreshKey] = useState(0);
  const inFlight = useRef(false);

  const load = useCallback(async ({ quiet = false } = {}) => {
    if (inFlight.current) return;
    inFlight.current = true;
    if (!quiet) setLoading(true);
    try {
      setDash(await getGovernanceDashboardViaAPI());
    } catch (e) {
      if (!quiet) toast(e.message, 'error');
    } finally {
      inFlight.current = false;
      setLoading(false);
    }
  }, []);

  useEffect(() => { load(); }, [load]);

  // Refresh about once a minute, and when the tab regains focus. Skipped while
  // the browser tab is hidden: pages stay mounted in this app, and polling a
  // page nobody is looking at would only keep the evaluator busy.
  const refreshMs = (dash?.refresh_seconds || 60) * 1000;
  useEffect(() => {
    const tick = () => { if (document.visibilityState === 'visible') load({ quiet: true }); };
    const id = setInterval(tick, refreshMs);
    window.addEventListener('focus', tick);
    return () => { clearInterval(id); window.removeEventListener('focus', tick); };
  }, [load, refreshMs]);

  // Keeps the "updated N s ago" label honest between polls.
  useEffect(() => {
    const id = setInterval(() => setNow(Date.now()), 10000);
    return () => clearInterval(id);
  }, []);

  const afterChange = () => { load({ quiet: true }); setRefreshKey(k => k + 1); };

  const network = !!dash?.network;
  const counts = dash?.counts || {};
  const tabs = [
    { id: 'alerts', label: `Needs attention${dash ? ` (${dash.attention.length})` : ''}` },
    { id: 'indicators', label: 'Indicators' },
    { id: 'history', label: 'Alert history' },
    { id: 'thresholds', label: 'Thresholds' },
  ];

  return (
    <div>
      <HelpPanel title="About governance alerts" defaultOpen={false}>
        <p><strong>What this watches:</strong> five rules over data the system already records — how often allocation decisions <strong>override</strong> the top-ranked candidate, whether a centre's <strong>post-transplant survival</strong> has fallen below the other centres', whether chosen recipients' <strong>ages</strong> differ from the waitlists the organs were offered to, <strong>repeated failed sign-ins</strong> on one account, and <strong>approval cases</strong> left waiting too long.</p>
        <p><strong>Thresholds</strong> are settings, not fixed numbers: the super admin can change any limit or switch a rule off on the Thresholds tab. Every change is recorded with who made it, and takes effect immediately.</p>
        <p><strong>Alerts are kept.</strong> An alert stays on record after its condition clears. <strong>Open</strong> means it still holds and nobody has acknowledged it; <strong>acknowledged</strong> means someone has said what was done but it still holds; <strong>cleared</strong> means it stopped by itself and still awaits acknowledgement; <strong>closed</strong> means both. Acknowledging requires a short note.</p>
        <p><strong>Small samples are not judged.</strong> Each rule has a minimum (for example, at least 5 decisions) below which it shows "too few to judge" instead of raising an alert, so one override out of two decisions is not reported as a 50% override rate.</p>
        <p><strong>Age deviation</strong> compares the average age of the recipients a hospital chose with the average age of the eligible waitlist recorded for each of those organs. A negative difference means younger recipients were chosen.</p>
        <p><strong>Refresh:</strong> the page updates about once a minute. Alerts are also checked every five minutes in the background, so they are raised even when nobody has this page open; critical ones are emailed.</p>
      </HelpPanel>

      {dash && (
        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(170px, 1fr))', gap: '12px', marginBottom: '16px' }}>
          <StatCard label="Open alerts" value={counts.open ?? 0} accent={counts.open ? 'var(--danger)' : 'var(--accent)'}
            sub={counts.open_critical ? `${counts.open_critical} critical` : 'None critical'} />
          <StatCard label="Acknowledged, still live" value={counts.acknowledged ?? 0} accent="var(--warning)" sub="Being dealt with" />
          <StatCard label="Cleared, not acknowledged" value={counts.cleared_unacknowledged ?? 0} accent="var(--primary)" sub="Stopped by itself; still needs review" />
          <StatCard label="All alerts on record" value={counts.total ?? 0} accent="var(--text2)"
            sub={`Updated ${ago(dash.evaluated_at, now)} · refreshes every minute`} />
        </div>
      )}

      <div style={{ display: 'flex', gap: '8px', marginBottom: '16px', flexWrap: 'wrap', alignItems: 'center' }}>
        {tabs.map(t => (
          <button
            key={t.id}
            className={`btn ${tab === t.id ? 'btn-primary' : 'btn-secondary'}`}
            style={{ minHeight: '38px', padding: '8px 16px', borderRadius: '8px', fontWeight: tab === t.id ? 700 : 600 }}
            onClick={() => setTab(t.id)}
          >
            {t.label}
          </button>
        ))}
      </div>

      {loading && !dash ? (
        <div className="card" style={{ padding: '30px', textAlign: 'center', color: 'var(--text3)' }}>Loading governance alerts…</div>
      ) : !dash ? (
        <div className="card" style={{ padding: '30px', textAlign: 'center', color: 'var(--text3)' }}>
          Governance alerts could not be loaded. <button className="btn btn-secondary" onClick={() => load()}>Try again</button>
        </div>
      ) : (
        <>
          {tab === 'alerts' && (
            <div>
              {dash.attention.length === 0 ? (
                <div className="card" style={{ padding: '24px', textAlign: 'center', color: 'var(--text2)' }}>
                  Nothing needs attention. Every alert on record has been acknowledged.
                </div>
              ) : dash.attention.map(a => (
                <AlertCard key={a.id} alert={a} network={network} canAcknowledge={dash.can_acknowledge} noteMin={dash.note_min} onAcknowledged={afterChange} />
              ))}

              {dash.acknowledged.length > 0 && (
                <>
                  <div style={{ fontWeight: 700, fontSize: '13px', color: 'var(--text2)', margin: '18px 0 8px' }}>
                    Acknowledged and still live ({dash.acknowledged.length})
                  </div>
                  {dash.acknowledged.map(a => (
                    <AlertCard key={a.id} alert={a} network={network} canAcknowledge={false} noteMin={dash.note_min} onAcknowledged={afterChange} />
                  ))}
                </>
              )}
              {!dash.can_acknowledge && (
                <div style={{ fontSize: '12px', color: 'var(--text3)', marginTop: '8px' }}>Auditors have read-only access; hospital administration acknowledges alerts.</div>
              )}
            </div>
          )}

          {tab === 'indicators' && dash.rules.map(r => <RuleIndicator key={r.key} rule={r} network={network} />)}

          {tab === 'history' && (
            <History rules={dash.rules} network={network} canAcknowledge={dash.can_acknowledge} noteMin={dash.note_min}
              refreshKey={refreshKey} onAcknowledged={() => load({ quiet: true })} />
          )}

          {tab === 'thresholds' && <Thresholds canConfigure={dash.can_configure} onSaved={afterChange} />}
        </>
      )}
    </div>
  );
};

export default GovernanceAlerts;
