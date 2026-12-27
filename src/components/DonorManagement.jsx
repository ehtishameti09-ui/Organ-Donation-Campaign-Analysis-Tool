import { useState, useEffect, useMemo } from 'react';
import {
  getDonors, getDonorsByHospital, verifyDonor, reviewDocument, getDocumentBlob,
  createNotification, logUserAction, addActivity,
  getAppeals, reviewAppeal
} from '../utils/auth';
import { generateRegistrationPDF } from '../utils/pdfReport';
import { toast } from '../utils/toast';
import { firstTextError } from '../utils/validation';
import { ORGANS_LOWER as ORGANS } from '../utils/organs';
import Pagination, { usePagination } from './Pagination';
import DocumentViewer from './DocumentViewer';
import { CheckedInput, CheckedArea } from './CheckedField';
import { initials, patientCode } from '../utils/identity';

// Friendly labels for document type keys uploaded by the donor wizard
const DOC_TYPE_LABELS = {
  cnic_front: 'CNIC — Front Side',
  cnic_back: 'CNIC — Back Side',
  idProof: 'Government ID Proof',
  medicalCertificate: 'Medical Fitness Certificate',
  other: 'Other Document',
};
const docTypeLabel = (t) => DOC_TYPE_LABELS[t] || (t ? t.replace(/[_-]/g, ' ').replace(/([A-Z])/g, ' $1').trim() : 'Document');

// Securely download a single document file via the authenticated API.
const downloadDocument = async (doc) => {
  try {
    const { url } = await getDocumentBlob(doc.id);
    const link = document.createElement('a');
    link.href = url;
    link.download = doc.name || 'document';
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    setTimeout(() => URL.revokeObjectURL(url), 10000);
  } catch {
    toast('Could not download document.', 'error');
  }
};

// A donor may re-upload a document of the same type. Keep only the most
// recent file per documentType so the reviewer sees a single, current entry.
const latestDocsByType = (docs = []) => {
  const byType = {};
  for (const d of docs) {
    const key = d.documentType || d.id;
    const cur = byType[key];
    if (!cur || new Date(d.uploadedAt || 0) >= new Date(cur.uploadedAt || 0)) {
      byType[key] = d;
    }
  }
  return Object.values(byType);
};

const BLOOD_TYPES = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
const VERIFICATION_STATES = ['registered', 'submitted', 'under_review', 'approved', 'rejected'];

const statusConfig = {
  approved: { label: 'Approved', cls: 'badge-green' },
  rejected: { label: 'Rejected', cls: 'badge-red' },
  under_review: { label: 'Under Review', cls: 'badge-blue' },
  pending: { label: 'Pending', cls: 'badge-amber' },
  active: { label: 'Active', cls: 'badge-green' },
  submitted: { label: 'Submitted', cls: 'badge-blue' },
  registered: { label: 'Registered', cls: 'badge-gray' },
};

// Document Lightbox Modal
const DocumentLightboxModal = ({ doc, onClose }) => {
  if (!doc) return null;
  const isPdf = doc.type === 'application/pdf';
  const handleDownload = () => {
    const link = document.createElement('a');
    link.href = doc.data;
    link.download = doc.name || `document.${isPdf ? 'pdf' : 'jpg'}`;
    link.click();
  };
  return (
    <div className="modal-overlay show" onClick={onClose}
      style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,.6)', display: 'flex', alignItems: 'center', justifyContent: 'center', zIndex: 2000 }}>
      <div style={{ maxWidth: '85vw', maxHeight: '85vh', background: 'var(--surface)', borderRadius: '12px', overflow: 'hidden', boxShadow: 'var(--shadow-lg)' }}
        onClick={e => e.stopPropagation()}>
        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', padding: '16px 20px', borderBottom: '1px solid var(--border)' }}>
          <span style={{ fontSize: '14px', fontWeight: '600' }}>{doc.name}</span>
          <div style={{ display: 'flex', gap: '8px' }}>
            <button className="btn btn-sm btn-outline" onClick={handleDownload}>Download</button>
            <button className="btn btn-sm btn-ghost" onClick={onClose} style={{ padding: '4px 8px' }}>×</button>
          </div>
        </div>
        <div style={{ width: '85vw', height: '70vh', overflow: 'auto' }}>
          {isPdf ? (
            <iframe src={doc.data} style={{ width: '100%', height: '100%', border: 'none' }} />
          ) : (
            <img src={doc.data} alt={doc.name} style={{ maxWidth: '100%', maxHeight: '100%', display: 'block', margin: '0 auto' }} />
          )}
        </div>
      </div>
    </div>
  );
};

