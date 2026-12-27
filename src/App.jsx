import { useState, useEffect, lazy, Suspense } from 'react';
import { getCurrentUser, logout, initSuperAdmin, login, getUnreadNotifications } from './utils/auth';
import { getMeViaAPI, exchangeGoogleCode } from './utils/api';
import { toast } from './utils/toast';
import Login from './components/Login';
import Register from './components/Register';
import Dashboard from './components/Dashboard';
import ErrorBoundary from './components/ErrorBoundary';
// Heavy pages — lazy-loaded so they don't bloat the initial bundle
const UserManagement     = lazy(() => import('./components/UserManagement'));
const AccountSettings    = lazy(() => import('./components/AccountSettings'));
const DonorManagement    = lazy(() => import('./components/DonorManagement'));
const RecipientManagement = lazy(() => import('./components/RecipientManagement'));
const DonorRecipientWizard = lazy(() => import('./components/DonorRecipientWizard'));
const EmployeeManagement = lazy(() => import('./components/EmployeeManagement'));
const DoctorDashboard    = lazy(() => import('./components/DoctorDashboard'));
const DataEntryDashboard = lazy(() => import('./components/DataEntryDashboard'));
const AuditorDashboard   = lazy(() => import('./components/AuditorDashboard'));
const AllocationEngine   = lazy(() => import('./components/AllocationEngine'));
const AllocationPolicies = lazy(() => import('./components/AllocationPolicies'));
const MatchingGovernance = lazy(() => import('./components/MatchingGovernance'));
const FairnessLab        = lazy(() => import('./components/FairnessLab'));
const ApprovalBoard      = lazy(() => import('./components/ApprovalBoard'));
const OrganLifecycle     = lazy(() => import('./components/OrganLifecycle'));
const SurgerySchedule    = lazy(() => import('./components/SurgerySchedule'));
const OutcomeAnalytics   = lazy(() => import('./components/OutcomeAnalytics'));
const GovernanceAlerts   = lazy(() => import('./components/GovernanceAlerts'));
const PublicPortal       = lazy(() => import('./components/PublicPortal'));
// Roles that see the Public Portal as a page in the sidebar.
const PORTAL_IN_NAV = ['super_admin', 'admin', 'auditor'];
const AdminRequests      = lazy(() => import('./components/AdminRequests'));
const HospitalRegistrationForm = lazy(() => import('./components/HospitalRegistrationForm'));
const VerifyEmail = lazy(() => import('./components/VerifyEmail'));
import './styles/App.css';
import { initials } from './utils/identity';

/**
 * The OAuth callback query string, captured at module load.
 *
 * This has to happen here, not inside an effect. The history/popstate effect
 * further down calls `replaceState(..., window.location.pathname + hash)` to
 * normalise the URL on first load — and `pathname` carries no query string, so
 * that call silently destroys `?google_code=…` before the OAuth effect, declared
 * later, ever gets to read it. React runs effects in declaration order, so the
 * OAuth handler always lost the race and every Google sign-in fell through to
 * "no session" and bounced back to the login screen.
 *
 * Module scope runs once, before React mounts and before any effect, which is
 * the only point guaranteed to be earlier than the rewrite.
 */
const OAUTH_SEARCH = typeof window !== 'undefined' ? window.location.search : '';
let googleCodeUsed = false;

// The login screen shows the emailed-code step and the banned/deleted notices.
const showOnLogin = (result) => {
  window.__googleResult = result;
  window.dispatchEvent(new CustomEvent('google:result'));
};

const PageLoader = () => (
  <div style={{ padding: '40px', textAlign: 'center', color: 'var(--text2)', fontSize: '13px' }}>
    Loading…
  </div>
);

