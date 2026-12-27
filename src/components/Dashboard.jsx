import { useEffect, useRef, useState } from 'react';
import { Chart, registerables } from 'chart.js';
import {
  getRecentActivities,
  getAllUsers, getDonors, getRecipients, getVerificationMetrics, getChartData,
  getDashboardSummary,
  getHospitalAssignedCases, hospitalReviewCase,
} from '../utils/auth';
import { toast } from '../utils/toast';
import { firstTextError } from '../utils/validation';
import { reviewDocumentViaAPI } from '../utils/api';
import Pagination, { usePagination } from './Pagination';
import DocumentViewer from './DocumentViewer';
import { DonorDashboard, RecipientDashboard } from './MyCaseDashboard';
import { PatientUpdatesPanel } from './PatientUpdates';
import { CheckedArea } from './CheckedField';

Chart.register(...registerables);

// ============================================================
// STAT CARD
// ============================================================
const StatCard = ({ value, label, color, change, direction, icon, subtext }) => {
  const colors = {
    blue: { bg: 'var(--primary-light)', fg: 'var(--primary)' },
    green: { bg: 'var(--accent-light)', fg: 'var(--accent)' },
    amber: { bg: 'var(--warning-light)', fg: 'var(--warning)' },
    red: { bg: 'var(--danger-light)', fg: 'var(--danger)' },
    purple: { bg: '#f3f0ff', fg: '#7c5cbf' }
  };
  const c = colors[color] || colors.blue;
  return (
    <div className="stat-card">
      <div className="stat-icon" style={{ background: c.bg, color: c.fg }}>
        <svg viewBox="0 0 24 24" strokeWidth="1.8" fill="none" stroke="currentColor">{icon}</svg>
      </div>
      <div className="stat-value">{value}</div>
      <div className="stat-label">{label}</div>
      {change && (
        <div className={`stat-change ${direction === 'up' ? 'up' : direction === 'down' ? 'down' : 'neutral'}`}>
          {direction === 'up' ? '↑' : direction === 'down' ? '↓' : ''} {change}
        </div>
      )}
      {subtext && <div style={{ fontSize: '11px', color: 'var(--text3)', marginTop: '4px' }}>{subtext}</div>}
    </div>
  );
};

// ============================================================
// ACTIVITY ITEM
// ============================================================
const ActivityItem = ({ icon, action, user, time }) => (
  <div style={{ display: 'flex', alignItems: 'flex-start', gap: '12px', padding: '10px 0', borderBottom: '1px solid var(--border)' }}>
    <div style={{ width: '32px', height: '32px', background: 'var(--surface2)', borderRadius: '8px', display: 'flex', alignItems: 'center', justifyContent: 'center', fontSize: '16px', flexShrink: 0 }}>
      {icon}
    </div>
    <div style={{ flex: 1, minWidth: 0 }}>
      <div style={{ fontSize: '13px', fontWeight: '500', color: 'var(--text1)' }}>{action}</div>
      <div style={{ fontSize: '11px', color: 'var(--text3)', marginTop: '2px' }}>{user}</div>
    </div>
    <div style={{ fontSize: '11px', color: 'var(--text3)', flexShrink: 0, whiteSpace: 'nowrap' }}>{time}</div>
  </div>
);

// ============================================================
// APPROVAL PROGRESS TRACKER
// ============================================================
const HospitalProgressTracker = ({ status }) => {
  const steps = [
    { key: 'created', label: 'Account Created', icon: '✓' },
    { key: 'submitted', label: 'Documents Submitted', icon: '✓' },
    { key: 'review', label: 'Under Review', icon: '⏳' },
    { key: 'approved', label: 'Approved / Action Required', icon: '🏥' },
  ];

  const getStepStatus = (key) => {
    if (status === 'pending') {
      if (key === 'created' || key === 'submitted') return 'done';
      if (key === 'review') return 'current';
      return 'pending';
    }
    if (status === 'info_requested') {
      if (key === 'created' || key === 'submitted' || key === 'review') return 'done';
      if (key === 'approved') return 'action';
      return 'pending';
    }
    if (status === 'approved') {
      return 'done';
    }
    if (status === 'rejected') {
      if (key === 'created' || key === 'submitted' || key === 'review') return 'done';
      if (key === 'approved') return 'rejected';
      return 'done';
    }
    return 'pending';
  };

  const getColor = (st) => {
    if (st === 'done') return '#0eb07a';
    if (st === 'current') return '#1a5c9e';
    if (st === 'action') return '#e8900a';
    if (st === 'rejected') return '#d63e3e';
    return '#e2e6ed';
  };

  return (
    <div style={{ padding: '20px 0' }}>
      <div style={{ display: 'flex', alignItems: 'flex-start', justifyContent: 'center', gap: '0' }}>
        {steps.map((step, i) => {
          const st = getStepStatus(step.key);
          const color = getColor(st);
          return (
            <div key={step.key} style={{ display: 'flex', alignItems: 'flex-start', flex: i < steps.length - 1 ? 1 : 'none' }}>
              <div style={{ textAlign: 'center', minWidth: '70px' }}>
                <div style={{ width: '40px', height: '40px', borderRadius: '50%', background: color, display: 'flex', alignItems: 'center', justifyContent: 'center', margin: '0 auto 8px', color: st === 'pending' ? 'var(--text3)' : '#fff', fontSize: '16px', fontWeight: '700', transition: 'all .3s' }}>
                  {st === 'done' ? '✓' : st === 'action' ? '!' : st === 'rejected' ? '✗' : i + 1}
                </div>
                <div style={{ fontSize: '11px', fontWeight: '600', color: st === 'pending' ? 'var(--text3)' : st === 'current' ? 'var(--primary)' : st === 'action' ? 'var(--warning)' : st === 'rejected' ? 'var(--danger)' : 'var(--accent)', lineHeight: '1.3', whiteSpace: 'pre-wrap', textAlign: 'center' }}>
                  {step.label.replace(' / ', '\n/ ')}
                </div>
              </div>
              {i < steps.length - 1 && (
                <div style={{ flex: 1, height: '3px', background: st === 'done' ? '#0eb07a' : 'var(--border)', marginTop: '18px', borderRadius: '2px', transition: 'background .3s' }}></div>
              )}
            </div>
          );
        })}
      </div>
    </div>
  );
};