const DonorManagement = ({ currentUser }) => {
  const [donors, setDonors] = useState([]);
  const [search, setSearch] = useState('');
  const [filterBlood, setFilterBlood] = useState('');
  const [filterStatus, setFilterStatus] = useState('');
  const [filterOrgan, setFilterOrgan] = useState('');
  const [filterDateFrom, setFilterDateFrom] = useState('');
  const [filterDateTo, setFilterDateTo] = useState('');
  const [selectedDonor, setSelectedDonor] = useState(null);
  const [showModal, setShowModal] = useState(false);
  const [verifyNotes, setVerifyNotes] = useState('');
  const [verifying, setVerifying] = useState(false);
  const [activeTab, setActiveTab] = useState('all');
  const [lightboxDoc, setLightboxDoc] = useState(null);
  const [appeals, setAppeals] = useState([]);
  const [appealDecision, setAppealDecision] = useState('');

  // Map: donor user id -> their pending case-rejection appeal
  const appealByDonor = {};
  for (const a of appeals) {
    const act = a.original_action || a.originalAction;
    if (act === 'case_rejection' && a.status === 'pending') {
      appealByDonor[a.user_id || a.userId] = a;
    }
  }

  const loadAppeals = () => getAppeals()
    .then(list => setAppeals(Array.isArray(list) ? list : []))
    .catch(() => {});

  useEffect(() => {
    const refresh = () => {
      loadDonors();
      loadAppeals();
    };
    refresh();
    // The full list can be thousands of donors: refresh every minute, and
    // not at all while the browser tab is hidden (focus refreshes it).
    const intervalId = setInterval(() => { if (!document.hidden) refresh(); }, 60000);
    const onFocus = () => refresh();
    window.addEventListener('focus', onFocus);
    return () => {
      clearInterval(intervalId);
      window.removeEventListener('focus', onFocus);
    };
  }, []);

  useEffect(() => {
    const handler = (e) => { if (e.key === 'Escape') setShowModal(false); };
    window.addEventListener('keydown', handler);
    return () => window.removeEventListener('keydown', handler);
  }, []);

  const loadDonors = async () => {
    try {
      let data;
      if (currentUser.role === 'hospital') {
        data = await getDonorsByHospital(currentUser.id);
      } else if (currentUser.role === 'admin' && currentUser.linkedHospitalId) {
        data = await getDonorsByHospital(currentUser.linkedHospitalId);
      } else {
        data = await getDonors();
      }
      setDonors(data);
      // Keep an open review modal in sync so newly (re)uploaded documents
      // appear without the admin having to close and reopen it.
      setSelectedDonor(prev => {
        if (!prev) return prev;
        const fresh = data.find(d => d.id === prev.id);
        return fresh || prev;
      });
    } catch {}
  };

  // Everything the cards, pipeline and tabs show is counted from the same
  // list, so the numbers always agree with each other and with the table.
  // "submitted" means sent in and waiting for the hospital, i.e. pending.
  const PENDING_STATUSES = ['', 'pending', 'submitted', 'registered'];
  const isPending = (d) => PENDING_STATUSES.includes(d.verificationStatus || '');
  const counts = useMemo(() => {
    const c = { total: donors.length, pending: 0, review: 0, approved: 0, rejected: 0 };
    donors.forEach(d => {
      if (isPending(d)) c.pending++;
      else if (d.verificationStatus === 'under_review') c.review++;
      else if (d.verificationStatus === 'approved') c.approved++;
      else if (d.verificationStatus === 'rejected') c.rejected++;
    });
    const decided = c.approved + c.rejected;
    c.rejectionRate = decided ? Math.round((c.rejected / decided) * 100) : 0;
    return c;
  }, [donors]);

  const filteredDonors = donors.filter(d => {
    const q = search.trim().toLowerCase();
    const matchSearch = !q || d.name?.toLowerCase().includes(q) || patientCode(d).toLowerCase().includes(q) || d.email?.toLowerCase().includes(q) ||
      d.bloodType?.toLowerCase().includes(q) || d.city?.toLowerCase().includes(q);
    const matchBlood = !filterBlood || d.bloodType === filterBlood;
    const vStatus = isPending(d) ? 'pending' : d.verificationStatus;
    const matchStatus = !filterStatus || vStatus === filterStatus;
    const matchOrgan = !filterOrgan || (d.pledgedOrgans || []).includes(filterOrgan);
    const regDate = d.registrationDate ? new Date(d.registrationDate) : null;
    const matchFrom = !filterDateFrom || (regDate && regDate >= new Date(filterDateFrom));
    const matchTo = !filterDateTo || (regDate && regDate <= new Date(filterDateTo + 'T23:59:59'));

    if (activeTab === 'pending') return matchSearch && matchBlood && matchOrgan && matchFrom && matchTo &&
      isPending(d);
    if (activeTab === 'review') return matchSearch && matchBlood && matchOrgan && matchFrom && matchTo &&
      d.verificationStatus === 'under_review';
    if (activeTab === 'approved') return matchSearch && matchBlood && matchOrgan && matchFrom && matchTo &&
      d.verificationStatus === 'approved';
    if (activeTab === 'rejected') return matchSearch && matchBlood && matchOrgan && matchFrom && matchTo &&
      d.verificationStatus === 'rejected';
    if (activeTab === 'appeal') return matchSearch && matchBlood && matchOrgan && matchFrom && matchTo &&
      !!appealByDonor[d.id];

    return matchSearch && matchBlood && matchStatus && matchOrgan && matchFrom && matchTo;
  });

  const { page, setPage, totalPages, total, pageSize, slice: pagedDonors } = usePagination(filteredDonors, 20);

  const openDonorModal = (donor) => {
    setSelectedDonor(donor);
    setVerifyNotes(donor.verificationNotes || '');
    setShowModal(true);
  };

  const handleVerify = async (status) => {
    if (!verifyNotes.trim() && status === 'rejected') {
      toast('Please provide rejection reason.', 'error');
      return;
    }
    const notesError = firstTextError([[verifyNotes, status === 'rejected' ? 'Rejection reason' : 'Notes', {}]]);
    if (notesError) { toast(notesError, 'error'); return; }
    setVerifying(true);
    try {
      await verifyDonor(selectedDonor.id, status, verifyNotes, currentUser.id);
      await loadDonors();
      setShowModal(false);
      toast(status === 'approved' ? 'Donor approved!' : status === 'rejected' ? 'Donor rejected.' : 'Status updated.', status === 'approved' ? 'success' : status === 'rejected' ? 'error' : 'info');
    } catch (e) {
      toast(e.message || 'Action failed.', 'error');
    } finally {
      setVerifying(false);
    }
  };

  const handleDocStatus = async (docId, docStatus) => {
    try {
      await reviewDocument(docId, docStatus);
      const allDonors = currentUser.role === 'hospital'
        ? await getDonorsByHospital(currentUser.id)
        : await getDonors();
      const updated = allDonors.find(d => d.id === selectedDonor.id);
      if (updated) setSelectedDonor(updated);
      await loadDonors();
      toast(`Document marked as ${docStatus}.`, 'success');
    } catch (e) {
      toast(e.message || 'Could not update document.', 'error');
    }
  };

  const openDocViewer = async (doc) => {
    try {
      const { url, type } = await getDocumentBlob(doc.id);
      setLightboxDoc({ name: doc.name, data: url, type: type || doc.mimeType, size: doc.size });
    } catch {
      toast('Could not open document.', 'error');
    }
  };

  const handleMarkUnderReview = () => {
    handleVerify('under_review');
  };

  // Admin B reviews a rejected donor's appeal. 'reverse' reopens the case,
  // 'uphold' keeps the rejection. The admin who rejected cannot act (conflict).
  const handleAppealDecision = async (decision) => {
    const appeal = appealByDonor[selectedDonor.id];
    if (!appeal) return;
    if (!verifyNotes.trim()) {
      toast('Please add review notes for the appeal decision.', 'error');
      return;
    }
    const appealNotesError = firstTextError([[verifyNotes, 'Review notes', {}]]);
    if (appealNotesError) { toast(appealNotesError, 'error'); return; }
    setAppealDecision(decision);
    try {
      await reviewAppeal(appeal.id, decision, verifyNotes, currentUser.id);
      await Promise.all([loadDonors(), loadAppeals()]);
      setShowModal(false);
      toast(decision === 'reverse'
        ? 'Appeal accepted — case reopened for review.'
        : 'Appeal reviewed — rejection upheld.', decision === 'reverse' ? 'success' : 'info');
    } catch (e) {
      toast(e.message || 'Appeal review failed.', 'error');
    } finally {
      setAppealDecision('');
    }
  };

  const resetFilters = () => {
    setSearch(''); setFilterBlood(''); setFilterStatus('');
    setFilterOrgan(''); setFilterDateFrom(''); setFilterDateTo('');
  };

  const hasFilters = search || filterBlood || filterStatus || filterOrgan || filterDateFrom || filterDateTo;

  const getStepStatus = (donor, step) => {
    const vs = donor.verificationStatus || 'pending';
    const steps = ['registered', 'submitted', 'under_review', 'approved'];
    const stepIdx = steps.indexOf(step);
    const currentIdx = steps.indexOf(vs === 'rejected' ? 'submitted' : vs);
    if (vs === 'rejected' && step === 'approved') return 'rejected';
    if (stepIdx < currentIdx) return 'done';
    if (stepIdx === currentIdx) return 'current';
    return 'pending';
  };

  return (
    <div>
      {/* Metrics Row */}
      <div className="grid4" style={{ marginBottom: '20px' }}>
        <MetricCard value={counts.total} label="Total Donors" color="blue"
          icon={<path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/>} />
        <MetricCard value={counts.pending + counts.review} label="Awaiting Review" color="amber"
          icon={<><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></>} />
        <MetricCard value={counts.approved} label="Approved Donors" color="purple"
          icon={<><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></>} />
        <MetricCard value={`${counts.rejectionRate}%`} label="Rejection Rate" color="red"
          icon={<><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></>} />
      </div>

      {/* Verification Performance */}
      <div className="card" style={{ marginBottom: '20px' }}>
        <div className="card-header flex justify-between items-center">
          <div>
            <div className="card-title">Verification Pipeline</div>
            <div className="card-sub">Current donor verification status breakdown</div>
          </div>
        </div>
        <div style={{ display: 'flex', gap: '8px', flexWrap: 'wrap' }}>
          {[
            { label: 'Registered', val: counts.total, color: '#8494a8' },
            { label: 'Pending', val: counts.pending, color: '#e8900a' },
            { label: 'Under Review', val: counts.review, color: '#1a5c9e' },
            { label: 'Approved', val: counts.approved, color: '#0eb07a' },
            { label: 'Rejected', val: counts.rejected, color: '#d63e3e' },
          ].map((item, i) => (
            <div key={i} style={{ flex: 1, minWidth: '100px', background: 'var(--surface2)', borderRadius: 'var(--radius)', padding: '12px 16px', borderTop: `3px solid ${item.color}` }}>
              <div style={{ fontSize: '22px', fontWeight: '700', color: 'var(--text1)' }}>{item.val || 0}</div>
              <div style={{ fontSize: '12px', color: 'var(--text3)', marginTop: '2px' }}>{item.label}</div>
            </div>
          ))}
        </div>
      </div>

      {/* Search & Filters */}
      <div className="card" style={{ marginBottom: '20px' }}>
        <div style={{ display: 'flex', gap: '12px', flexWrap: 'wrap', alignItems: 'flex-end' }}>
          <div style={{ flex: 2, minWidth: '200px' }}>
            <label className="form-label">Search Donors</label>
            <div className="search-bar" style={{ width: '100%' }}>
              <svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
              <input value={search} onChange={e => setSearch(e.target.value)}
                placeholder="Search by name, unique ID, email, blood type..." style={{ width: '100%' }} />
            </div>
          </div>
          <div style={{ flex: 1, minWidth: '120px' }}>
            <label className="form-label">Blood Type</label>
            <select className="form-select" value={filterBlood} onChange={e => setFilterBlood(e.target.value)}>
              <option value="">All Types</option>
              {BLOOD_TYPES.map(b => <option key={b} value={b}>{b}</option>)}
            </select>
          </div>
          <div style={{ flex: 1, minWidth: '130px' }}>
            <label className="form-label">Verification Status</label>
            <select className="form-select" value={filterStatus} onChange={e => setFilterStatus(e.target.value)}>
              <option value="">All Status</option>
              <option value="pending">Pending</option>
              <option value="under_review">Under Review</option>
              <option value="approved">Approved</option>
              <option value="rejected">Rejected</option>
            </select>
          </div>
          <div style={{ flex: 1, minWidth: '120px' }}>
            <label className="form-label">Organ Pledged</label>
            <select className="form-select" value={filterOrgan} onChange={e => setFilterOrgan(e.target.value)}>
              <option value="">All Organs</option>
              {ORGANS.map(o => <option key={o} value={o}>{o.charAt(0).toUpperCase() + o.slice(1)}</option>)}
            </select>
          </div>
          <div style={{ flex: 1, minWidth: '120px' }}>
            <label className="form-label">From Date</label>
            <CheckedInput kind="date" label="From" max={filterDateTo || undefined} type="date" className="form-input" value={filterDateFrom} onChange={e => setFilterDateFrom(e.target.value)} />
          </div>
          <div style={{ flex: 1, minWidth: '120px' }}>
            <label className="form-label">To Date</label>
            <CheckedInput kind="date" label="To" min={filterDateFrom || undefined} type="date" className="form-input" value={filterDateTo} onChange={e => setFilterDateTo(e.target.value)} />
          </div>
          {hasFilters && (
            <button className="btn btn-ghost btn-sm" onClick={resetFilters} style={{ alignSelf: 'flex-end' }}>
              Clear Filters
            </button>
          )}
        </div>
      </div>

      {/* Tabs */}
      <div style={{ display: 'flex', gap: '4px', marginBottom: '16px', background: 'var(--surface)', borderRadius: 'var(--radius)', padding: '4px', border: '1px solid var(--border)', width: 'fit-content' }}>
        {[
          { key: 'all', label: `All (${donors.length})` },
          { key: 'pending', label: `Pending (${counts.pending})` },
          { key: 'review', label: `Under Review (${counts.review})` },
          { key: 'approved', label: `Approved (${counts.approved})` },
          { key: 'rejected', label: `Rejected (${counts.rejected})` },
          { key: 'appeal', label: `Under Appeal (${donors.filter(d => !!appealByDonor[d.id]).length})` },
        ].map(t => (
          <button key={t.key} onClick={() => setActiveTab(t.key)}
            style={{
              padding: '6px 14px', borderRadius: '6px', border: 'none',
              fontSize: '12px', fontWeight: '600', cursor: 'pointer',
              background: activeTab === t.key ? 'var(--primary)' : 'transparent',
              color: activeTab === t.key ? '#fff' : 'var(--text2)',
              transition: 'all .15s'
            }}>
            {t.label}
          </button>
        ))}
      </div>

      {/* Donor List */}
      <div className="card">
        {filteredDonors.length === 0 ? (
          <div className="empty-state">
            <div className="empty-state-icon">❤️</div>
            <h3>No donors found</h3>
            <p>No donors match your current filters. Try adjusting your search criteria.</p>
          </div>
        ) : (
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Donor</th>
                  <th>Blood Type</th>
                  <th>Age</th>
                  <th>Pledged Organs</th>
                  <th>Verification</th>
                  <th>Registered</th>
                  <th>Documents</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody>
                {pagedDonors.map(donor => {
                  const vs = donor.verificationStatus || 'pending';
                  const sc = statusConfig[vs] || statusConfig.pending;
                  const docs = latestDocsByType(donor.uploadedDocuments || []);
                  return (
                    <tr key={donor.id}>
                      <td>
                        <div style={{ display: 'flex', alignItems: 'center', gap: '10px' }}>
                          <div style={{ width: '36px', height: '36px', background: 'var(--primary-light)', borderRadius: '50%', display: 'flex', alignItems: 'center', justifyContent: 'center', fontSize: '13px', fontWeight: '700', color: 'var(--primary)', flexShrink: 0 }}>
                            {initials(donor.name)}
                          </div>
                          <div>
                            <div style={{ fontWeight: '600', fontSize: '13px' }}>{donor.name}</div>
                            <div style={{ fontSize: '11px', color: 'var(--text3)' }}>{donor.email}</div>
                            <div style={{ fontSize: '11px', color: 'var(--text3)', fontFamily: 'monospace' }}>{patientCode(donor)}</div>
                          </div>
                        </div>
                      </td>
                      <td>
                        <span style={{ background: 'var(--danger-light)', color: 'var(--danger)', padding: '3px 8px', borderRadius: '6px', fontSize: '12px', fontWeight: '700' }}>
                          {donor.bloodType || '—'}
                        </span>
                      </td>
                      <td style={{ fontSize: '13px' }}>{donor.age || '—'}</td>
                      <td>
                        <div style={{ display: 'flex', flexWrap: 'wrap', gap: '4px' }}>
                          {(donor.pledgedOrgans || ['All Organs']).map(o => (
                            <span key={o} className="badge badge-blue" style={{ fontSize: '10px' }}>{o}</span>
                          ))}
                        </div>
                      </td>
                      <td>
                        <span className={`badge ${sc.cls}`}>{sc.label}</span>
                        {donor.withdrawnAt && (
                          <span className="badge badge-gray" style={{ marginLeft: '6px', fontSize: '10px' }}
                            title={`Withdrawn by the donor on ${new Date(donor.withdrawnAt).toLocaleDateString()}${donor.withdrawalReason ? `: ${donor.withdrawalReason}` : ''}. Not offered for matching.`}>
                            Withdrawn
                          </span>
                        )}
                        {appealByDonor[donor.id] && (
                          <span className="badge badge-amber" style={{ marginLeft: '6px', fontSize: '10px' }}>⚖️ Under Appeal</span>
                        )}
                      </td>
                      <td style={{ fontSize: '12px', color: 'var(--text3)' }}>
                        {donor.registrationDate ? new Date(donor.registrationDate).toLocaleDateString() : '—'}
                      </td>
                      <td>
                        <span style={{ fontSize: '12px', color: docs.length > 0 ? 'var(--accent)' : 'var(--warning)' }}>
                          {docs.length} file{docs.length !== 1 ? 's' : ''}
                        </span>
                      </td>
                      <td>
                        <button className="btn btn-outline btn-sm" onClick={() => openDonorModal(donor)}>
                          Review
                        </button>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
            <div style={{ padding: '0 12px 12px' }}>
              <Pagination page={page} setPage={setPage} totalPages={totalPages} total={total} pageSize={pageSize} label="donors" />
            </div>
          </div>
        )}
      </div>

      {/* Donor Review Modal */}
      {showModal && selectedDonor && (
        <div className="modal-overlay show" onClick={e => e.target === e.currentTarget && setShowModal(false)}>
          <div className="modal" style={{ maxWidth: '680px', width: '95%' }}>
            <div className="modal-header">
              <div>
                <h3>Donor Verification — {selectedDonor.name}</h3>
                <div style={{ fontSize: '12px', color: 'var(--text3)', marginTop: '2px' }}>{selectedDonor.email}</div>
              </div>
              <button className="modal-close" onClick={() => setShowModal(false)}>×</button>
            </div>
            <div className="modal-body" style={{ maxHeight: '70vh' }}>

              {/* Verification Progress */}
              <div style={{ marginBottom: '20px' }}>
                <div style={{ fontSize: '12px', fontWeight: '700', color: 'var(--text3)', marginBottom: '12px', textTransform: 'uppercase', letterSpacing: '.5px' }}>
                  Verification Progress
                </div>
                <div style={{ display: 'flex', alignItems: 'center', gap: '0' }}>
                  {['registered', 'submitted', 'under_review', 'approved'].map((step, i, arr) => {
                    const st = getStepStatus(selectedDonor, step);
                    const labels = { registered: 'Registered', submitted: 'Submitted', under_review: 'Under Review', approved: 'Approved' };
                    const colors = { done: '#0eb07a', current: '#1a5c9e', pending: '#e2e6ed', rejected: '#d63e3e' };
                    return (
                      <div key={step} style={{ display: 'flex', alignItems: 'center', flex: i < arr.length - 1 ? 1 : 'none' }}>
                        <div style={{ textAlign: 'center' }}>
                          <div style={{ width: '32px', height: '32px', borderRadius: '50%', background: colors[st], display: 'flex', alignItems: 'center', justifyContent: 'center', margin: '0 auto 4px', color: st === 'pending' ? 'var(--text3)' : '#fff', fontSize: '13px', fontWeight: '700' }}>
                            {st === 'done' ? '✓' : st === 'rejected' ? '✗' : i + 1}
                          </div>
                          <div style={{ fontSize: '10px', fontWeight: '600', color: st === 'current' ? 'var(--primary)' : 'var(--text3)', whiteSpace: 'nowrap' }}>{labels[step]}</div>
                        </div>
                        {i < arr.length - 1 && (
                          <div style={{ flex: 1, height: '2px', background: st === 'done' ? '#0eb07a' : 'var(--border)', margin: '0 4px', marginBottom: '16px' }}></div>
                        )}
                      </div>
                    );
                  })}
                </div>
              </div>

              {/* Patient Info Header — View / Download */}
              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '12px', flexWrap: 'wrap', gap: '8px' }}>
                <div style={{ fontSize: '12px', fontWeight: '700', color: 'var(--text3)', textTransform: 'uppercase', letterSpacing: '.5px' }}>
                  Patient Information
                </div>
                <div style={{ display: 'flex', gap: '6px' }}>
                  <button
                    type="button"
                    className="btn btn-xs btn-outline"
                    onClick={() => generateRegistrationPDF(selectedDonor)}
                    title="Open full patient report in a new tab"
                  >
                    👁 View Full Info
                  </button>
                  <button
                    type="button"
                    className="btn btn-xs btn-primary"
                    onClick={() => generateRegistrationPDF(selectedDonor)}
                    title="Open patient report — use Save as PDF / Print to download"
                  >
                    ⬇ Download Report
                  </button>
                </div>
              </div>

              {/* Donor Info */}
              <div className="stack-sm" style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '12px', marginBottom: '16px' }}>
                {[
                  { label: 'Blood Type', val: selectedDonor.bloodType || '—' },
                  { label: 'Age', val: selectedDonor.age || '—' },
                  { label: 'Registration Date', val: selectedDonor.registrationDate ? new Date(selectedDonor.registrationDate).toLocaleDateString() : '—' },
                  { label: 'Consent Signed', val: selectedDonor.consentSigned ? 'Yes' : 'No' },
                ].map((f, i) => (
                  <div key={i} style={{ background: 'var(--surface2)', padding: '10px 14px', borderRadius: 'var(--radius)' }}>
                    <div style={{ fontSize: '10px', color: 'var(--text3)', marginBottom: '3px', textTransform: 'uppercase', fontWeight: '700', letterSpacing: '.3px' }}>{f.label}</div>
                    <div style={{ fontSize: '13px', fontWeight: '600' }}>{f.val}</div>
                  </div>
                ))}
              </div>

              {selectedDonor.medicalHistory && (
                <div style={{ background: 'var(--surface2)', padding: '12px 14px', borderRadius: 'var(--radius)', marginBottom: '16px' }}>
                  <div style={{ fontSize: '11px', fontWeight: '700', color: 'var(--text3)', marginBottom: '6px', textTransform: 'uppercase' }}>Medical History</div>
                  <div style={{ fontSize: '13px', color: 'var(--text1)', lineHeight: '1.6' }}>{selectedDonor.medicalHistory}</div>
                </div>
              )}

              {/* Documents Review */}
              <div style={{ marginBottom: '16px' }}>
                <div style={{ fontSize: '12px', fontWeight: '700', color: 'var(--text3)', marginBottom: '10px', textTransform: 'uppercase', letterSpacing: '.5px' }}>
                  Document Review
                </div>
                {currentUser.role === 'hospital' && selectedDonor.preferredHospitalId !== currentUser.id ? (
                  <div style={{ background: 'var(--danger-light)', border: '1px solid var(--danger)', borderRadius: 'var(--radius)', padding: '12px', fontSize: '13px', color: 'var(--danger)' }}>
                    🔒 Documents are only visible to the assigned hospital
                  </div>
                ) : latestDocsByType(selectedDonor.uploadedDocuments || []).length === 0 ? (
                  <div style={{ background: 'var(--warning-light)', border: '1px solid var(--warning)', borderRadius: 'var(--radius)', padding: '12px', fontSize: '13px', color: 'var(--warning)' }}>
                    No documents uploaded yet
                  </div>
                ) : (
                  <div style={{ display: 'flex', flexDirection: 'column', gap: '8px' }}>
                    {latestDocsByType(selectedDonor.uploadedDocuments || []).map((doc, i) => {
                      const dStatus = doc.status || 'pending';
                      return (
                        <div key={doc.id || i} style={{ display: 'flex', alignItems: 'center', gap: '10px', padding: '10px 14px', border: '1px solid var(--border)', borderRadius: 'var(--radius)', background: 'var(--surface)' }}>
                          <div style={{ width: '32px', height: '32px', background: 'var(--primary-light)', borderRadius: '6px', display: 'flex', alignItems: 'center', justifyContent: 'center', fontSize: '16px', flexShrink: 0 }}>
                            📄
                          </div>
                          <div style={{ flex: 1 }}>
                            <div style={{ fontSize: '13px', fontWeight: '600' }}>{docTypeLabel(doc.documentType)}</div>
                            <div style={{ fontSize: '11px', color: 'var(--text3)' }}>
                              {doc.name} • {(doc.size / 1024).toFixed(1)} KB
                            </div>
                          </div>
                          <div style={{ display: 'flex', gap: '6px', alignItems: 'center', flexWrap: 'wrap' }}>
                            <span className={`badge ${dStatus === 'approved' ? 'badge-green' : dStatus === 'rejected' ? 'badge-red' : 'badge-amber'}`} style={{ fontSize: '10px' }}>
                              {dStatus}
                            </span>
                            <button className="btn btn-xs btn-outline" onClick={() => openDocViewer(doc)} title="View document in viewer">👁 View</button>
                            <button className="btn btn-xs btn-outline" onClick={() => downloadDocument(doc)} title="Download document file">⬇ Download</button>
                            <button className="btn btn-ghost btn-xs" onClick={() => handleDocStatus(doc.id, 'approved')}>✓ OK</button>
                            <button className="btn btn-xs" style={{ background: 'var(--danger-light)', color: 'var(--danger)', border: 'none' }}
                              onClick={() => handleDocStatus(doc.id, 'rejected')}>✗ Reject</button>
                          </div>
                        </div>
                      );
                    })}
                  </div>
                )}
              </div>

              {/* Required docs checklist */}
              <div style={{ background: 'var(--surface2)', padding: '12px 14px', borderRadius: 'var(--radius)', marginBottom: '16px' }}>
                <div style={{ fontSize: '11px', fontWeight: '700', color: 'var(--text3)', marginBottom: '8px', textTransform: 'uppercase' }}>Required Documents</div>
                {[
                  { key: 'cnic_front', label: 'CNIC — Front Side', required: true },
                  { key: 'cnic_back', label: 'CNIC — Back Side', required: true },
                  { key: 'medicalCertificate', label: 'Medical Fitness Certificate', required: false },
                ].map(req => {
                  const hasDoc = (selectedDonor.uploadedDocuments || []).some(d => d.documentType === req.key);
                  return (
                    <div key={req.key} style={{ display: 'flex', alignItems: 'center', gap: '8px', padding: '6px 0', borderBottom: '1px solid var(--border)' }}>
                      <span style={{ color: hasDoc ? 'var(--accent)' : (req.required ? 'var(--danger)' : 'var(--text3)'), fontWeight: '700', fontSize: '14px' }}>{hasDoc ? '✓' : (req.required ? '✗' : '—')}</span>
                      <span style={{ fontSize: '13px', color: 'var(--text1)' }}>{req.label}{!req.required && ' (Optional)'}</span>
                      {!hasDoc && req.required && <span className="badge badge-red" style={{ fontSize: '10px', marginLeft: 'auto' }}>Missing</span>}
                      {!hasDoc && !req.required && <span className="badge badge-gray" style={{ fontSize: '10px', marginLeft: 'auto' }}>Not provided</span>}
                    </div>
                  );
                })}
              </div>

              {/* Appeal Review — shown when this donor has a pending appeal */}
              {appealByDonor[selectedDonor.id] && (() => {
                const ap = appealByDonor[selectedDonor.id];
                const rejectingAdminId = ap.original_admin_id || ap.originalAdminId;
                const isConflict = rejectingAdminId && Number(rejectingAdminId) === Number(currentUser.id);
                return (
                  <div style={{ marginBottom: '16px', border: '1px solid var(--warning)', borderRadius: 'var(--radius)', background: 'var(--warning-light)', padding: '14px' }}>
                    <div style={{ fontSize: '12px', fontWeight: '700', color: 'var(--warning)', textTransform: 'uppercase', letterSpacing: '.5px', marginBottom: '8px' }}>
                      ⚖️ Appeal Under Review
                    </div>
                    <div style={{ fontSize: '12px', color: 'var(--text2)', marginBottom: '6px' }}>
                      <strong>Original rejection reason:</strong> {ap.original_reason || ap.originalReason || '—'}
                    </div>
                    <div style={{ fontSize: '13px', color: 'var(--text1)', background: 'var(--surface)', borderRadius: '6px', padding: '10px', marginBottom: '8px' }}>
                      <strong>Donor's appeal:</strong> {ap.explanation}
                    </div>
                    {isConflict ? (
                      <div style={{ fontSize: '12px', color: 'var(--danger)', fontWeight: '600' }}>
                        🔒 You rejected this case, so you cannot review its appeal. Another admin of this hospital must decide.
                      </div>
                    ) : (
                      <div style={{ fontSize: '12px', color: 'var(--text3)' }}>
                        Add review notes below, then Uphold or Reverse the decision.
                      </div>
                    )}
                  </div>
                );
              })()}

              {/* Verification Notes */}
              <div style={{ marginBottom: '16px' }}>
                <label className="form-label">{appealByDonor[selectedDonor.id] ? 'Appeal Review Notes' : 'Verification Notes / Reason'}</label>
                <CheckedArea label="Notes" max={2000} className="form-input" style={{ height: '80px', resize: 'vertical', paddingTop: '8px' }}
                  value={verifyNotes} onChange={e => setVerifyNotes(e.target.value)}
                  placeholder="Add notes about this donor's verification (required for rejection)..." />
              </div>

              {selectedDonor.verificationNotes && selectedDonor.verificationStatus && (
                <div className="alert alert-info" style={{ marginBottom: '0' }}>
                  <span className="alert-icon">📝</span>
                  <div className="alert-content">
                    <h4>Previous Notes</h4>
                    <p>{selectedDonor.verificationNotes}</p>
                  </div>
                </div>
              )}
            </div>

            <div className="modal-footer">
              <button className="btn btn-ghost btn-sm" onClick={() => setShowModal(false)}>Cancel</button>
              {appealByDonor[selectedDonor.id] ? (() => {
                const ap = appealByDonor[selectedDonor.id];
                const rejectingAdminId = ap.original_admin_id || ap.originalAdminId;
                const isConflict = rejectingAdminId && Number(rejectingAdminId) === Number(currentUser.id);
                const busy = !!appealDecision;
                return (
                  <>
                    <button className="btn btn-danger btn-sm" disabled={isConflict || busy}
                      onClick={() => handleAppealDecision('uphold')}>
                      {appealDecision === 'uphold' ? 'Saving...' : 'Uphold Rejection'}
                    </button>
                    <button className="btn btn-primary btn-sm" disabled={isConflict || busy}
                      onClick={() => handleAppealDecision('reverse')}>
                      {appealDecision === 'reverse' ? 'Saving...' : 'Reverse — Reopen Case'}
                    </button>
                  </>
                );
              })() : (
                <>
                  <button className="btn btn-sm" style={{ background: 'var(--warning-light)', color: 'var(--warning)', border: '1px solid var(--warning)' }}
                    onClick={handleMarkUnderReview} disabled={verifying}>
                    Mark Under Review
                  </button>
                  <button className="btn btn-danger btn-sm" onClick={() => handleVerify('rejected')} disabled={verifying}>
                    Reject
                  </button>
                  <button className="btn btn-primary btn-sm" onClick={() => handleVerify('approved')} disabled={verifying}>
                    {verifying ? 'Saving...' : 'Approve Donor'}
                  </button>
                </>
              )}
            </div>
          </div>
        </div>
      )}

      {/* Document Viewer (shared, with minimize / restore / fullscreen / close) */}
      {lightboxDoc && <DocumentViewer doc={lightboxDoc} onClose={() => {
        if (lightboxDoc.data?.startsWith('blob:')) URL.revokeObjectURL(lightboxDoc.data);
        setLightboxDoc(null);
      }} />}
    </div>
  );
};

const MetricCard = ({ value, label, color, icon }) => {
  const colors = { blue: { bg: 'var(--primary-light)', fg: 'var(--primary)' }, amber: { bg: 'var(--warning-light)', fg: 'var(--warning)' }, red: { bg: 'var(--danger-light)', fg: 'var(--danger)' }, green: { bg: 'var(--accent-light)', fg: 'var(--accent)' }, purple: { bg: '#f3f0ff', fg: '#7c5cbf' } };
  const c = colors[color] || colors.blue;
  return (
    <div className="stat-card">
      <div className="stat-icon" style={{ background: c.bg, color: c.fg }}>
        <svg viewBox="0 0 24 24" strokeWidth="1.8" fill="none" stroke="currentColor">{icon}</svg>
      </div>
      <div className="stat-value">{value}</div>
      <div className="stat-label">{label}</div>
    </div>
  );
};

export default DonorManagement;