function App() {
  const [currentUser, setCurrentUser] = useState(null);
  const [currentPage, setCurrentPage] = useState('dashboard');
  // On a phone the menu slides over the page and starts closed.
  const isNarrow = () => typeof window !== 'undefined' && window.innerWidth <= 768;
  const [sidebarCollapsed, setSidebarCollapsed] = useState(isNarrow);
  // Turning a tablet or shrinking the window must not leave the menu covering the page.
  useEffect(() => {
    const phone = window.matchMedia('(max-width: 768px)');
    const follow = (e) => setSidebarCollapsed(e.matches);
    phone.addEventListener('change', follow);
    return () => phone.removeEventListener('change', follow);
  }, []);
  const [showRegister, setShowRegister] = useState(false);
  const [unreadCount, setUnreadCount] = useState(0);
  const [settingsTab, setSettingsTab] = useState(null);
  // Pages the user has visited at least once — they stay mounted in the DOM for instant re-display
  const [visitedPages, setVisitedPages] = useState(() => new Set(['dashboard']));

  // Track every page visit
  useEffect(() => {
    setVisitedPages(prev => prev.has(currentPage) ? prev : new Set([...prev, currentPage]));
  }, [currentPage]);

  // Wipe the visit memory when the user changes (login/logout) so role-restricted pages from previous sessions don't bleed in
  useEffect(() => {
    setVisitedPages(new Set(['dashboard']));
  }, [currentUser?.id]);

  // Sync browser back/forward with app page state — including unauthenticated
  // screens (login / register). Each navigation gets a #hash so the address
  // bar visibly reflects the page; popstate restores both the page AND the
  // login/register toggle so back/forward work everywhere.
  useEffect(() => {
    const handlePopState = (e) => {
      const fromHash = window.location.hash.replace(/^#/, '');
      const stateObj = e.state || {};
      const page = stateObj.page || (fromHash && fromHash !== 'register' ? fromHash : 'dashboard');
      const tab  = stateObj.settingsTab ?? null;
      const wantsRegister = stateObj.showRegister === true || fromHash === 'register';
      setCurrentPage(page);
      setSettingsTab(tab);
      setShowRegister(wantsRegister);
    };
    window.addEventListener('popstate', handlePopState);

    // On first load, honour any #hash deep-link (e.g. visiting
    // http://localhost:3000/#donors or /#register) and replace the current
    // entry so the browser's back stack starts from a known state.
    const initialFromHash = window.location.hash.replace(/^#/, '');
    // A visitor with no session and no deep link lands on the public portal
    // (Module 12); everyone else lands where they did before.
    const noSession = !localStorage.getItem('odcat_token') && !OAUTH_SEARCH;
    const initialPage = initialFromHash && initialFromHash !== 'register'
      ? initialFromHash
      : (!initialFromHash && noSession ? 'portal' : 'dashboard');
    if (initialPage !== 'dashboard') setCurrentPage(initialPage);
    if (initialFromHash === 'register') setShowRegister(true);

    if (initialFromHash === 'register') {
      // Landing directly on /#register (typed URL, refresh, deep link) —
      // synthesize a Login entry BENEATH so the browser Back arrow works:
      //   1. Replace the current entry with a Login-shaped state at /#dashboard
      //   2. Push the Register entry back on top at /#register
      // History stack becomes: [Login, Register], so Back returns to Login
      // and Forward returns to Register the way the user expects.
      window.history.replaceState(
        { page: 'dashboard', settingsTab: null, showRegister: false },
        '',
        window.location.pathname + '#dashboard'
      );
      window.history.pushState(
        { page: 'dashboard', settingsTab: null, showRegister: true, regStep: 1, regAccountType: null },
        '',
        window.location.pathname + '#register'
      );
    } else {
      window.history.replaceState(
        { page: initialPage, settingsTab: null, showRegister: false },
        '',
        window.location.pathname + (initialFromHash ? `#${initialFromHash}` : (initialPage === 'portal' ? '#portal' : ''))
      );
    }
    return () => window.removeEventListener('popstate', handlePopState);
  }, []);

  // Go FORWARD from Login → Register. This is a new navigation, so we PUSH a
  // history entry — the browser Back arrow then returns to Login naturally.
  const goToRegisterScreen = () => {
    window.history.pushState({
      page: 'dashboard', settingsTab: null,
      showRegister: true, regStep: 1, regAccountType: null,
    }, '', window.location.pathname + '#register');
    setShowRegister(true);
  };

  // Go BACK from Register → Login. The key fix: this must POP the existing
  // Login entry (history.back()), NOT push a fresh one. Pushing a duplicate
  // Login on top of [Login, Register] produced [Login, Register, Login], which
  // left the Forward arrow dead and the Back arrow phantom-highlighted on the
  // "first" page. Because we always reach Register from a Login entry (in-app
  // link, or the synthesized entry when deep-linking to #register), there is
  // always a Login entry beneath to pop to. We fall back to an in-place swap
  // only in the unexpected case where there isn't one.
  const backToLoginScreen = () => {
    if (window.history.state?.showRegister === true) {
      window.history.back();
    } else {
      window.history.replaceState(
        { page: 'dashboard', settingsTab: null, showRegister: false },
        '', window.location.pathname + '#dashboard'
      );
      setShowRegister(false);
    }
  };

  // Global 401 interceptor — when the backend rejects a stale token, log the user out cleanly
  // instead of leaving them on a half-loaded page.
  // Skipped if the user just deliberately logged out OR if it's a login/register/logout endpoint.
  useEffect(() => {
    const origFetch = window.fetch;
    let alreadyHandled = false;
    window.fetch = async (...args) => {
      const response = await origFetch(...args);
      const url = typeof args[0] === 'string' ? args[0] : args[0]?.url;
      const isApi = url && url.includes('/api/');
      const isAuthEndpoint = url && (url.includes('/api/login') || url.includes('/api/register') || url.includes('/api/logout'));
      // Suppress for ~3s after a deliberate logout — any in-flight calls from kept-mounted pages will 401 and we ignore those
      const recentlyLoggedOut = window.__odcatLogoutAt && (Date.now() - window.__odcatLogoutAt < 3000);
      if (response.status === 401 && isApi && !isAuthEndpoint && !recentlyLoggedOut && !alreadyHandled) {
        alreadyHandled = true;
        localStorage.removeItem('odcat_token');
        localStorage.removeItem('odcat_user');
        localStorage.removeItem('odcat_current');
        window.dispatchEvent(new CustomEvent('auth:expired'));
        setTimeout(() => { alreadyHandled = false; }, 1500);
      }
      return response;
    };
    return () => { window.fetch = origFetch; };
  }, []);

  useEffect(() => {
    const handler = () => {
      if (currentUser) {
        toast('Your session has expired. Please log in again.', 'warning');
        setCurrentUser(null);
        setCurrentPage('dashboard');
        setSettingsTab(null);
      }
    };
    window.addEventListener('auth:expired', handler);
    return () => window.removeEventListener('auth:expired', handler);
  }, [currentUser]);

  useEffect(() => {
    initSuperAdmin();

    // Coming back from Google, the URL carries one of:
    //   ?error=...              → friendly error toast
    //   ?error=...&register=1   → unregistered email; toast + jump to Create account
    //   ?google_code=...        → one-time code, swapped for a session below
    // Read the snapshot taken at module load, not window.location — by the time
    // this runs the URL has already been normalised and the params are gone.
    const params = new URLSearchParams(OAUTH_SEARCH);
    const oauthError = params.get('error');
    const googleCode = params.get('google_code');

    if (oauthError) {
      toast(oauthError, 'error');
      // Clean the OAuth params out of the URL, leaving a Login-shaped entry beneath.
      window.history.replaceState(
        { page: 'dashboard', settingsTab: null, showRegister: false },
        '', window.location.pathname + '#dashboard'
      );
      // `register=1` → unregistered Google email: send them straight to Create account.
      if (params.get('register') === '1') {
        goToRegisterScreen();
      }
      return;
    }

    if (googleCode) {
      if (googleCodeUsed) return; // the code works once; React's dev mode runs this twice
      googleCodeUsed = true;
      window.history.replaceState({ page: 'dashboard', settingsTab: null }, '', window.location.pathname + '#dashboard');
      exchangeGoogleCode(googleCode)
        .then(result => {
          if (result.requires_2fa) return showOnLogin(result);

          const user = result.user;
          setCurrentUser(user);
          if (result.setup) {
            // A brand-new account has an email and a role and nothing else yet.
            toast(`Welcome, ${user.name?.split(' ')[0] || 'there'}! Just a few details to finish.`, 'success');
            if (user.role === 'hospital') setCurrentPage('complete-hospital-registration');
            else if (user.role === 'donor' || user.role === 'recipient') setCurrentPage('complete-registration');
            return;
          }
          toast(`Welcome, ${user.name?.split(' ')[0] || 'User'}!`, 'success');
        })
        .catch(err => {
          if (err.banned || err.deleted) return showOnLogin(err);
          toast(err.message || 'Google sign-in failed. Please try again.', 'error');
        });
      return;
    }

    const token = localStorage.getItem('odcat_token');
    const cached = getCurrentUser();
    if (!token || !cached) return; // no session to restore
    // Show cached user immediately for instant UI, then validate token in background
    setCurrentUser(cached);
    getMeViaAPI()
      .then(fresh => {
        setCurrentUser(fresh);
        // Keep the cache current too, or the next reload starts from stale data.
        localStorage.setItem('odcat_current', JSON.stringify(fresh));
      })
      .catch(() => {
        // Token expired or revoked — clear everything and show login
        localStorage.removeItem('odcat_token');
        localStorage.removeItem('odcat_user');
        localStorage.removeItem('odcat_current');
        setCurrentUser(null);
      });
  }, []);

  useEffect(() => {
    if (!currentUser || !localStorage.getItem('odcat_token')) {
      setUnreadCount(0);
      return;
    }
    const refresh = () => {
      getUnreadNotifications(currentUser.id)
        .then(unread => setUnreadCount(unread.length))
        .catch(() => setUnreadCount(0));
    };
    refresh();
    // Poll the unread count every 30s so the topbar badge stays current
    const intervalId = setInterval(refresh, 30000);
    const onFocus = () => refresh();
    window.addEventListener('focus', onFocus);
    return () => {
      clearInterval(intervalId);
      window.removeEventListener('focus', onFocus);
    };
  }, [currentUser?.id]);

  // Refresh current user from API
  const refreshCurrentUser = async () => {
    try {
      const user = await getMeViaAPI();
      if (user) {
        localStorage.setItem('odcat_current', JSON.stringify(user));
        setCurrentUser(user);
      }
    } catch {
      const user = getCurrentUser();
      if (user) setCurrentUser(user);
    }
  };

  // Internal helper: jump to a page AND write the corresponding history entry,
  // so the browser address bar + back/forward stay in sync. We can't reuse
  // navigateTo() here because it also calls refreshCurrentUser(), which we
  // don't want during the login-flow transition.
  const goToPage = (page) => {
    window.history.pushState({ page, settingsTab: null }, '', window.location.pathname + '#' + page);
    setCurrentPage(page);
    setSettingsTab(null);
  };

  const handleLoginSuccess = (user) => {
    setCurrentUser(user);
    // Brand-new accounts that haven't completed registration yet → take them straight to the role-specific form.
    // `registrationComplete` is set by the wizard / hospital form on completion.
    if (user.registrationComplete === false || user.registration_complete === false) {
      if (user.role === 'donor' || user.role === 'recipient') {
        goToPage('complete-registration');
        return;
      }
      if (user.role === 'hospital') {
        goToPage('complete-hospital-registration');
        return;
      }
    }
    goToPage('dashboard');
  };

  const handleLogout = () => {
    // Mark the moment so the 401 interceptor knows any subsequent 401s are just leftover
    // calls from kept-mounted pages — NOT a session expiry.
    window.__odcatLogoutAt = Date.now();
    setCurrentUser(null);
    // Replace the current history entry so going Back after logout doesn't
    // land the user on a stale protected page (e.g. /#donors). The
    // unauthenticated view becomes the only entry of the post-logout stack.
    window.history.replaceState({ page: 'dashboard', settingsTab: null }, '', window.location.pathname + '#dashboard');
    setCurrentPage('dashboard');
    setSettingsTab(null);
    setUnreadCount(0);
    logout();
    toast('Signed out successfully.', 'info');
  };

  const navigateTo = (page, tab = null) => {
    const newTab = page === 'settings' ? tab : null;
    // Update the URL hash too so the browser address bar reflects the page
    // and back/forward give visible feedback. Path is preserved so the
    // /verify-email landing route is unaffected.
    const url = window.location.pathname + (page ? `#${page}` : '');
    window.history.pushState({ page, settingsTab: newTab }, '', url);
    setCurrentPage(page);
    setSettingsTab(newTab);
    if (isNarrow()) setSidebarCollapsed(true);
    refreshCurrentUser();
  };

  if (!currentUser && showRegister) {
    return (
      <>
        <div id="toast-container" className="toast-container"></div>
        <ErrorBoundary resetKey="register">
        <Register
          onRegistrationSuccess={async (regData) => {
            try {
              const loginResult = await login(regData.email, regData.password);
              setCurrentUser(loginResult);
              // Now authenticated — replace the #register entry with a clean
              // #dashboard one so the browser Back arrow can't return to the
              // just-submitted registration form.
              window.history.replaceState(
                { page: 'dashboard', settingsTab: null, showRegister: false },
                '', window.location.pathname + '#dashboard'
              );
              setShowRegister(false);
              if (regData.type === 'hospital') {
                toast(`Welcome, ${loginResult.name}! Your registration is under review.`, 'success');
              } else {
                toast(`Welcome, ${loginResult.name}! Your account is ready.`, 'success');
              }
            } catch {
              // Auto-login failed — fall back to the Login screen.
              backToLoginScreen();
              toast('Registration complete! Please sign in.', 'success');
            }
          }}
          onBackToLogin={backToLoginScreen}
        />
        </ErrorBoundary>
      </>
    );
  }

  // Module 12 — the public portal, the front door for visitors.
  const openPortal = () => {
    window.history.pushState({ page: 'portal', settingsTab: null, showRegister: false }, '', window.location.pathname + '#portal');
    setCurrentPage('portal');
  };
  const openSignIn = () => {
    window.history.pushState({ page: 'dashboard', settingsTab: null, showRegister: false }, '', window.location.pathname + '#dashboard');
    setCurrentPage('dashboard');
  };
  // Straight to the donor sign-up step: Register reads its step and account
  // type from this history entry, and Back returns to the portal.
  const registerAsDonor = () => {
    window.history.pushState({
      page: 'portal', settingsTab: null,
      showRegister: true, regStep: 2, regAccountType: 'donor',
    }, '', window.location.pathname + '#register');
    setShowRegister(true);
  };

  if (!currentUser && currentPage === 'portal') {
    return (
      <>
        <div id="toast-container" className="toast-container"></div>
        <ErrorBoundary resetKey="portal">
          <Suspense fallback={<PageLoader />}>
            <PublicPortal onSignIn={openSignIn} onRegisterDonor={registerAsDonor} />
          </Suspense>
        </ErrorBoundary>
      </>
    );
  }

  if (!currentUser) {
    return (
      <>
        <div id="toast-container" className="toast-container"></div>
        <ErrorBoundary resetKey="login">
          <Login
            onLoginSuccess={handleLoginSuccess}
            onCreateAccount={goToRegisterScreen}
            onOpenPortal={openPortal}
          />
        </ErrorBoundary>
      </>
    );
  }

  // Navigation items based on role
  const getNavItems = () => {
    const items = [
      { id: 'dashboard', label: 'Dashboard', icon: 'layout' }
    ];

    if (currentUser.role === 'super_admin') {
      items.push({ id: 'users', label: 'Hospital Registrations', icon: 'users' });
      // The super admin decides on requests; each hospital manages its own admins.
      items.push({ id: 'admin-requests', label: 'Admin Requests', icon: 'inbox' });
      items.push({ id: 'policies', label: 'Allocation Policy', icon: 'scale' });
      // Read-only oversight across every hospital's board (Module 7.4 comparison).
      items.push({ id: 'approvals', label: 'Approval Board', icon: 'checkCircle' });
      items.push({ id: 'organs', label: 'Organ Lifecycle', icon: 'snowflake' });
      items.push({ id: 'surgery', label: 'Surgery Schedule', icon: 'calendar' });
      items.push({ id: 'outcomes', label: 'Post-Transplant Outcomes', icon: 'activity' });
      items.push({ id: 'governance', label: 'Governance Alerts', icon: 'bell' });
    }

    if (currentUser.role === 'admin') {
      items.push({ id: 'users', label: 'User Management', icon: 'users' });
      items.push({ id: 'employees', label: 'Employees', icon: 'briefcase' });
      items.push({ id: 'donors', label: 'Donor Management', icon: 'heart' });
      items.push({ id: 'recipients', label: 'Recipients', icon: 'activity' });
      // Modules 4/5/6: only for hospital-linked admins, never super_admin or general admins (bias prevention)
      if (currentUser.linkedHospitalId) {
        items.push({ id: 'allocation', label: 'Allocation Engine', icon: 'cpu' });
        items.push({ id: 'matching', label: 'Matching & Governance', icon: 'shield' });
        items.push({ id: 'fairness', label: 'Fairness Lab', icon: 'scale' });
        items.push({ id: 'approvals', label: 'Approval Board', icon: 'checkCircle' });
      items.push({ id: 'organs', label: 'Organ Lifecycle', icon: 'snowflake' });
      items.push({ id: 'surgery', label: 'Surgery Schedule', icon: 'calendar' });
      items.push({ id: 'outcomes', label: 'Post-Transplant Outcomes', icon: 'activity' });
      items.push({ id: 'governance', label: 'Governance Alerts', icon: 'bell' });
      }
    }

    if (currentUser.role === 'hospital' && currentUser.status === 'approved') {
      items.push({ id: 'admin-requests', label: 'Admin Management', icon: 'inbox' });
      items.push({ id: 'donors', label: 'Donor Management', icon: 'heart' });
      items.push({ id: 'recipients', label: 'Recipients', icon: 'activity' });
      items.push({ id: 'allocation', label: 'Allocation Engine', icon: 'cpu' });
      items.push({ id: 'matching', label: 'Matching & Governance', icon: 'shield' });
      items.push({ id: 'fairness', label: 'Fairness Lab', icon: 'scale' });
      items.push({ id: 'approvals', label: 'Approval Board', icon: 'checkCircle' });
      items.push({ id: 'organs', label: 'Organ Lifecycle', icon: 'snowflake' });
      items.push({ id: 'surgery', label: 'Surgery Schedule', icon: 'calendar' });
      items.push({ id: 'outcomes', label: 'Post-Transplant Outcomes', icon: 'activity' });
      items.push({ id: 'governance', label: 'Governance Alerts', icon: 'bell' });
    }

    if (currentUser.role === 'doctor') {
      items.push({ id: 'doctor-review', label: 'Case Reviews', icon: 'clipboard' });
      // Module 7: the doctor supplies the clinical sign-off, so the board is theirs too.
      items.push({ id: 'approvals', label: 'Approval Board', icon: 'checkCircle' });
      items.push({ id: 'organs', label: 'Organ Lifecycle', icon: 'snowflake' });
      items.push({ id: 'surgery', label: 'Surgery Schedule', icon: 'calendar' });
      items.push({ id: 'outcomes', label: 'Post-Transplant Outcomes', icon: 'activity' });
    }

    if (currentUser.role === 'data_entry') {
      items.push({ id: 'data-entry', label: 'Data Entry', icon: 'edit' });
    }

    if (currentUser.role === 'auditor') {
      items.push({ id: 'audit', label: 'Audit Dashboard', icon: 'shield' });
      items.push({ id: 'approvals', label: 'Approval Board', icon: 'checkCircle' });
      items.push({ id: 'organs', label: 'Organ Lifecycle', icon: 'snowflake' });
      items.push({ id: 'surgery', label: 'Surgery Schedule', icon: 'calendar' });
      items.push({ id: 'outcomes', label: 'Post-Transplant Outcomes', icon: 'activity' });
      if (currentUser.linkedHospitalId) items.push({ id: 'governance', label: 'Governance Alerts', icon: 'bell' });
    }

    // Module 12 — what the public sees. A working page only for the roles
    // that answer for what is published; everyone else reaches it from the
    // "View public site" link under their name.
    if (PORTAL_IN_NAV.includes(currentUser.role)) {
      items.push({ id: 'portal', label: 'Public Portal', icon: 'globe' });
    }

    // Settings for all users
    items.push({ id: 'settings', label: 'Account Settings', icon: 'settings' });

    return items;
  };

  const navItems = getNavItems();
  const userInitials = initials(currentUser.name);

  const isHospitalRestricted = currentUser.role === 'hospital' &&
    (currentUser.status === 'pending' || currentUser.status === 'info_requested');

  // Keep-mounted page system: each visited page mounts ONCE then stays in the DOM (hidden when inactive),
  // so revisiting is instant — no re-fetch, scroll positions and form state preserved.
  // First visit incurs the lazy-load + data-fetch; every subsequent visit is ~0ms.
  const allowedFor = (page) => {
    if (isHospitalRestricted && page !== 'settings' && page !== 'dashboard') return false;
    switch (page) {
      case 'dashboard':         return true;
      case 'users':             return currentUser.role === 'super_admin' || currentUser.role === 'admin';
      case 'donors':            return currentUser.role === 'admin' || (currentUser.role === 'hospital' && currentUser.status === 'approved');
      case 'recipients':        return currentUser.role === 'admin' || (currentUser.role === 'hospital' && currentUser.status === 'approved');
      case 'employees':         return currentUser.role === 'super_admin' || currentUser.role === 'admin';
      case 'doctor-review':     return currentUser.role === 'doctor';
      case 'data-entry':        return currentUser.role === 'data_entry';
      case 'audit':             return currentUser.role === 'auditor';
      case 'admin-requests':    return currentUser.role === 'super_admin' || (currentUser.role === 'hospital' && currentUser.status === 'approved');
      case 'policies':          return currentUser.role === 'super_admin';
      case 'allocation':
      case 'matching':
      case 'fairness':          return (currentUser.role === 'hospital' && currentUser.status === 'approved') ||
                                       (currentUser.role === 'admin' && !!currentUser.linkedHospitalId);
      // Module 7 — hospital + linked admin act; doctor signs; super_admin/auditor observe.
      case 'approvals':         return (currentUser.role === 'hospital' && currentUser.status === 'approved') ||
                                       (currentUser.role === 'admin' && !!currentUser.linkedHospitalId) ||
                                       currentUser.role === 'doctor' ||
                                       currentUser.role === 'super_admin' ||
                                       currentUser.role === 'auditor';
      // Module 8 — same audience and scoping contract as the approval board.
      case 'organs':            return (currentUser.role === 'hospital' && currentUser.status === 'approved') ||
                                       (currentUser.role === 'admin' && !!currentUser.linkedHospitalId) ||
                                       currentUser.role === 'doctor' ||
                                       currentUser.role === 'super_admin' ||
                                       currentUser.role === 'auditor';
      // Module 9 — same audience and scoping contract as Modules 7 and 8.
      case 'surgery':           return (currentUser.role === 'hospital' && currentUser.status === 'approved') ||
                                       (currentUser.role === 'admin' && !!currentUser.linkedHospitalId) ||
                                       currentUser.role === 'doctor' ||
                                       currentUser.role === 'super_admin' ||
                                       currentUser.role === 'auditor';
      case 'outcomes':          return (currentUser.role === 'hospital' && currentUser.status === 'approved') ||
                                       (currentUser.role === 'admin' && !!currentUser.linkedHospitalId) ||
                                       currentUser.role === 'doctor' ||
                                       currentUser.role === 'super_admin' ||
                                       currentUser.role === 'auditor';
      // Module 11 — doctors excluded: these are oversight alerts for hospital
      // administration, auditors and the super admin.
      case 'governance':        return (currentUser.role === 'hospital' && currentUser.status === 'approved') ||
                                       (currentUser.role === 'admin' && !!currentUser.linkedHospitalId) ||
                                       (currentUser.role === 'auditor' && !!currentUser.linkedHospitalId) ||
                                       currentUser.role === 'super_admin';
      case 'settings':          return true;
      case 'complete-registration': return currentUser.role === 'donor' || currentUser.role === 'recipient';
      case 'complete-hospital-registration': return currentUser.role === 'hospital';
      default:                  return true;
    }
  };

  const renderPage = () => {
    // Pages built once, kept in the DOM (display: none when inactive)
    const keepMountedPages = [
      { id: 'dashboard',       el: <Dashboard user={currentUser} onNavigate={navigateTo} onUserUpdated={refreshCurrentUser} /> },
      { id: 'users',           el: <UserManagement currentUser={currentUser} onUserUpdated={refreshCurrentUser} /> },
      { id: 'donors',          el: <DonorManagement currentUser={currentUser} /> },
      { id: 'recipients',      el: <RecipientManagement currentUser={currentUser} /> },
      { id: 'employees',       el: <EmployeeManagement currentUser={currentUser} /> },
      { id: 'doctor-review',   el: <DoctorDashboard currentUser={currentUser} /> },
      { id: 'data-entry',      el: <DataEntryDashboard currentUser={currentUser} /> },
      { id: 'audit',           el: <AuditorDashboard currentUser={currentUser} /> },
      { id: 'admin-requests',  el: <AdminRequests currentUser={currentUser} /> },
      { id: 'allocation',      el: <AllocationEngine currentUser={currentUser} /> },
      { id: 'policies',        el: <AllocationPolicies /> },
      { id: 'matching',        el: <MatchingGovernance currentUser={currentUser} /> },
      { id: 'fairness',        el: <FairnessLab currentUser={currentUser} /> },
      { id: 'approvals',       el: <ApprovalBoard currentUser={currentUser} /> },
      { id: 'organs',          el: <OrganLifecycle currentUser={currentUser} /> },
      { id: 'surgery',         el: <SurgerySchedule currentUser={currentUser} /> },
      { id: 'outcomes',        el: <OutcomeAnalytics currentUser={currentUser} /> },
      { id: 'governance',      el: <GovernanceAlerts currentUser={currentUser} /> },
      { id: 'portal',          el: <PublicPortal embedded /> },
    ];

    // Settings + Wizard remount per session (have state tied to context like settingsTab / wizard mode) — render only when active
    const transientPage = (() => {
      if (currentPage === 'settings') {
        return (
          <AccountSettings
            user={currentUser}
            initialTab={settingsTab}
            onNavigate={(page, tab) => navigateTo(page, tab)}
            onUpdate={(updatedUser) => {
              setCurrentUser(updatedUser);
              localStorage.setItem('odcat_current', JSON.stringify(updatedUser));
            }}
            onAccountDeleted={handleLogout}
          />
        );
      }
      if (currentPage === 'complete-registration' && (currentUser.role === 'donor' || currentUser.role === 'recipient')) {
        return (
          <DonorRecipientWizard
            user={currentUser}
            mode={currentUser.status === 'info_requested' ? 'resubmit' : 'new'}
            onComplete={() => {
              refreshCurrentUser();
              navigateTo('dashboard');
            }}
            onCancel={() => navigateTo('dashboard')}
          />
        );
      }
      if (currentPage === 'complete-hospital-registration' && currentUser.role === 'hospital') {
        return (
          <HospitalRegistrationForm
            user={currentUser}
            onComplete={() => {
              refreshCurrentUser();
              navigateTo('dashboard');
            }}
          />
        );
      }
      return null;
    })();

    return (
      <>
        {keepMountedPages.map(p => {
          const isActive = currentPage === p.id;
          // Mount lazily on first visit; once visited, stay in DOM. Skip pages the role can't access.
          if (!visitedPages.has(p.id) && !isActive) return null;
          if (!allowedFor(p.id)) return null;
          return (
            <div key={p.id} style={{ display: isActive ? 'block' : 'none' }}>
              {p.el}
            </div>
          );
        })}
        {transientPage}
        {/* Fallback: if the active page is something not in our keep-mounted list and not transient, show Dashboard */}
        {!keepMountedPages.some(p => p.id === currentPage) && !transientPage && (
          <Dashboard user={currentUser} onNavigate={navigateTo} onUserUpdated={refreshCurrentUser} />
        )}
      </>
    );
  };

  const getPageInfo = () => {
    const pages = {
      dashboard: {
        title: 'Dashboard',
        sub: currentUser.role === 'donor'
          ? 'Your donor registration, your decision, and its history'
          : currentUser.role === 'recipient'
            ? 'Your case, your hospital, and what happens next'
            : 'Monitor system performance and key metrics',
      },
      users: { title: 'User Management', sub: 'Manage accounts, roles, and permissions' },
      employees: { title: 'Employee Management', sub: 'Manage staff accounts and roles' },
      donors: { title: 'Donor Management', sub: 'Verify donor registrations and review documents' },
      recipients: { title: 'Recipient Cases', sub: 'Manage recipient cases and clinical data' },
      'doctor-review': { title: 'Case Reviews', sub: 'Review incoming donor and recipient requests' },
      'data-entry': { title: 'Data Entry', sub: 'Add and edit donor & recipient records' },
      audit: { title: 'Audit Dashboard', sub: 'Read-only system overview and audit logs' },
      allocation: { title: 'Allocation Engine', sub: 'Explainable, version-controlled organ allocation with simulation' },
      policies:   { title: 'Allocation Policy', sub: 'The weights every hospital ranks patients with' },
      matching:   { title: 'Matching & Governance', sub: 'Compatibility rules, hospital distances, override accountability' },
      fairness:   { title: 'Fairness Lab', sub: 'Auto-running fairness analysis, sensitivity reports, bias detection' },
      surgery:    { title: 'Surgery Scheduling & Resources', sub: 'Conflict-free theatre, surgeon and ICU booking with utilization analytics' },
      outcomes:   {
        title: 'Post-Transplant Outcomes',
        sub: currentUser.role === 'super_admin'
          ? 'Network-wide outcome summaries across transplant hospitals'
          : 'Follow-up checkpoints, survival analytics, complication trends, and de-identified export',
      },
      governance: {
        title: 'Governance Alerts',
        sub: currentUser.role === 'super_admin'
          ? 'Network-wide oversight alerts; each hospital sets its own clinical limits'
          : 'Oversight alerts for your hospital, kept on record until acknowledged',
      },
      portal:     { title: 'Public Portal', sub: 'What the public sees: network totals only, small groups hidden' },
      organs:     { title: 'Organ Lifecycle & Cold Chain', sub: 'Live cold ischemia monitoring, utilization analytics, and per-organ timelines' },
      approvals:  { title: 'Approval Board', sub: 'Checklist-gated, sequential sign-off between allocation and transplant' },
      'admin-requests': currentUser?.role === 'super_admin'
        ? { title: 'Admin Requests', sub: "Approve or reject hospitals' requests for admin accounts." }
        : { title: 'Admin Management', sub: 'Request new admin accounts and manage your existing admins.' },
      settings: { title: 'Account Settings', sub: 'Update your profile and preferences' },
      'complete-registration': { title: 'Complete Registration', sub: 'Sign the consent form, submit clinical info, and upload documents' },
      'complete-hospital-registration': { title: 'Complete Hospital Registration', sub: 'Provide hospital details for super admin review' },
    };
    return pages[currentPage] || pages.dashboard;
  };

  const { title: pageTitle, sub: pageSub } = getPageInfo();

  const getRoleLabel = (role) => {
    const labels = { super_admin: 'Super Admin', admin: 'Admin', hospital: 'Hospital', donor: 'Donor', recipient: 'Recipient', doctor: 'Doctor', data_entry: 'Data Entry', auditor: 'Auditor' };
    return labels[role] || role;
  };

  return (
    <>
      <div id="toast-container" className="toast-container"></div>
      <div className="app-shell">
        {/* Sidebar */}
        <aside id="sidebar" className={sidebarCollapsed ? 'collapsed' : ''}>
          <div className="sidebar-header">
            <div className="sidebar-logo">
              <div className="sidebar-logo-icon">
                <svg viewBox="0 0 24 24" strokeWidth="2">
                  <path d="M22 12h-4l-3 9L9 3l-3 9H2"/>
                </svg>
              </div>
              <div className="sidebar-logo-text">
                <h1>Organ Donation Campaign Analysis Tool</h1>
                <p>Healthcare System</p>
              </div>
            </div>
            <button className="sidebar-toggle-btn" onClick={() => setSidebarCollapsed(!sidebarCollapsed)} title={sidebarCollapsed ? 'Expand' : 'Collapse'}>
              <svg viewBox="0 0 24 24" width="14" height="14" stroke="currentColor" fill="none" strokeWidth="2.5">
                {sidebarCollapsed ? <path d="M9 18l6-6-6-6"/> : <path d="M15 18l-6-6 6-6"/>}
              </svg>
            </button>
          </div>

          {/* Status badge for hospital */}
          {currentUser.role === 'hospital' && !sidebarCollapsed && (
            <div style={{ margin: '0 12px 0', padding: '8px 12px', background: isHospitalRestricted ? 'var(--warning-light)' : 'var(--accent-light)', borderRadius: 'var(--radius)', fontSize: '11px', fontWeight: '600', color: isHospitalRestricted ? 'var(--warning)' : 'var(--accent)', display: 'flex', alignItems: 'center', gap: '6px' }}>
              {isHospitalRestricted ? '⏳ Pending Approval' : '✓ Approved Hospital'}
            </div>
          )}

          <nav className="sidebar-nav">
            <div className="nav-section-label">Navigation</div>
            {navItems.map(item => {
              const isDisabled = isHospitalRestricted && item.id !== 'dashboard' && item.id !== 'settings';
              return (
                <a
                  key={item.id}
                  className={`nav-item ${currentPage === item.id ? 'active' : ''} ${isDisabled ? 'nav-item-disabled' : ''}`}
                  onClick={(e) => { e.preventDefault(); !isDisabled && navigateTo(item.id); }}
                  href="#"
                  title={isDisabled ? 'Available after approval' : item.label}
                  style={{ opacity: isDisabled ? 0.4 : 1, cursor: isDisabled ? 'not-allowed' : 'pointer' }}
                >
                  <svg className="nav-icon" viewBox="0 0 24 24" strokeWidth="1.8">
                    {getNavIcon(item.icon)}
                  </svg>
                  <span className="nav-text">{item.label}</span>
                  {item.id === 'settings' && unreadCount > 0 && (
                    <span style={{ marginLeft: 'auto', background: 'var(--danger)', color: '#fff', borderRadius: '999px', fontSize: '10px', padding: '1px 6px', minWidth: '18px', textAlign: 'center' }}>
                      {unreadCount}
                    </span>
                  )}
                </a>
              );
            })}
          </nav>

          <div className="sidebar-footer">
            <div className="user-info">
              <div className="user-avatar">{userInitials}</div>
              <div className="user-details">
                <div className="user-name">{currentUser.name}</div>
                <div className="user-role">{getRoleLabel(currentUser.role)}</div>
                {(currentUser.linkedHospitalName || (currentUser.role === 'hospital' && currentUser.hospitalName)) && (
                  <div className="user-role" style={{ color: 'var(--primary)', marginTop: '2px' }}>
                    🏥 {currentUser.linkedHospitalName || currentUser.hospitalName}
                  </div>
                )}
                {!PORTAL_IN_NAV.includes(currentUser.role) && (
                  <a href="#portal" className="user-role public-site-link"
                    onClick={(e) => { e.preventDefault(); navigateTo('portal'); }}
                    style={{ display: 'inline-block', marginTop: '4px', color: 'var(--primary)', fontWeight: 600, textDecoration: 'none', textTransform: 'none' }}>
                    View public site ›
                  </a>
                )}
              </div>
              <button className="logout-btn" onClick={handleLogout} title="Sign Out">
                <svg viewBox="0 0 24 24" width="16" height="16" stroke="currentColor" fill="none" strokeWidth="2">
                  <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                  <polyline points="16 17 21 12 16 7"/>
                  <line x1="21" y1="12" x2="9" y2="12"/>
                </svg>
              </button>
            </div>
          </div>
        </aside>

        {!sidebarCollapsed && <div className="sidebar-backdrop" onClick={() => setSidebarCollapsed(true)} aria-hidden="true" />}

        {/* Main Content */}
        <div className="main-wrap">
          <header id="topbar">
            <button className="hamburger-btn" onClick={() => setSidebarCollapsed(false)} aria-label="Open menu">
              <svg viewBox="0 0 24 24" width="18" height="18" stroke="currentColor" fill="none" strokeWidth="2" strokeLinecap="round">
                <line x1="4" y1="6" x2="20" y2="6"/><line x1="4" y1="12" x2="20" y2="12"/><line x1="4" y1="18" x2="20" y2="18"/>
              </svg>
            </button>
            <div className="topbar-breadcrumb">
              <div style={{ display: 'flex', alignItems: 'center', gap: '12px', flexWrap: 'wrap' }}>
                <h2 style={{ marginBottom: 0 }}>{pageTitle}</h2>
                {(currentUser.linkedHospitalName || (currentUser.role === 'hospital' && currentUser.hospitalName)) && (
                  <span className="topbar-hospital" style={{
                    display: 'inline-flex',
                    alignItems: 'center',
                    gap: '6px',
                    padding: '4px 10px',
                    background: 'var(--primary-light)',
                    border: '1px solid rgba(26,92,158,.2)',
                    borderRadius: '20px',
                    fontSize: '12px',
                    fontWeight: '600',
                    color: 'var(--primary)',
                    whiteSpace: 'nowrap',
                  }}>
                    🏥 {currentUser.linkedHospitalName || currentUser.hospitalName}
                  </span>
                )}
              </div>
              <p style={{ marginTop: '2px' }}>{pageSub}</p>
            </div>
            <div className="topbar-actions">
              {/* Notification Bell */}
              <button className="topbar-badge-btn" onClick={() => navigateTo('settings', 'activity')}
                title="Notifications" style={{ position: 'relative' }}>
                <svg viewBox="0 0 24 24" width="18" height="18" stroke="currentColor" fill="none" strokeWidth="2">
                  <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/>
                  <path d="M13.73 21a2 2 0 0 1-3.46 0"/>
                </svg>
                {unreadCount > 0 && (
                  <div className="badge-dot" style={{ background: 'var(--danger)', width: '16px', height: '16px', display: 'flex', alignItems: 'center', justifyContent: 'center', fontSize: '9px', color: '#fff', fontWeight: '700', top: '4px', right: '4px' }}>
                    {unreadCount > 9 ? '9+' : unreadCount}
                  </div>
                )}
              </button>

              <div className="user-chip" onClick={() => navigateTo('settings')} style={{ cursor: 'pointer' }} title="Account Settings">
                <div className="user-chip-avatar" style={{ background: currentUser.role === 'super_admin' ? 'var(--danger)' : currentUser.role === 'admin' ? 'var(--warning)' : currentUser.role === 'hospital' ? '#7c5cbf' : currentUser.role === 'doctor' ? '#0891b2' : currentUser.role === 'auditor' ? '#a16207' : currentUser.role === 'data_entry' ? '#7c3aed' : 'var(--primary)' }}>
                  {userInitials}
                </div>
                <div className="user-chip-text">
                  <div className="user-chip-name">{currentUser.name.split(' ')[0]}</div>
                  <div style={{ fontSize: '10px', color: 'var(--text3)' }}>{getRoleLabel(currentUser.role)}</div>
                  {(currentUser.linkedHospitalName || (currentUser.role === 'hospital' && currentUser.hospitalName)) && (
                    <div style={{ fontSize: '10px', color: 'var(--primary)', fontWeight: '600' }}>
                      🏥 {currentUser.linkedHospitalName || currentUser.hospitalName}
                    </div>
                  )}
                </div>
              </div>
            </div>
          </header>

          {/* Hospital restricted access banner */}
          {isHospitalRestricted && (
            <div style={{ background: 'var(--warning-light)', borderBottom: '1px solid var(--warning)', padding: '10px 24px', display: 'flex', flexWrap: 'wrap', alignItems: 'center', gap: '10px', fontSize: '13px', color: 'var(--warning)' }}>
              <span>⏳</span>
              <span style={{ fontWeight: '600' }}>
                {currentUser.status === 'info_requested' ? 'Action Required:' : 'Pending Approval:'}
              </span>
              <span style={{ color: 'var(--text1)' }}>
                {currentUser.status === 'info_requested'
                  ? 'Admin has requested additional documents. Please upload them in Account Settings.'
                  : 'Your hospital registration is under review. Full access will be granted after approval.'}
              </span>
              <button className="btn btn-sm" style={{ marginLeft: 'auto', background: 'var(--warning)', color: '#fff', border: 'none', padding: '4px 12px', flexShrink: 0 }}
                onClick={() => navigateTo('settings')}>
                {currentUser.status === 'info_requested' ? 'Upload Documents' : 'View Status'}
              </button>
            </div>
          )}

          <div className="content-area">
            <ErrorBoundary resetKey={currentPage + ':' + (settingsTab || '')}>
              <Suspense fallback={<PageLoader />}>
                {renderPage()}
              </Suspense>
            </ErrorBoundary>
          </div>
        </div>
      </div>
    </>
  );
}

const getNavIcon = (iconName) => {
  const icons = {
    layout: <><polyline points="3 9 12 2 21 9"/><path d="M3 9v13h6V15h6v7h6V9"/></>,
    users: <><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></>,
    heart: <path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/>,
    activity: <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>,
    briefcase: <><rect x="2" y="7" width="20" height="14" rx="2" ry="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></>,
    clipboard: <><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/><path d="M9 14l2 2 4-4"/></>,
    edit: <><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></>,
    shield: <><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></>,
    cpu: <><rect x="4" y="4" width="16" height="16" rx="2" ry="2"/><rect x="9" y="9" width="6" height="6"/><line x1="9" y1="1" x2="9" y2="4"/><line x1="15" y1="1" x2="15" y2="4"/><line x1="9" y1="20" x2="9" y2="23"/><line x1="15" y1="20" x2="15" y2="23"/><line x1="20" y1="9" x2="23" y2="9"/><line x1="20" y1="14" x2="23" y2="14"/><line x1="1" y1="9" x2="4" y2="9"/><line x1="1" y1="14" x2="4" y2="14"/></>,
    inbox: <><polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/></>,
    scale: <><path d="M12 3v18"/><path d="M5 8h14"/><path d="M5 8 2 14h6L5 8z"/><path d="M19 8l-3 6h6l-3-6z"/><path d="M5 21h14"/></>,
    calendar: <><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></>,
    snowflake: <><line x1="12" y1="2" x2="12" y2="22"/><line x1="3" y1="7" x2="21" y2="17"/><line x1="21" y1="7" x2="3" y2="17"/><polyline points="9 4 12 7 15 4"/><polyline points="9 20 12 17 15 20"/></>,
    bell: <><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></>,
    globe: <><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></>,
    checkCircle: <><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></>,
    settings: <><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></>,
  };
  return icons[iconName] || null;
};

// Tiny path router: the email verification link lands on /verify-email; that
// page must work without mounting the rest of the SPA's session machinery.
const Root = () => {
  if (typeof window !== 'undefined' && window.location.pathname === '/verify-email') {
    return (
      <Suspense fallback={<PageLoader />}>
        <VerifyEmail />
      </Suspense>
    );
  }
  return <App />;
};

export default Root;