// ============================================================
// HOSPITAL CASES PANEL — for hospital to review submitted donor/recipient cases
// ============================================================
const HospitalCasesPanel = ({ hospitalId, hospitalUser }) => {
  const [cases, setCases] = useState([]);
  const [filter, setFilter] = useState('pending'); // pending | all | approved | rejected
  const [selectedCase, setSelectedCase] = useState(null);
  const [reviewAction, setReviewAction] = useState(null); // 'approve' | 'reject' | 'request_info'
  const [reviewNotes, setReviewNotes] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [viewerDoc, setViewerDoc] = useState(null);

  const loadCases = async () => {
    const data = await getHospitalAssignedCases(hospitalId);
    setCases(data);
  };

  useEffect(() => {
    loadCases();
  }, [hospitalId]);

  const filtered = cases.filter(c => {
    if (filter === 'all') return true;
    if (filter === 'pending') return c.status === 'submitted' || c.status === 'info_requested';
    if (filter === 'approved') return c.status === 'approved';
    if (filter === 'rejected') return c.status === 'rejected';
    return true;
  });

  const casesPg = usePagination(filtered, 15);

  // Switching tabs (filter) snaps back to page 1 so the user doesn't land on an empty page
  useEffect(() => { casesPg.setPage(1); }, [filter]);

  // Resolve a document to a viewable blob URL — handles legacy inline base64
  // (doc.data) and the secure API URL (doc.url, fetched with the auth token).
  const fetchDocBlob = async (doc) => {
    if (doc.data) return doc.data;
    if (!doc.url) throw new Error('Document has no source');
    const token = localStorage.getItem('odcat_token');
    const r = await fetch(doc.url, { headers: { Authorization: `Bearer ${token}` } });
    if (!r.ok) throw new Error(`Could not load document (${r.status})`);
    return URL.createObjectURL(await r.blob());
  };
  const viewDoc = (doc) => setViewerDoc(doc);
  const downloadDoc = async (doc) => {
    try {
      const url = await fetchDocBlob(doc);
      const a = document.createElement('a');
      a.href = url; a.download = doc.name || 'document'; a.click();
      if (!doc.data) setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch (e) { toast(e.message || 'Could not download document.', 'error'); }
  };
  const [docBusy, setDocBusy] = useState('');
  const reviewDoc = async (doc, status) => {
    let notes = '';
    if (status === 'rejected') {
      notes = window.prompt('Reason for rejecting this document (the user will see this and can re-upload):', '');
      if (notes === null) return;            // cancelled
      if (!notes.trim()) { toast('A reason is required to reject a document.', 'error'); return; }
    }
    setDocBusy(doc.id);
    try {
      await reviewDocumentViaAPI(doc.id, status, notes);
      toast(`Document ${status === 'approved' ? 'approved' : 'rejected'}.`, 'success');
      const fresh = await getHospitalAssignedCases(hospitalId);
      setCases(fresh);
      setSelectedCase(prev => prev ? (fresh.find(c => c.id === prev.id) || prev) : prev);
    } catch (e) {
      toast(e.message || 'Document review failed.', 'error');
    } finally {
      setDocBusy('');
    }
  };

  const handleReviewSubmit = async () => {
    if (!selectedCase || !reviewAction) return;
    if ((reviewAction === 'reject' || reviewAction === 'request_info') && !reviewNotes.trim()) {
      toast('Please provide notes/reason for this action.', 'error');
      return;
    }
    const notesError = firstTextError([[reviewNotes, 'Notes', {}]]);
    if (notesError) { toast(notesError, 'error'); return; }
    setSubmitting(true);
    try {
      await hospitalReviewCase(selectedCase.id, reviewAction, reviewNotes, hospitalId, selectedCase.role);
      const labels = { approve: 'approved', reject: 'rejected', request_info: 'flagged for additional info' };
      toast(`Case ${labels[reviewAction]} successfully.`, 'success');
      setSelectedCase(null);
      setReviewAction(null);
      setReviewNotes('');
      loadCases();
    } catch (err) {
      toast(err.message || 'Action failed.', 'error');
    }
    setSubmitting(false);
  };

  const statusBadge = (status) => {
    const map = {
      submitted: { cls: 'badge-blue', label: 'Submitted' },
      info_requested: { cls: 'badge-amber', label: 'Info Requested' },
      approved: { cls: 'badge-green', label: 'Approved' },
      rejected: { cls: 'badge-red', label: 'Rejected' },
      registered: { cls: 'badge-gray', label: 'Registered' },
    };
    const cfg = map[status] || map.registered;
    return <span className={`badge ${cfg.cls}`}>{cfg.label}</span>;
  };

  return (
    <div className="card" style={{ marginBottom: '20px' }}>
      <div className="card-header" style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', flexWrap: 'wrap', gap: '12px' }}>
        <div>
          <div className="card-title">📋 Donor &amp; Recipient Cases</div>
          <div className="card-sub">Review and manage cases submitted to your hospital</div>
        </div>
        <div style={{ display: 'flex', gap: '6px', flexWrap: 'wrap' }}>
          {[
            { id: 'pending', label: 'Pending', count: cases.filter(c => c.status === 'submitted' || c.status === 'info_requested').length },
            { id: 'approved', label: 'Approved', count: cases.filter(c => c.status === 'approved').length },
            { id: 'rejected', label: 'Rejected', count: cases.filter(c => c.status === 'rejected').length },
            { id: 'all', label: 'All', count: cases.length },
          ].map(t => (
            <button key={t.id} onClick={() => setFilter(t.id)}
              style={{
                padding: '6px 12px', borderRadius: '999px', fontSize: '12px', fontWeight: '600',
                border: `1.5px solid ${filter === t.id ? 'var(--primary)' : 'var(--border)'}`,
                background: filter === t.id ? 'var(--primary)' : 'var(--surface)',
                color: filter === t.id ? '#fff' : 'var(--text2)', cursor: 'pointer'
              }}>
              {t.label} ({t.count})
            </button>
          ))}
        </div>
      </div>

      {filtered.length === 0 ? (
        <div style={{ padding: '40px 20px', textAlign: 'center', color: 'var(--text3)' }}>
          <div style={{ fontSize: '40px', marginBottom: '8px' }}>📭</div>
          <div style={{ fontSize: '14px', fontWeight: '600', color: 'var(--text2)' }}>No cases in this category</div>
          <div style={{ fontSize: '12px', marginTop: '4px' }}>Cases submitted by donors and recipients to your hospital will appear here.</div>
        </div>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Patient</th>
                <th>Type</th>
                <th>Blood / Organ</th>
                <th>Status</th>
                <th>Submitted</th>
                <th>Action</th>
              </tr>
            </thead>
            <tbody>
              {casesPg.slice.map(c => (
                <tr key={c.id}>
                  <td>
                    <div style={{ fontWeight: '600', fontSize: '13px' }}>{c.name}</div>
                    <div style={{ fontSize: '11px', color: 'var(--text3)' }}>{c.email}</div>
                  </td>
                  <td>
                    <span className={`badge ${c.role === 'donor' ? 'badge-green' : 'badge-blue'}`}>
                      {c.role === 'donor' ? '❤️ Donor' : '🏥 Recipient'}
                    </span>
                  </td>
                  <td style={{ fontSize: '12px' }}>
                    <div><strong>{c.bloodType || '—'}</strong></div>
                    <div style={{ color: 'var(--text3)' }}>{c.role === 'donor' ? (c.pledgedOrgans || []).slice(0, 2).join(', ') || '—' : c.organNeeded || '—'}</div>
                  </td>
                  <td>{statusBadge(c.status)}</td>
                  <td style={{ fontSize: '11px', color: 'var(--text3)' }}>
                    {c.submissionDate ? new Date(c.submissionDate).toLocaleDateString() : '—'}
                  </td>
                  <td>
                    <button className="btn btn-sm btn-outline" onClick={() => setSelectedCase(c)}>
                      Review
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          <div style={{ padding: '0 12px 12px' }}>
            <Pagination page={casesPg.page} setPage={casesPg.setPage} totalPages={casesPg.totalPages} total={casesPg.total} pageSize={casesPg.pageSize} label="cases" />
          </div>
        </div>
      )}

      {/* Review Modal */}
      {selectedCase && (
        <div className="modal-overlay show" onClick={() => { setSelectedCase(null); setReviewAction(null); setReviewNotes(''); }}>
          <div className="modal" style={{ maxWidth: '720px', width: '95%' }} onClick={e => e.stopPropagation()}>
            <div className="modal-header">
              <div>
                <h3>{selectedCase.role === 'donor' ? '❤️ Donor' : '🏥 Recipient'} Case Review</h3>
                <div style={{ fontSize: '12px', color: 'var(--text3)' }}>Patient ID: {selectedCase.id}</div>
              </div>
              <button className="modal-close" onClick={() => { setSelectedCase(null); setReviewAction(null); setReviewNotes(''); }}>✕</button>
            </div>

            <div style={{ padding: '20px 24px', maxHeight: '60vh', overflowY: 'auto' }}>
              {(() => {
                const isGuardianCase = selectedCase.role === 'recipient' && selectedCase.accountType === 'guardian';
                // For a guardian case the account holder is the parent; the clinical
                // record (CNIC/DOB/gender/blood/address) belongs to the CHILD patient.
                const patientDisplayName = isGuardianCase
                  ? (selectedCase.patientName || '—')
                  : selectedCase.name;
                return (
                  <>
                    {isGuardianCase && (
                      <div style={{
                        marginBottom: '16px', padding: '8px 12px', borderRadius: 'var(--radius)',
                        background: 'var(--primary-light)', border: '1px solid rgba(26,92,158,.2)',
                        fontSize: '12px', color: 'var(--primary)', fontWeight: '600',
                      }}>
                        👨‍👩‍👧 Parent / Guardian account — the patient is a minor managed by a guardian.
                      </div>
                    )}

                    {/* Patient (the child, for guardian cases) */}
                    <div style={{ marginBottom: '20px' }}>
                      <h4 style={{ fontSize: '12px', textTransform: 'uppercase', color: 'var(--primary)', letterSpacing: '.5px', marginBottom: '10px' }}>
                        {isGuardianCase ? 'Patient (Child) Information' : 'Patient Information'}
                      </h4>
                      <div className="stack-sm" style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '10px', fontSize: '13px' }}>
                        {[
                          [isGuardianCase ? 'Patient Name (Child)' : 'Name', patientDisplayName],
                          [isGuardianCase ? "Child's CNIC / B-Form" : 'CNIC', selectedCase.cnic],
                          ['Age', selectedCase.age],
                          ['Gender', selectedCase.gender],
                          ['Blood Type', selectedCase.bloodType],
                          ['DOB', selectedCase.dob],
                          ['Address', selectedCase.address],
                          ...(isGuardianCase ? [] : [['Email', selectedCase.email], ['Phone', selectedCase.phone]]),
                        ].filter(([, v]) => v).map(([label, val]) => (
                          <div key={label} style={{ background: 'var(--surface2)', padding: '8px 12px', borderRadius: 'var(--radius)' }}>
                            <div style={{ fontSize: '10px', color: 'var(--text3)', textTransform: 'uppercase', fontWeight: '600' }}>{label}</div>
                            <div style={{ fontSize: '13px', fontWeight: '600' }}>{val}</div>
                          </div>
                        ))}
                      </div>
                    </div>

                    {/* Guardian (account holder) — only for guardian cases */}
                    {isGuardianCase && (
                      <div style={{ marginBottom: '20px' }}>
                        <h4 style={{ fontSize: '12px', textTransform: 'uppercase', color: 'var(--primary)', letterSpacing: '.5px', marginBottom: '10px' }}>Guardian (Account Holder)</h4>
                        <div className="stack-sm" style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '10px', fontSize: '13px' }}>
                          {[
                            ['Guardian Name', selectedCase.guardianName || selectedCase.name],
                            ['Relationship to Patient', selectedCase.guardianRelationship],
                            ['Guardian CNIC', selectedCase.guardianCnic],
                            ['Guardian Phone', selectedCase.guardianPhone || selectedCase.phone],
                            ['Account Email', selectedCase.email],
                          ].filter(([, v]) => v).map(([label, val]) => (
                            <div key={label} style={{ background: 'var(--surface2)', padding: '8px 12px', borderRadius: 'var(--radius)' }}>
                              <div style={{ fontSize: '10px', color: 'var(--text3)', textTransform: 'uppercase', fontWeight: '600' }}>{label}</div>
                              <div style={{ fontSize: '13px', fontWeight: '600' }}>{val}</div>
                            </div>
                          ))}
                        </div>
                      </div>
                    )}
                  </>
                );
              })()}

              {/* Emergency Contact */}
              {selectedCase.emergencyContactName && (
                <div style={{ marginBottom: '20px' }}>
                  <h4 style={{ fontSize: '12px', textTransform: 'uppercase', color: 'var(--primary)', letterSpacing: '.5px', marginBottom: '10px' }}>Emergency Contact</h4>
                  <div style={{ background: 'var(--surface2)', padding: '12px', borderRadius: 'var(--radius)', fontSize: '13px' }}>
                    {selectedCase.emergencyContactName} ({selectedCase.emergencyContactRelation || 'Relation N/A'}) — {selectedCase.emergencyContactPhone}
                  </div>
                </div>
              )}

              {/* Donor-specific */}
              {selectedCase.role === 'donor' && (
                <div style={{ marginBottom: '20px' }}>
                  <h4 style={{ fontSize: '12px', textTransform: 'uppercase', color: 'var(--primary)', letterSpacing: '.5px', marginBottom: '10px' }}>Donation Pledge</h4>
                  <div style={{ background: 'var(--accent-light)', padding: '12px', borderRadius: 'var(--radius)', fontSize: '13px' }}>
                    <div><strong>Organs Pledged:</strong> {(selectedCase.pledgedOrgans || []).join(', ') || '—'}</div>
                    <div><strong>Donation Type:</strong> {selectedCase.donationType || '—'}</div>
                    <div><strong>Family Informed:</strong> {selectedCase.familyInformed ? 'Yes' : 'No'}</div>
                    {selectedCase.nextOfKin && <div><strong>Next of Kin:</strong> {selectedCase.nextOfKin}</div>}
                  </div>
                </div>
              )}

              {/* Recipient-specific */}
              {selectedCase.role === 'recipient' && (
                <div style={{ marginBottom: '20px' }}>
                  <h4 style={{ fontSize: '12px', textTransform: 'uppercase', color: 'var(--primary)', letterSpacing: '.5px', marginBottom: '10px' }}>Transplant Case</h4>
                  <div style={{ background: 'var(--primary-light)', padding: '12px', borderRadius: 'var(--radius)', fontSize: '13px' }}>
                    <div><strong>Organ Needed:</strong> {selectedCase.organNeeded || '—'}</div>
                    <div><strong>Diagnosis:</strong> {selectedCase.diagnosis || '—'}</div>
                    <div><strong>Urgency:</strong> {selectedCase.urgencyScore || '—'}/10</div>
                    {selectedCase.treatingDoctor && <div><strong>Treating Doctor:</strong> {selectedCase.treatingDoctor}</div>}
                    {selectedCase.currentHospital && <div><strong>Current Hospital:</strong> {selectedCase.currentHospital}</div>}
                  </div>
                </div>
              )}

              {/* Medical History */}
              {(selectedCase.medicalHistory || selectedCase.currentMedications) && (
                <div style={{ marginBottom: '20px' }}>
                  <h4 style={{ fontSize: '12px', textTransform: 'uppercase', color: 'var(--primary)', letterSpacing: '.5px', marginBottom: '10px' }}>Medical Background</h4>
                  {selectedCase.medicalHistory && (
                    <div style={{ background: 'var(--surface2)', padding: '12px', borderRadius: 'var(--radius)', fontSize: '13px', marginBottom: '8px' }}>
                      <strong>History:</strong> {selectedCase.medicalHistory}
                    </div>
                  )}
                  {selectedCase.currentMedications && (
                    <div style={{ background: 'var(--surface2)', padding: '12px', borderRadius: 'var(--radius)', fontSize: '13px' }}>
                      <strong>Current Medications:</strong> {selectedCase.currentMedications}
                    </div>
                  )}
                </div>
              )}

              {/* Profile Change History */}
              {(selectedCase.profileChangelog || []).length > 0 && (
                <div style={{ marginBottom: '20px' }}>
                  <h4 style={{ fontSize: '12px', textTransform: 'uppercase', color: 'var(--warning)', letterSpacing: '.5px', marginBottom: '10px' }}>
                    ✏️ Profile Change History ({selectedCase.profileChangelog.length} update{selectedCase.profileChangelog.length !== 1 ? 's' : ''})
                  </h4>
                  <div style={{ display: 'flex', flexDirection: 'column', gap: '10px' }}>
                    {[...selectedCase.profileChangelog].reverse().map((entry, i) => (
                      <div key={i} style={{ border: '1px solid var(--warning-light)', borderRadius: 'var(--radius)', overflow: 'hidden' }}>
                        <div style={{ background: 'var(--warning-light)', padding: '6px 12px', fontSize: '11px', fontWeight: '600', color: 'var(--warning)', display: 'flex', justifyContent: 'space-between' }}>
                          <span>Update #{selectedCase.profileChangelog.length - i}</span>
                          <span>{new Date(entry.changedAt).toLocaleString('en-PK', { dateStyle: 'medium', timeStyle: 'short' })}</span>
                        </div>
                        <div style={{ padding: '8px 12px', display: 'flex', flexDirection: 'column', gap: '6px' }}>
                          {entry.fields.map((f, j) => (
                            <div key={j} style={{ fontSize: '12px', display: 'grid', gridTemplateColumns: '120px 1fr 1fr', gap: '8px', alignItems: 'start' }}>
                              <span style={{ fontWeight: '600', color: 'var(--text2)', fontSize: '11px', paddingTop: '2px' }}>{f.label}</span>
                              <div style={{ background: '#fee2e2', borderRadius: '4px', padding: '3px 8px', color: '#991b1b' }}>
                                <span style={{ fontSize: '9px', fontWeight: '700', display: 'block', marginBottom: '1px' }}>BEFORE</span>
                                {f.oldValue || <em style={{ color: '#ccc' }}>empty</em>}
                              </div>
                              <div style={{ background: '#dcfce7', borderRadius: '4px', padding: '3px 8px', color: '#166534' }}>
                                <span style={{ fontSize: '9px', fontWeight: '700', display: 'block', marginBottom: '1px' }}>AFTER</span>
                                {f.newValue || <em style={{ color: '#ccc' }}>empty</em>}
                              </div>
                            </div>
                          ))}
                        </div>
                      </div>
                    ))}
                  </div>
                </div>
              )}

              {/* Documents */}
              <div style={{ marginBottom: '20px' }}>
                <h4 style={{ fontSize: '12px', textTransform: 'uppercase', color: 'var(--primary)', letterSpacing: '.5px', marginBottom: '10px' }}>
                  📂 Submitted Documents ({(selectedCase.uploadedDocuments || []).length})
                </h4>
                {(selectedCase.uploadedDocuments || []).length === 0 ? (
                  <div style={{ fontSize: '12px', color: 'var(--text3)' }}>No documents uploaded.</div>
                ) : (
                  <div style={{ display: 'flex', flexDirection: 'column', gap: '8px' }}>
                    {(selectedCase.uploadedDocuments || []).map((doc, i) => {
                      const status = doc.status || 'pending';
                      const busy = docBusy === doc.id;
                      return (
                      <div key={doc.id || i} style={{ padding: '10px 12px', background: status === 'rejected' ? 'var(--danger-light)' : 'var(--surface2)', borderRadius: 'var(--radius)', border: '1px solid var(--border)' }}>
                        <div style={{ display: 'flex', alignItems: 'center', gap: '10px' }}>
                          <span style={{ fontSize: '16px' }}>📄</span>
                          <div style={{ flex: 1, minWidth: 0 }}>
                            <div style={{ fontSize: '12px', fontWeight: '600', whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }} title={doc.name}>{doc.name || doc.documentType}</div>
                            <div style={{ fontSize: '10px', color: 'var(--text3)' }}>
                              {doc.documentType} • {doc.size ? (doc.size / 1024).toFixed(1) + ' KB' : ''}
                            </div>
                          </div>
                          <span className={`badge ${status === 'approved' ? 'badge-green' : status === 'rejected' ? 'badge-red' : 'badge-amber'}`} style={{ fontSize: '10px', flexShrink: 0 }}>
                            {status === 'approved' ? '✓ Approved' : status === 'rejected' ? '✗ Rejected' : 'Pending'}
                          </span>
                        </div>
                        <div style={{ display: 'flex', gap: '6px', marginTop: '8px', flexWrap: 'wrap' }}>
                          <button type="button" className="btn btn-xs btn-ghost" onClick={() => viewDoc(doc)}>👁 View</button>
                          <button type="button" className="btn btn-xs btn-outline" onClick={() => downloadDoc(doc)}>⬇ Download</button>
                          <div style={{ flex: 1 }} />
                          {status !== 'approved' && (
                            <button type="button" className="btn btn-xs btn-success" disabled={busy} onClick={() => reviewDoc(doc, 'approved')}>
                              {busy ? '…' : '✓ Approve'}
                            </button>
                          )}
                          {status !== 'rejected' && (
                            <button type="button" className="btn btn-xs btn-danger" disabled={busy} onClick={() => reviewDoc(doc, 'rejected')}>
                              {busy ? '…' : '✗ Reject'}
                            </button>
                          )}
                        </div>
                        {status === 'rejected' && doc.reviewNotes && (
                          <div style={{ marginTop: '6px', fontSize: '11px', color: 'var(--danger)' }}>
                            <strong>Reason:</strong> {doc.reviewNotes}
                          </div>
                        )}
                      </div>
                      );
                    })}
                  </div>
                )}
              </div>

              {/* Previous review */}
              {selectedCase.hospitalReviewNotes && (
                <div style={{ marginBottom: '20px', padding: '12px 14px', background: 'var(--warning-light)', borderRadius: 'var(--radius)', borderLeft: '3px solid var(--warning)' }}>
                  <div style={{ fontSize: '11px', textTransform: 'uppercase', color: 'var(--warning)', fontWeight: '700', marginBottom: '4px' }}>Previous Review Note</div>
                  <div style={{ fontSize: '12px' }}>{selectedCase.hospitalReviewNotes}</div>
                </div>
              )}

              {/* Action Selection */}
              {(selectedCase.status === 'submitted' || selectedCase.status === 'info_requested') && (
                <div>
                  <h4 style={{ fontSize: '12px', textTransform: 'uppercase', color: 'var(--primary)', letterSpacing: '.5px', marginBottom: '10px' }}>
                    Select Action
                  </h4>
                  <div className="stack-sm" style={{ display: 'grid', gridTemplateColumns: '1fr 1fr 1fr', gap: '8px', marginBottom: '12px' }}>
                    {[
                      { id: 'approve', label: '✓ Approve', color: 'var(--accent)' },
                      { id: 'request_info', label: '📋 Request Info', color: 'var(--warning)' },
                      { id: 'reject', label: '✗ Reject', color: 'var(--danger)' },
                    ].map(a => (
                      <button key={a.id} type="button" onClick={() => setReviewAction(a.id)}
                        style={{
                          padding: '12px', borderRadius: 'var(--radius)', cursor: 'pointer',
                          border: `2px solid ${reviewAction === a.id ? a.color : 'var(--border)'}`,
                          background: reviewAction === a.id ? a.color : 'var(--surface)',
                          color: reviewAction === a.id ? '#fff' : a.color,
                          fontSize: '13px', fontWeight: '600',
                        }}>
                        {a.label}
                      </button>
                    ))}
                  </div>

                  {reviewAction && (
                    <div className="form-group">
                      <label className="form-label">
                        {reviewAction === 'approve' ? 'Optional approval note' : reviewAction === 'reject' ? 'Reason for rejection *' : 'What additional info is needed? *'}
                      </label>
                      <CheckedArea label="Notes" max={2000} className="form-input" value={reviewNotes} onChange={e => setReviewNotes(e.target.value)}
                        style={{ minHeight: '80px', resize: 'vertical' }}
                        placeholder={reviewAction === 'request_info'
                          ? 'e.g. "Please upload a clearer copy of your medical certificate and provide an updated lab report."'
                          : reviewAction === 'reject'
                            ? 'e.g. "Documents do not meet minimum requirements."'
                            : 'e.g. "All documents verified, welcome to Organ Donation Campaign Analysis Tool."'} />
                    </div>
                  )}
                </div>
              )}
            </div>

            <div className="modal-footer">
              <button className="btn btn-ghost" onClick={() => { setSelectedCase(null); setReviewAction(null); setReviewNotes(''); }}>Cancel</button>
              {(selectedCase.status === 'submitted' || selectedCase.status === 'info_requested') && reviewAction && (
                <button className="btn btn-primary" onClick={handleReviewSubmit} disabled={submitting}>
                  {submitting ? 'Submitting...' : 'Submit Review'}
                </button>
              )}
            </div>
          </div>
        </div>
      )}

      {viewerDoc && <DocumentViewer doc={viewerDoc} onClose={() => setViewerDoc(null)} />}
    </div>
  );
};

