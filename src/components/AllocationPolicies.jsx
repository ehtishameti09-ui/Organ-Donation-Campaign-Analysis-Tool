import { useEffect, useState } from 'react';
import { getAllocationPoliciesViaAPI, createAllocationPolicyViaAPI, activateAllocationPolicyViaAPI } from '../utils/api';
import { toast } from '../utils/toast';
import { codeProblem, firstTextError } from '../utils/validation';
import HelpPanel from './HelpPanel';
import { CheckedInput, CheckedArea } from './CheckedField';

export const SCORE_COLORS = {
  urgency:  '#d63e3e',
  waiting:  '#e8900a',
  survival: '#0eb07a',
  age:      '#7c5cbf',
  distance: '#1a5c9e',
};

/**
 * The list of policy versions. Everyone who runs matching can read it; only the
 * super admin can add or activate one, because it ranks for every hospital.
 */
export const PolicyVersions = ({ policies, onChange, canManage = false }) => {
  const [confirmId, setConfirmId] = useState(null);
  const [showCreate, setShowCreate] = useState(false);
  const [newPolicy, setNewPolicy] = useState({
    version: '', name: '', description: '',
    weights: { urgency: 35, waiting: 20, survival: 20, age: 10, distance: 15 },
    activate: false,
  });

  const weightSum = Object.values(newPolicy.weights).reduce((a, b) => a + Number(b), 0);

  const handleCreate = async () => {
    if (!newPolicy.version || !newPolicy.name) {
      toast('Version and name required', 'warning');
      return;
    }
    const policyError = firstTextError([
      [newPolicy.name, 'Policy name', { mode: 'label', required: true, max: 100 }],
      [newPolicy.description, 'Description', { max: 500 }],
    ]);
    if (codeProblem(newPolicy.version)) { toast(`Version: ${codeProblem(newPolicy.version)}`, 'error'); return; }
    if (Object.values(newPolicy.weights).some((w) => w === '' || Number(w) < 0)) { toast('Every weight must be 0 or more.', 'error'); return; }
    if (policyError) { toast(policyError, 'error'); return; }
    if (Math.abs(weightSum - 100) > 0.01) {
      toast(`Weights must sum to 100 (got ${weightSum})`, 'error');
      return;
    }
    try {
      await createAllocationPolicyViaAPI({
        ...newPolicy,
        weights: {
          urgency: Number(newPolicy.weights.urgency),
          waiting: Number(newPolicy.weights.waiting),
          survival: Number(newPolicy.weights.survival),
          age: Number(newPolicy.weights.age),
          distance: Number(newPolicy.weights.distance),
        },
      });
      toast('Policy created', 'success');
      setShowCreate(false);
      setNewPolicy({ version: '', name: '', description: '', weights: { urgency: 35, waiting: 20, survival: 20, age: 10, distance: 15 }, activate: false });
      onChange();
    } catch (e) {
      toast(e.message, 'error');
    }
  };

  const handleActivate = async (id) => {
    try {
      await activateAllocationPolicyViaAPI(id);
      toast('Policy activated. Every hospital now ranks with it.', 'success');
      setConfirmId(null);
      onChange();
    } catch (e) {
      toast(e.message, 'error');
    }
  };

  return (
    <div>
      <HelpPanel title="How Policy Versions work">
        <p><strong>What a policy is:</strong> A 5-number recipe that tells the engine how to score recipients. The five numbers (weights) must add up to 100:</p>
        <ul style={{ marginTop: '4px', paddingLeft: '20px' }}>
          <li><strong>Urgency</strong> — clinical severity (urgency_score 0–10)</li>
          <li><strong>Waiting</strong> — days on the waitlist (capped at 365 for full points)</li>
          <li><strong>Survival</strong> — predicted post-transplant survival estimate</li>
          <li><strong>Age</strong> — favours younger productive-life recipients (peaks 18–40)</li>
          <li><strong>Distance</strong> — how close the recipient's hospital is to the donor's</li>
        </ul>
        <p style={{ marginTop: '8px' }}><strong>Why versioning matters:</strong> Once a policy is created, it is <em>immutable</em>. Every run permanently snapshots which policy + weights were used. This makes research reproducible and creates a complete audit trail.</p>
        <p style={{ marginTop: '8px' }}><strong>Active policy:</strong> Only one policy is active at a time — every hospital's Auto-Match and Manual Run use it. Only the super admin can switch it, so no hospital can favour its own patients.</p>
        {canManage && (
          <p style={{ marginTop: '8px' }}><strong>Creating a new version:</strong> Click <em>+ New Policy</em>, set a version label (e.g. <code>2.0-pediatric</code>), name, weights summing to 100, and optionally activate immediately.</p>
        )}
      </HelpPanel>

      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '16px' }}>
        <div>
          <h3 style={{ margin: 0 }}>Policy Versions</h3>
          <div style={{ fontSize: '12px', color: 'var(--text2)' }}>
            Each policy is an immutable weight configuration — runs reference these for reproducibility.
          </div>
        </div>
        {canManage && (
          <button className="btn btn-primary btn-sm" onClick={() => setShowCreate(!showCreate)}>
            {showCreate ? '✕ Cancel' : '+ New Policy'}
          </button>
        )}
      </div>

      {canManage && showCreate && (
        <div className="card" style={{ marginBottom: '16px', borderLeft: '3px solid var(--primary)' }}>
          <div className="card-header"><div className="card-title">New Policy Version</div></div>
          <div className="stack-sm" style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '12px', marginBottom: '12px' }}>
            <div>
              <label className="form-label">Version *</label>
              <CheckedInput kind="code" max={30} className="form-input" placeholder="e.g. 2.0-pediatric"
                value={newPolicy.version} onChange={e => setNewPolicy({ ...newPolicy, version: e.target.value })} />
            </div>
            <div>
              <label className="form-label">Name *</label>
              <CheckedInput kind="label" label="Policy name" max={100} className="form-input" placeholder="e.g. Pediatric Priority Policy"
                value={newPolicy.name} onChange={e => setNewPolicy({ ...newPolicy, name: e.target.value })} />
            </div>
          </div>
          <div style={{ marginBottom: '12px' }}>
            <label className="form-label">Description</label>
            <CheckedArea label="Description" max={500} className="form-input" rows="2"
              value={newPolicy.description} onChange={e => setNewPolicy({ ...newPolicy, description: e.target.value })} />
          </div>
          <label className="form-label">Weights (must total 100)</label>
          <div className="pairs-sm" style={{ display: 'grid', gridTemplateColumns: 'repeat(5, 1fr)', gap: '10px', marginBottom: '8px' }}>
            {['urgency', 'waiting', 'survival', 'age', 'distance'].map(k => (
              <div key={k}>
                <div style={{ fontSize: '11px', color: 'var(--text2)', textTransform: 'capitalize', marginBottom: '4px' }}>{k}</div>
                <CheckedInput kind="number" label="Weight" type="number" min="0" max="100" className="form-input"
                  value={newPolicy.weights[k]}
                  onChange={e => setNewPolicy({ ...newPolicy, weights: { ...newPolicy.weights, [k]: e.target.value } })} />
              </div>
            ))}
          </div>
          <div style={{
            fontSize: '12px', padding: '6px 10px', borderRadius: '4px',
            background: Math.abs(weightSum - 100) < 0.01 ? '#e6f7ed' : '#fff3e0',
            color: Math.abs(weightSum - 100) < 0.01 ? '#0a8043' : '#a65a00',
            marginBottom: '12px',
          }}>
            Sum: {weightSum} {Math.abs(weightSum - 100) < 0.01 ? '✓' : `(must be 100, off by ${100 - weightSum})`}
          </div>
          <label style={{ display: 'flex', alignItems: 'center', gap: '8px', marginBottom: '12px' }}>
            <input type="checkbox" checked={newPolicy.activate}
              onChange={e => setNewPolicy({ ...newPolicy, activate: e.target.checked })} />
            <span style={{ fontSize: '13px' }}>Activate immediately, for every hospital (replaces the active policy)</span>
          </label>
          <button className="btn btn-primary" onClick={handleCreate}>Create Policy</button>
        </div>
      )}

      <div style={{ display: 'grid', gap: '10px' }}>
        {policies.map(p => (
          <div key={p.id} className="card" style={{
            borderLeft: p.is_active ? '4px solid #0eb07a' : '4px solid transparent',
          }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', gap: '12px' }}>
              <div style={{ flex: 1 }}>
                <div style={{ display: 'flex', alignItems: 'center', flexWrap: 'wrap', gap: '2px 10px', marginBottom: '4px' }}>
                  <strong>{p.version}</strong>
                  <span style={{ fontSize: '14px' }}>{p.name}</span>
                  {p.is_active && <span className="badge badge-green">ACTIVE</span>}
                </div>
                {p.description && (
                  <div style={{ fontSize: '12px', color: 'var(--text2)', marginBottom: '8px' }}>{p.description}</div>
                )}
                <div style={{ display: 'flex', gap: '12px', flexWrap: 'wrap' }}>
                  {Object.entries(p.weights).map(([k, v]) => (
                    <span key={k} style={{
                      fontSize: '11px', padding: '3px 8px',
                      background: SCORE_COLORS[k] + '22',
                      color: SCORE_COLORS[k], borderRadius: '4px', fontWeight: '600',
                    }}>
                      {k}: {v}
                    </span>
                  ))}
                </div>
              </div>
              {canManage && !p.is_active && (confirmId === p.id ? (
                <div style={{ display: 'flex', gap: '6px', flexShrink: 0 }}>
                  <button className="btn btn-sm btn-primary" onClick={() => handleActivate(p.id)}>Use for every hospital</button>
                  <button className="btn btn-sm btn-ghost" onClick={() => setConfirmId(null)}>Cancel</button>
                </div>
              ) : (
                <button className="btn btn-sm btn-outline" onClick={() => setConfirmId(p.id)}>
                  Activate
                </button>
              ))}
            </div>
          </div>
        ))}
      </div>
    </div>
  );
};

/** The super admin's page. */
const AllocationPolicies = () => {
  const [policies, setPolicies] = useState(null);

  const load = () => getAllocationPoliciesViaAPI()
    .then(r => setPolicies(r.data || []))
    .catch(e => toast(e.message, 'error'));
  useEffect(() => { load(); }, []);

  if (!policies) return <div style={{ padding: '40px', textAlign: 'center', color: 'var(--text2)' }}>Loading policies…</div>;

  return <PolicyVersions policies={policies} onChange={load} canManage />;
};

export default AllocationPolicies;