// ============================================================
// MAIN DASHBOARD
// ============================================================
const Dashboard = ({ user, onNavigate, onUserUpdated }) => {
  const trendsChartRef = useRef(null);
  const organsChartRef = useRef(null);
  const trendsChartInstance = useRef(null);
  const organsChartInstance = useRef(null);
  const [activities, setActivities] = useState([]);
  const [metrics, setMetrics] = useState({});
  const [allUsers, setAllUsers] = useState([]);
  const [donors, setDonors] = useState([]);
  const [recipients, setRecipients] = useState([]);

  const showCharts = user.role === 'admin' || user.role === 'super_admin' || (user.role === 'hospital' && user.status === 'approved');

  useEffect(() => {
    // Donors and recipients see their own case (MyCaseDashboard), not site-wide figures.
    if (user.role === 'donor' || user.role === 'recipient') return undefined;
    let cancelled = false;

    const loadData = async ({ withCharts } = { withCharts: true }) => {
      try {
        const [summary, chartDataResult] = await Promise.all([
          getDashboardSummary(),
          (withCharts && showCharts) ? getChartData() : Promise.resolve(null),
        ]);
        if (cancelled) return;

        setActivities(summary.recent_activities || []);
        setAllUsers(summary.recent_users || []);
        setDonors([]);
        setRecipients([]);

        // If the consolidated summary lost the metrics for any reason (network blip, stale
        // proxy cache, etc.), fall back to the dedicated /dashboard/metrics endpoint so the
        // stat cards never get stuck at zero when there's real data behind them.
        const m = summary.metrics || {};
        if (m && typeof m.totalUsers === 'number') {
          setMetrics(m);
        } else {
          try {
            const fallback = await import('../utils/api.js').then(mod => mod.getDashboardMetricsViaAPI());
            if (!cancelled && fallback) setMetrics(fallback);
          } catch { setMetrics(m); }
        }

        if (withCharts && showCharts && chartDataResult) {
          initCharts(chartDataResult);
        }
      } catch { /* swallow — next tick will retry */ }
    };

    loadData({ withCharts: true });

    // Auto-refresh metrics every 20 seconds so new registrations / status changes
    // surface without a manual reload. Charts only re-init on the first load.
    const intervalId = setInterval(() => loadData({ withCharts: false }), 20000);

    // Refresh immediately when the user comes back to the tab
    const onFocus = () => loadData({ withCharts: false });
    window.addEventListener('focus', onFocus);

    return () => {
      cancelled = true;
      clearInterval(intervalId);
      window.removeEventListener('focus', onFocus);
      if (trendsChartInstance.current) trendsChartInstance.current.destroy();
      if (organsChartInstance.current) organsChartInstance.current.destroy();
    };
  }, [user.role, user.status, user.id]);

  const timeAgo = (iso) => {
    const diff = Date.now() - new Date(iso).getTime();
    const m = Math.floor(diff / 60000);
    if (m < 1) return 'just now';
    if (m < 60) return `${m}m ago`;
    const h = Math.floor(m / 60);
    if (h < 24) return `${h}h ago`;
    return `${Math.floor(h / 24)}d ago`;
  };

  const initCharts = (data = {}) => {
    const months = data.months?.length ? data.months : ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun'];
    const donorData = data.donors?.length ? data.donors : [0, 0, 0, 0, 0, 0];
    const txData = data.transplants?.length ? data.transplants : [0, 0, 0, 0, 0, 0];
    const organDist = data.organDistribution || {};
    const organLabels = ['Kidney', 'Liver', 'Heart', 'Lung', 'Others'];
    const organValues = organLabels.map(k => organDist[k] || 0);
    const totalOrgans = organValues.reduce((a, b) => a + b, 0);

    if (trendsChartRef.current) {
      const ctx = trendsChartRef.current.getContext('2d');
      if (trendsChartInstance.current) trendsChartInstance.current.destroy();
      trendsChartInstance.current = new Chart(ctx, {
        type: 'line',
        data: {
          labels: months,
          datasets: [
            { label: 'Approved Cases', data: txData, borderColor: '#1a5c9e', backgroundColor: 'rgba(26,92,158,.08)', tension: .35, fill: true, pointRadius: 4, pointBackgroundColor: '#1a5c9e' },
            { label: 'New Donors', data: donorData, borderColor: '#0eb07a', backgroundColor: 'rgba(14,176,122,.06)', tension: .35, fill: true, pointRadius: 4, pointBackgroundColor: '#0eb07a' },
          ]
        },
        options: {
          responsive: true, maintainAspectRatio: false,
          plugins: { legend: { display: true, position: 'top', labels: { boxWidth: 10, font: { size: 11 } } } },
          scales: { y: { beginAtZero: true, ticks: { stepSize: 1 }, grid: { color: 'rgba(0,0,0,.04)' } }, x: { grid: { display: false } } }
        }
      });
    }
    if (organsChartRef.current) {
      const ctx = organsChartRef.current.getContext('2d');
      if (organsChartInstance.current) organsChartInstance.current.destroy();
      organsChartInstance.current = new Chart(ctx, {
        type: 'doughnut',
        data: {
          labels: organLabels,
          datasets: [{
            data: totalOrgans > 0 ? organValues : [1, 1, 1, 1, 1],
            backgroundColor: ['#1a5c9e', '#0eb07a', '#e8900a', '#7c5cbf', '#d63e3e'],
            borderWidth: 0
          }]
        },
        options: {
          responsive: true, maintainAspectRatio: false,
          plugins: {
            legend: { display: false },
            tooltip: {
              callbacks: {
                label: (ctx) => {
                  if (totalOrgans === 0) return `${ctx.label}: No data yet`;
                  const pct = ((ctx.parsed / totalOrgans) * 100).toFixed(1);
                  return `${ctx.label}: ${ctx.parsed} (${pct}%)`;
                }
              }
            }
          },
          cutout: '65%'
        }
      });
    }
  };

  // ---- HOSPITAL: Pending Approval ----
  if (user.role === 'hospital' && user.status === 'pending') {
    return (
      <div>
        <div className="alert alert-warning" style={{ marginBottom: '20px' }}>
          <span className="alert-icon">⏳</span>
          <div className="alert-content">
            <h4>Registration Under Review</h4>
            <p>Your hospital application is being reviewed by our admin team. You have restricted access until approved.</p>
          </div>
        </div>

        <div className="card" style={{ marginBottom: '20px' }}>
          <div className="card-header">
            <div className="card-title">Application Progress</div>
            <div className="card-sub">Track your hospital registration status</div>
          </div>
          <HospitalProgressTracker status="pending" />
        </div>

        <div className="grid2" style={{ marginBottom: '20px' }}>
          <div className="card">
            <div className="card-header">
              <div className="card-title">Hospital Information</div>
            </div>
            <div style={{ display: 'flex', flexDirection: 'column', gap: '10px' }}>
              {[
                { label: 'Hospital Name', val: user.hospitalName },
                { label: 'Registration No.', val: user.registrationNumber || '—' },
                { label: 'Submission Date', val: user.registrationDate ? new Date(user.registrationDate).toLocaleDateString() : '—' },
                { label: 'Submitted Documents', val: `${(user.uploadedDocuments || []).length} files` },
              ].map((f, i) => (
                <div key={i} style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', padding: '8px 0', borderBottom: i < 3 ? '1px solid var(--border)' : 'none' }}>
                  <span style={{ fontSize: '13px', color: 'var(--text2)' }}>{f.label}</span>
                  <span style={{ fontSize: '13px', fontWeight: '600', color: 'var(--text1)' }}>{f.val || '—'}</span>
                </div>
              ))}
            </div>
          </div>

          <div className="card">
            <div className="card-header">
              <div className="card-title">What You Can Do Now</div>
            </div>
            <div style={{ display: 'flex', flexDirection: 'column', gap: '10px' }}>
              {[
                { icon: '✅', text: 'View your application status' },
                { icon: '✅', text: 'View and update your profile' },
                { icon: '✅', text: 'Upload or update documents' },
                { icon: '🚫', text: 'Manage campaigns (requires approval)' },
                { icon: '🚫', text: 'Access analytics (requires approval)' },
                { icon: '🚫', text: 'Appear in public hospital list (requires approval)' },
              ].map((item, i) => (
                <div key={i} style={{ display: 'flex', alignItems: 'center', gap: '10px', fontSize: '13px', color: item.icon === '🚫' ? 'var(--text3)' : 'var(--text1)' }}>
                  <span>{item.icon}</span>{item.text}
                </div>
              ))}
            </div>
            <div style={{ marginTop: '16px', padding: '12px', background: 'var(--surface2)', borderRadius: 'var(--radius)', fontSize: '12px', color: 'var(--text2)', textAlign: 'center' }}>
              Estimated review time: 2–3 business days
            </div>
          </div>
        </div>
      </div>
    );
  }

  // ---- HOSPITAL: Info Requested ----
  if (user.role === 'hospital' && user.status === 'info_requested') {
    return (
      <div>
        <div className="alert" style={{ background: '#fff7ed', borderLeft: '4px solid var(--warning)', marginBottom: '20px', display: 'flex', gap: '12px', alignItems: 'flex-start', padding: '16px' }}>
          <span style={{ fontSize: '20px' }}>📋</span>
          <div>
            <h4 style={{ fontSize: '14px', fontWeight: '700', color: 'var(--warning)', marginBottom: '4px' }}>Action Required — Additional Documents Needed</h4>
            <p style={{ fontSize: '13px', color: 'var(--text1)', lineHeight: '1.6' }}>
              The admin has reviewed your application and needs more information. Please upload the required documents from Account Settings.
            </p>
          </div>
        </div>

        <div className="card" style={{ marginBottom: '20px' }}>
          <div className="card-header">
            <div className="card-title">Application Progress</div>
          </div>
          <HospitalProgressTracker status="info_requested" />
        </div>

        <div className="grid2" style={{ marginBottom: '20px' }}>
          <div className="card" style={{ borderLeft: '4px solid var(--warning)' }}>
            <div className="card-header">
              <div className="card-title" style={{ color: 'var(--warning)' }}>Admin Message</div>
            </div>
            <div style={{ background: 'var(--warning-light)', padding: '14px', borderRadius: 'var(--radius)', fontSize: '13px', lineHeight: '1.7', color: 'var(--text1)', whiteSpace: 'pre-wrap' }}>
              {user.adminMessage || 'Please upload the missing required documents to complete your verification.'}
            </div>
            <div style={{ marginTop: '12px', fontSize: '11px', color: 'var(--text3)' }}>
              Requested on {new Date().toLocaleDateString()}
            </div>
          </div>

          <div className="card">
            <div className="card-header">
              <div className="card-title">Document Upload History</div>
            </div>
            {(user.uploadedDocuments || []).length === 0 ? (
              <div style={{ textAlign: 'center', padding: '20px', color: 'var(--text3)', fontSize: '13px' }}>No documents uploaded yet</div>
            ) : (
              <div style={{ display: 'flex', flexDirection: 'column', gap: '8px' }}>
                {(user.uploadedDocuments || []).slice(0, 4).map((doc, i) => (
                  <div key={i} style={{ display: 'flex', alignItems: 'center', gap: '10px', padding: '8px 12px', background: 'var(--surface2)', borderRadius: 'var(--radius)' }}>
                    <span style={{ fontSize: '18px' }}>📄</span>
                    <div style={{ flex: 1 }}>
                      <div style={{ fontSize: '12px', fontWeight: '600' }}>{doc.name}</div>
                      <div style={{ fontSize: '11px', color: 'var(--text3)' }}>{(doc.size / 1024).toFixed(1)} KB</div>
                    </div>
                    <span className="badge badge-amber" style={{ fontSize: '10px' }}>Pending</span>
                  </div>
                ))}
              </div>
            )}
          </div>
        </div>

        <div style={{ textAlign: 'center' }}>
          <button className="btn btn-primary" onClick={() => onNavigate && onNavigate('settings')} style={{ minWidth: '200px' }}>
            Upload Additional Documents
          </button>
        </div>
      </div>
    );
  }

  // ---- HOSPITAL: Rejected ----
  if (user.role === 'hospital' && user.status === 'rejected') {
    return (
      <div>
        <div className="alert" style={{ background: 'var(--danger-light)', borderLeft: '4px solid var(--danger)', display: 'flex', gap: '12px', alignItems: 'flex-start', padding: '16px' }}>
          <span style={{ fontSize: '20px' }}>❌</span>
          <div>
            <h4 style={{ fontSize: '14px', fontWeight: '700', color: 'var(--danger)', marginBottom: '4px' }}>Registration Rejected</h4>
            <p style={{ fontSize: '13px', color: 'var(--text1)' }}>
              {user.rejectionReason || 'Your application was not approved. Please contact support for more information.'}
            </p>
          </div>
        </div>

        <div className="card" style={{ marginTop: '20px', textAlign: 'center', padding: '32px' }}>
          <div style={{ fontSize: '40px', marginBottom: '12px' }}>🏥</div>
          <h3 style={{ fontSize: '16px', fontWeight: '700', marginBottom: '8px' }}>Need to Reapply?</h3>
          <p style={{ fontSize: '13px', color: 'var(--text2)', maxWidth: '400px', margin: '0 auto 20px' }}>
            If you believe this decision was made in error or you have additional information, please contact our support team.
          </p>
          <a href="mailto:support@odcat.com" className="btn btn-outline">Contact Support</a>
        </div>
      </div>
    );
  }

  // ---- ADMIN / SUPER_ADMIN Dashboard ----
  if (user.role === 'admin' || user.role === 'super_admin') {
    // Use the global count from the backend, not the (limit-10) recent_users sample
    const pendingHospitals = metrics.pendingHospitals || 0;
    // "Pending Hospitals" only makes sense for super admin (hospital-linked admins
    // can't approve hospitals). Hospital-linked admins get a 3-up grid instead.
    const showPendingHospitalsCard = user.role === 'super_admin';
    const gridClass = showPendingHospitalsCard ? 'grid4' : 'grid3';

    // Icons for the breakdown chips, keyed by the backend's `key` field
    const BREAKDOWN_ICONS = {
      donors:      '🫀',
      recipients:  '🩺',
      hospitals:   '🏥',
      hospital:    '🏥',
      staff:       '👨‍⚕️',
      admins:      '🛡️',
      super_admin: '⭐',
    };
    const BREAKDOWN_COLORS = {
      donors:      { bg: 'var(--accent-light)',  fg: 'var(--accent)' },
      recipients:  { bg: 'var(--warning-light)', fg: 'var(--warning)' },
      hospitals:   { bg: 'var(--primary-light)', fg: 'var(--primary)' },
      hospital:    { bg: 'var(--primary-light)', fg: 'var(--primary)' },
      staff:       { bg: '#f3f0ff',              fg: '#7c5cbf' },
      admins:      { bg: 'var(--danger-light)',  fg: 'var(--danger)' },
      super_admin: { bg: '#fff4e0',              fg: '#c2860b' },
    };
    const breakdown = Array.isArray(metrics.breakdown) ? metrics.breakdown.filter(b => (b.count || 0) > 0) : [];

    return (
      <div>
        {user.role === 'admin' && user.linkedHospitalId && <PatientUpdatesPanel user={user} />}
        <div className={gridClass} style={{ marginBottom: '20px' }}>
          {/* Total Users card with role breakdown chips below the value */}
          <div className="stat-card">
            <div className="stat-icon" style={{ background: 'var(--primary-light)', color: 'var(--primary)' }}>
              <svg viewBox="0 0 24 24" strokeWidth="1.8" fill="none" stroke="currentColor">
                <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
                <circle cx="9" cy="7" r="4"/>
                <path d="M23 21v-2a4 4 0 0 0-3-3.87"/>
                <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
              </svg>
            </div>
            <div className="stat-value">{metrics.totalUsers || 0}</div>
            <div className="stat-label">{user.role === 'super_admin' ? 'Total Users' : 'Users at My Hospital'}</div>
            {breakdown.length > 0 && (
              <div style={{
                display: 'flex',
                flexWrap: 'wrap',
                gap: '6px',
                marginTop: '10px',
                paddingTop: '10px',
                borderTop: '1px solid var(--border)',
              }}>
                {breakdown.map(item => {
                  const c = BREAKDOWN_COLORS[item.key] || { bg: 'var(--surface3)', fg: 'var(--text2)' };
                  return (
                    <span key={item.key} style={{
                      display: 'inline-flex',
                      alignItems: 'center',
                      gap: '4px',
                      padding: '3px 8px',
                      background: c.bg,
                      color: c.fg,
                      borderRadius: '999px',
                      fontSize: '11px',
                      fontWeight: '600',
                      whiteSpace: 'nowrap',
                    }}>
                      <span style={{ fontSize: '12px' }}>{BREAKDOWN_ICONS[item.key] || '•'}</span>
                      <span>{item.count}</span>
                      <span style={{ opacity: 0.85 }}>{item.label}</span>
                    </span>
                  );
                })}
              </div>
            )}
          </div>
          <StatCard value={metrics.totalDonors || 0} label="Registered Donors"
            color="green" change={`${metrics.approvedDonors || 0} approved`} direction="up"
            icon={<path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/>} />
          <StatCard value={metrics.totalRecipients || 0} label="Recipients on Waitlist"
            color="amber" change={`${metrics.approvedRecipients || 0} approved`} direction="neutral"
            icon={<><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></>} />
          {showPendingHospitalsCard && (
            <StatCard value={pendingHospitals} label="Pending Hospitals"
              color="red" change="Awaiting review" direction="neutral"
              icon={<><rect x="2" y="2" width="20" height="20" rx="2"/><path d="M12 7v10M7 12h10"/></>} />
          )}
        </div>

        <div className="stack-sm" style={{ display: 'grid', gridTemplateColumns: '2fr 1fr', gap: '16px', marginBottom: '20px' }}>
          <div className="card">
            <div className="card-header">
              <div className="card-title">Performance Trends</div>
              <div className="card-sub">Monthly transplants & donor registrations</div>
            </div>
            <div className="chart-wrap" style={{ height: '220px' }}>
              <canvas ref={trendsChartRef}></canvas>
            </div>
          </div>
          <div className="card">
            <div className="card-header">
              <div className="card-title">Organ Distribution</div>
              <div className="card-sub">Current allocation breakdown</div>
            </div>
            <div className="chart-wrap" style={{ height: '180px' }}>
              <canvas ref={organsChartRef}></canvas>
            </div>
            <div className="chart-legend">
              {[{ label: 'Kidney', color: '#1a5c9e' }, { label: 'Liver', color: '#0eb07a' }, { label: 'Heart', color: '#e8900a' }, { label: 'Lung', color: '#7c5cbf' }, { label: 'Others', color: '#d63e3e' }].map((it, i) => (
                <div className="legend-item" key={i}>
                  <div className="legend-dot" style={{ background: it.color }}></div>{it.label}
                </div>
              ))}
            </div>
          </div>
        </div>

        <div className="stack-sm" style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '16px', marginBottom: '20px' }}>
          <div className="card">
            <div className="card-header">
              <div className="card-title">Recent Activity</div>
              <div className="card-sub">Real-time system events</div>
            </div>
            <div className="scroll-list-md">
              {activities.length === 0 ? (
                <div style={{ padding: '20px', textAlign: 'center', color: 'var(--text3)', fontSize: '13px' }}>
                  No recent activity yet. Activity will appear as users register and actions are performed.
                </div>
              ) : (
                activities.map((act, i) => (
                  <ActivityItem
                    key={i}
                    icon={act.icon || '📋'}
                    action={act.title}
                    user={act.description || ''}
                    time={timeAgo(act.timestamp || act.created_at)}
                  />
                ))
              )}
            </div>
          </div>

          <div className="card">
            <div className="card-header">
              <div className="card-title">System Alerts</div>
              <div className="card-sub">Requires attention</div>
            </div>
            {showPendingHospitalsCard && pendingHospitals > 0 && (
              <div className="alert alert-warning">
                <span className="alert-icon">⚠️</span>
                <div className="alert-content">
                  <h4>{pendingHospitals} Hospital{pendingHospitals > 1 ? 's' : ''} Awaiting Approval</h4>
                  <p>Review pending hospital registrations in User Management.</p>
                </div>
              </div>
            )}
            {metrics.pending > 0 && (
              <div className="alert alert-info">
                <span className="alert-icon">📋</span>
                <div className="alert-content">
                  <h4>{metrics.pending} Donor Verifications Pending</h4>
                  <p>Donors awaiting document verification in Donor Management.</p>
                </div>
              </div>
            )}
            <div className="alert alert-success">
              <span className="alert-icon">✅</span>
              <div className="alert-content">
                <h4>System Online</h4>
                <p>All services operational. Last check: just now.</p>
              </div>
            </div>
          </div>
        </div>

        <div className="card">
          <div className="card-header">
            <div className="card-title">Upcoming Schedule</div>
            <div className="card-sub">Next 48 hours</div>
          </div>
          <div className="table-wrap">
            <table>
              <thead>
                <tr><th>Procedure</th><th>Hospital</th><th>Time</th><th>Status</th></tr>
              </thead>
              <tbody>
                <tr><td><strong>Kidney Transplant Surgery</strong></td><td>City General</td><td>Tomorrow, 9:00 AM</td><td><span className="badge badge-green">Confirmed</span></td></tr>
                <tr><td><strong>Donor Screening</strong></td><td>Memorial MC</td><td>Tomorrow, 2:00 PM</td><td><span className="badge badge-blue">Scheduled</span></td></tr>
                <tr><td><strong>Liver Transplant</strong></td><td>University Hospital</td><td>Apr 18, 8:00 AM</td><td><span className="badge badge-amber">Pending</span></td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    );
  }

  // ---- HOSPITAL: Approved Dashboard ----
  if (user.role === 'hospital' && user.status === 'approved') {
    const trustScore = calculateTrustScore(user);
    const trustStatus = getTrustScoreStatus(trustScore);
    return (
      <div>
        <div className="alert alert-success" style={{ marginBottom: '20px' }}>
          <span className="alert-icon">🏥</span>
          <div className="alert-content">
            <h4>Welcome, {user.hospitalName}!</h4>
            <p>Your hospital is fully approved and active in the Organ Donation Campaign Analysis Tool network.</p>
          </div>
        </div>

        {/* PENDING CASES SECTION */}
        <HospitalCasesPanel hospitalId={user.id} hospitalUser={user} />
        <PatientUpdatesPanel user={user} />
        <div className="grid4" style={{ marginBottom: '20px' }}>
          <StatCard value={trustScore + '%'} label="Compliance Score" color="blue" change={trustStatus.label} direction="up"
            icon={<><circle cx="12" cy="12" r="9"/><path d="M9 12l2 2 4-4"/></>} />
          <StatCard value="Approved" label="Hospital Status" color="green" change="Fully Verified" direction="up"
            icon={<><path d="M22 11.08V5a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-6.08"/><polyline points="6 9 12 15 20 7"/></>} />
          <StatCard value={(user.uploadedDocuments || []).length} label="Documents On File" color="amber" change="documents uploaded" direction="up"
            icon={<><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></>} />
          <StatCard value={new Date(user.registrationDate).getFullYear()} label="Member Since" color="purple" change="Active member" direction="up"
            icon={<><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></>} />
        </div>
        <div className="stack-sm" style={{ display: 'grid', gridTemplateColumns: '2fr 1fr', gap: '16px', marginBottom: '20px' }}>
          <div className="card">
            <div className="card-header">
              <div className="card-title">Performance Trends</div>
              <div className="card-sub">Your hospital's monthly cases &amp; donor registrations</div>
            </div>
            <div className="chart-wrap" style={{ height: '200px' }}>
              <canvas ref={trendsChartRef}></canvas>
            </div>
          </div>
          <div className="card">
            <div className="card-header">
              <div className="card-title">Organ Distribution</div>
              <div className="card-sub">Pledged organs at your hospital</div>
            </div>
            <div className="chart-wrap" style={{ height: '180px' }}>
              <canvas ref={organsChartRef}></canvas>
            </div>
            <div className="chart-legend">
              {[{ label: 'Kidney', color: '#1a5c9e' }, { label: 'Liver', color: '#0eb07a' }, { label: 'Heart', color: '#e8900a' }, { label: 'Lung', color: '#7c5cbf' }, { label: 'Others', color: '#d63e3e' }].map((it, i) => (
                <div className="legend-item" key={i}>
                  <div className="legend-dot" style={{ background: it.color }}></div>{it.label}
                </div>
              ))}
            </div>
          </div>
        </div>
        <div className="card">
          <div className="card-header">
            <div className="card-title">Recent Activity</div>
          </div>
          <div className="scroll-list-sm">
            {activities.length === 0 ? (
              <div style={{ padding: '16px', textAlign: 'center', color: 'var(--text3)', fontSize: '13px' }}>No recent activity</div>
            ) : (
              activities.map((act, i) => (
                <ActivityItem key={i} icon={act.icon} action={act.title} user={act.description} time={timeAgo(act.timestamp || act.created_at)} />
              ))
            )}
          </div>
        </div>
      </div>
    );
  }

  // ---- DONOR / RECIPIENT: their own case ----
  if (user.role === 'donor') {
    return <DonorDashboard user={user} onNavigate={onNavigate} onUserUpdated={onUserUpdated} />;
  }

  // ---- DOCTOR / DATA_ENTRY / AUDITOR — generic welcome dashboard ----
  if (user.role === 'doctor' || user.role === 'data_entry' || user.role === 'auditor') {
    const roleTitles = { doctor: 'Doctor', data_entry: 'Data Entry Operator', auditor: 'Auditor' };
    const roleIcons = { doctor: '🩺', data_entry: '📝', auditor: '🔍' };
    const roleDescs = {
      doctor: 'Review incoming donor and recipient cases from your assigned hospital.',
      data_entry: 'Add, edit, and manage donor and recipient records.',
      auditor: 'View system data, audit logs, and compliance reports (read-only).'
    };
    const rolePages = { doctor: 'doctor-review', data_entry: 'data-entry', auditor: 'audit' };

    return (
      <div>
        <div className="alert alert-success" style={{ marginBottom: '20px' }}>
          <span className="alert-icon">{roleIcons[user.role]}</span>
          <div className="alert-content">
            <h4>Welcome, {user.name}!</h4>
            <p>{roleDescs[user.role]}</p>
          </div>
        </div>

        <div className="grid3" style={{ marginBottom: '20px' }}>
          {[
            { label: 'Role', value: roleTitles[user.role], color: 'var(--primary)', bg: 'var(--primary-light)' },
            { label: 'Status', value: user.status === 'suspended' ? 'Suspended' : 'Active', color: user.status === 'suspended' ? 'var(--danger)' : 'var(--accent)', bg: user.status === 'suspended' ? 'var(--danger-light)' : 'var(--accent-light)' },
            { label: 'Hospital', value: user.hospitalName || 'Organ Donation Campaign Analysis Tool System', color: '#7c5cbf', bg: '#f3f0ff' },
          ].map((s, i) => (
            <div key={i} style={{ background: 'var(--surface)', borderRadius: 'var(--radius-lg)', padding: '20px', boxShadow: 'var(--shadow-sm)', border: '1px solid var(--border)' }}>
              <div style={{ fontSize: '12px', color: 'var(--text3)', fontWeight: '600', textTransform: 'uppercase', letterSpacing: '.5px', marginBottom: '8px' }}>{s.label}</div>
              <div style={{ fontSize: '20px', fontWeight: '700', color: s.color }}>{s.value}</div>
            </div>
          ))}
        </div>

        {(user.role === 'doctor' || user.role === 'auditor') && user.linkedHospitalId && <PatientUpdatesPanel user={user} />}

        <div className="card" style={{ textAlign: 'center', padding: '40px' }}>
          <div style={{ fontSize: '48px', marginBottom: '12px' }}>{roleIcons[user.role]}</div>
          <h3 style={{ fontSize: '18px', fontWeight: '700', marginBottom: '8px' }}>Go to Your Workspace</h3>
          <p style={{ fontSize: '13px', color: 'var(--text2)', maxWidth: '400px', margin: '0 auto 20px' }}>
            Access your specialized dashboard to start working.
          </p>
          <button className="btn btn-primary" onClick={() => onNavigate && onNavigate(rolePages[user.role])}>
            Open {roleTitles[user.role]} Dashboard
          </button>
        </div>
      </div>
    );
  }

  if (user.role === 'recipient') {
    return <RecipientDashboard user={user} onNavigate={onNavigate} onUserUpdated={onUserUpdated} />;
  }

  // ---- HOSPITAL: signed up, details not sent yet ----
  if (user.role === 'hospital') {
    return (
      <div className="card" style={{ textAlign: 'center', padding: '40px 24px' }}>
        <div style={{ fontSize: '48px', marginBottom: '12px' }}>🏥</div>
        <h3 style={{ fontSize: '18px', fontWeight: '700', marginBottom: '8px' }}>Complete your hospital registration</h3>
        <p style={{ fontSize: '13px', color: 'var(--text2)', maxWidth: '400px', margin: '0 auto 20px' }}>
          Send your hospital's details so the super admin can review and approve the account.
        </p>
        <button className="btn btn-primary" onClick={() => onNavigate?.('complete-hospital-registration')}>
          Continue registration
        </button>
      </div>
    );
  }

  return null;
};

const calculateTrustScore = (hospital) => {
  if (!hospital || hospital.role !== 'hospital') return 0;
  const docs = hospital.uploadedDocuments || [];
  const hasRegCert = docs.some(d => d.documentType === 'registrationCertificate');
  const hasLicense = docs.some(d => d.documentType === 'healthcareLicense');
  const legalDocs = (hasRegCert ? 20 : 0) + (hasLicense ? 20 : 0);
  const medicalInfo = (hospital.hospitalName && hospital.registrationNumber && hospital.licenseNumber) ? 30 : 0;
  const hasTaxCert = docs.some(d => d.documentType === 'taxCertificate');
  const hasEthicalPolicy = docs.some(d => d.documentType === 'ethicalPolicy');
  const hasTransplantLicense = docs.some(d => d.documentType === 'transplantLicense');
  const optionalDocs = (hasTaxCert ? 10 : 0) + (hasEthicalPolicy ? 10 : 0) + (hasTransplantLicense ? 10 : 0);
  return legalDocs + medicalInfo + optionalDocs;
};

const getTrustScoreStatus = (score) => {
  if (score >= 80) return { label: 'Excellent' };
  if (score >= 60) return { label: 'Good' };
  if (score >= 40) return { label: 'Fair' };
  return { label: 'Incomplete' };
};

export default Dashboard;
