# ODCAT — Organ Donation Campaign Analysis Tool

> **Fair, explainable and accountable organ allocation, from registration to follow-up.**

**🔗 Live demo: [odcat.vercel.app](https://odcat.vercel.app)** &nbsp;·&nbsp; API: [odcat-api.vercel.app](https://odcat-api.vercel.app/api/health)

ODCAT is a full-stack web platform for a network of transplant hospitals. Donors and recipients register and are verified by their hospital. An explainable engine matches organs to patients under a versioned policy, and every match is checked for bias. A hospital approval board signs off each case, and organs are tracked through the cold chain to surgery. Outcomes are followed for a year after the transplant, and governance alerts watch the whole network. A public portal shows the figures to everyone.

It is built with **React + Vite** on the front end and **Laravel 11 + MySQL** on the back end, and it runs for free on **Vercel** with a **TiDB Cloud** database.

> **Final Year Project.** ODCAT was built as a BS Software Engineering final year project. All patients, hospitals and staff on the live site are demo or dataset records, not real people. It is not a medical device and makes no clinical decisions.

---

## Screenshots

![Public portal: network figures, transplants per quarter and transplants by organ](docs/screenshots/public-portal.jpg)

<table>
  <tr>
    <td width="50%">
      <img src="docs/screenshots/allocation-engine.jpg" alt="Allocation engine recommending matches, each score broken down by urgency, waiting time, survival, age and distance" />
      <p align="center"><b>Explainable allocation engine</b></p>
    </td>
    <td width="50%">
      <img src="docs/screenshots/fairness-lab.jpg" alt="Fairness lab flagging runs whose top candidates deviate from the pool by age, gender or urgency" />
      <p align="center"><b>Fairness &amp; sensitivity lab</b></p>
    </td>
  </tr>
  <tr>
    <td width="50%">
      <img src="docs/screenshots/approval-board.jpg" alt="Hospital approval board listing open cases by stage: verification, offer pending, doctor review and final sign-off" />
      <p align="center"><b>Hospital approval board</b></p>
    </td>
    <td width="50%">
      <img src="docs/screenshots/organ-lifecycle.jpg" alt="Organ registry with cold-chain bars and an alert for an organ past its cold ischemia limit" />
      <p align="center"><b>Organ lifecycle &amp; cold chain</b></p>
    </td>
  </tr>
  <tr>
    <td width="50%">
      <img src="docs/screenshots/surgery-schedule.jpg" alt="Monthly calendar of theatre bookings" />
      <p align="center"><b>Surgery scheduling</b></p>
    </td>
    <td width="50%">
      <img src="docs/screenshots/outcomes.jpg" alt="Follow-up clinic with 30-day, 6-month and 1-year checkpoints per transplant" />
      <p align="center"><b>Post-transplant outcomes</b></p>
    </td>
  </tr>
  <tr>
    <td width="50%">
      <img src="docs/screenshots/governance-alerts.jpg" alt="Governance alerts: a hospital's 1-year survival below the network baseline, and approvals waiting too long" />
      <p align="center"><b>Governance alerts</b></p>
    </td>
    <td width="50%">
      <img src="docs/screenshots/super-admin-dashboard.jpg" alt="Super admin dashboard with user totals, performance trends and organ distribution" />
      <p align="center"><b>Super admin dashboard</b></p>
    </td>
  </tr>
  <tr>
    <td width="50%">
      <img src="docs/screenshots/donor-my-case.jpg" alt="Donor's own dashboard: registration progress, their decision and their hospital" />
      <p align="center"><b>Donor self-service</b></p>
    </td>
    <td width="50%" align="center">
      <img src="docs/screenshots/mobile.jpg" alt="Donor dashboard on a phone" width="45%" />
      <p align="center"><b>Works on mobile</b></p>
    </td>
  </tr>
</table>

---

## Try it

Open **[odcat.vercel.app](https://odcat.vercel.app)**, click **Sign in**, and use any of these demo accounts:

| Role | Email | Password | What to look at |
| --- | --- | --- | --- |
| Super Admin | `admin@odcat.com` | `Admin@123` | Hospital registrations, allocation policy, network dashboard, governance alerts |
| Hospital | `cmh@odcat.com` | `Hospital@123` | Allocation engine, fairness lab, approval board, organs, surgery, outcomes |
| Hospital Admin | `dr.ali@odcat.com` | `Admin@123` | CMH's patients, staff and employees |
| Doctor | `drsanamalik.h3.0@odcat.test` | `Staff@123` | Case reviews and clinical sign-off |
| Auditor | `farhanqureshi.h3.3@odcat.test` | `Staff@123` | Audit dashboard and logs |
| Donor | `ahmed.khan@odcat.com` | `Donor@123` | Own registration, decision and history |
| Recipient | `nadia.qureshi@odcat.com` | `Recipient@123` | Waiting-list status, readiness, updates to the hospital |

The public portal needs no account.

---

## Features

| Area | What it does |
| --- | --- |
| **Accounts & roles** | Eight roles (super admin, admin, hospital, doctor, data entry, auditor, donor, recipient), each with its own dashboard and permissions. Email verification, two-factor sign-in by email code, password reset by code, optional Google sign-in, and a 30-day window to restore a deleted account |
| **Hospital onboarding** | Hospitals register with their licence documents; the super admin reviews and approves them. Hospital admins are added through an admin-request flow |
| **Donor & recipient registration** | A step-by-step wizard with clinical details, document upload and a consent declaration. The chosen hospital verifies the case, can ask for more information, and approves or rejects it |
| **Allocation engine** | Matches donors to recipients under a **versioned policy** with weights for urgency, waiting time, expected survival, age and distance. Every score is broken down so you can see *why* a patient ranked first. Only the super admin can change the policy, because every hospital ranks with it. Auto-match, manual runs, policy versions, simulations and a full run history. Overrides need a written reason |
| **Matching & governance** | ABO blood-group compatibility matrix, hospital locations and distances (Haversine), and an override log with trends by organ and by user |
| **Fairness lab** | Compares each run's top candidates with the whole pool by age, gender and urgency, and flags runs whose gap is above a threshold. Sensitivity analysis against simulations, and a printable report |
| **Hospital approval board** | Checklist-gated, sequential sign-off between allocation and transplant: verification → offer → doctor review → final sign-off, with timers and per-hospital performance |
| **Organ lifecycle & cold chain** | Register organs, track each one from available to transplanted, and watch cold ischemia time live, with alerts when an organ passes its limit. Utilisation analytics and a timeline per organ |
| **Surgery scheduling** | Theatres, ICU beds and surgeons as bookable resources, conflict-free booking, a monthly calendar and utilisation figures |
| **Post-transplant outcomes** | Follow-up checkpoints at 30 days, 6 months and 1 year, appointment scheduling, survival dashboards, risk trends and a **de-identified** CSV export |
| **Governance alerts** | Network-wide oversight: survival below the network baseline, approvals waiting too long, unusual override rates and more. Each hospital sets its own clinical limits, with a reason recorded for every change |
| **Public portal** | Network figures for everyone: waiting list, transplants per quarter and by organ, 1-year survival and a fairness summary. Groups smaller than 10 people are hidden, and every chart has a table view and a CSV download |
| **Patient self-service** | Donors can change or withdraw their decision and add next of kin. Recipients confirm their readiness and report changes (in hospital, unwell, away) to their hospital |
| **Audit & activity** | Every important action is logged; auditors get a read-only audit dashboard with security alerts such as sign-ins from a new address |
| **Dataset** | Ships with a one-command import of 4,400 dataset patients and a one-command undo (`php artisan dataset:import` / `dataset:remove`) |

---

## Tech stack

**Front end**
- **React 18** with function components and hooks
- **Vite 5** for the dev server and production build
- **Chart.js 4** (`react-chartjs-2`) for charts
- **libphonenumber-js** for phone validation

**Back end**
- **Laravel 11** (PHP 8.2+) REST API with **Sanctum** token auth
- **Spatie Laravel Permission** for roles and permissions
- **MySQL / MariaDB** locally; **TiDB Cloud** (MySQL-compatible) in production
- Scheduled jobs for cold-chain checks, stalled offers, governance evaluation and feed clean-up
- **PHPUnit** test suite (270+ tests)

**Hosting (all free, no card needed)**
- Front end on **Vercel**
- API on **Vercel** with the community PHP runtime
- Database on **TiDB Cloud Starter**
- Uploaded documents are stored in the database, so they survive redeploys
- A free external cron service calls `/api/cron/run` to run the scheduled jobs

---

## Getting started (local)

**You need:** PHP 8.2+, Composer, Node.js 18+, and MySQL or MariaDB (XAMPP works).

```bash
# 1. Clone
git clone https://github.com/ehtishameti09-ui/Organ-Donation-Campaign-Analysis-Tool.git odcat
cd odcat

# 2. Back end
cd backend
composer install
cp .env.example .env
php artisan key:generate
# set DB_DATABASE / DB_USERNAME / DB_PASSWORD in backend/.env, then create the database:
#   CREATE DATABASE odcat_backend CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
php artisan migrate --seed
php artisan serve --port=8000        # API at http://localhost:8000

# 3. Front end (new terminal, project root)
npm install
npm run dev                          # app at http://localhost:3000
```

Optional:

```bash
php artisan dataset:import           # load the ODCAT dataset (4,400 patients)
php artisan dataset:remove           # remove it again
composer run test                    # run the back-end test suite
npm run build                        # production build of the front end
```

More detail: [TEAMMATE_SETUP.md](TEAMMATE_SETUP.md) (local setup and troubleshooting) and [DEPLOYMENT.md](DEPLOYMENT.md) (how the live site is deployed).

---

## Project structure

```
odcat/
├── index.html, vite.config.js   # Vite app shell (dev server on port 3000)
├── vercel.json                  # Front-end hosting: SPA fallback and security headers
├── docs/screenshots/            # Images used in this README
├── src/
│   ├── App.jsx                  # Layout, sidebar and role-based navigation
│   ├── components/              # One component per screen (AllocationEngine, FairnessLab, ApprovalBoard, …)
│   └── utils/                   # API client, auth helpers, CSV and PDF report helpers
└── backend/                     # Laravel 11 API
    ├── api/index.php            # Vercel entry point
    ├── app/Http/Controllers/    # One controller per area (Allocation, CaseApproval, Organ, Surgery, Outcome, Governance, PublicPortal, …)
    ├── app/Console/Commands/    # Scheduled jobs and dataset import/remove
    ├── database/                # Migrations and seeders (demo data and dataset)
    ├── routes/api.php           # All API routes and their middleware
    └── tests/                   # PHPUnit feature and unit tests
```

---

## Security

- **Access control:** every route checks the role, and hospital data is scoped so staff only see their own hospital's patients.
- **Passwords:** hashed with Argon2id, with a strong-password rule. Sign-in tokens expire after 8 hours and are revoked on logout or password reset.
- **Rate limits:** on sign-in, two-factor codes, registration, password reset, account restore, appeals and the public reports.
- **Matching:** the server ranks patients itself, records every override with a reason, and never promises an organ or a patient twice.
- **Safe output:** CSV exports are protected against spreadsheet formula injection, and user text is escaped in reports and notifications.
- **Headers:** a Content-Security-Policy on the front end; nosniff, frame-deny and no-referrer on the API. Server errors never reveal internal details.
- **Database:** the live API uses a database account that can read and write data but cannot change or drop tables.

---

## Credits

- Built by **Ehtisham Ul Haq** and team as a BS Software Engineering final year project.
- Charts: [Chart.js](https://www.chartjs.org/). Fonts: [Google Fonts](https://fonts.google.com).
- Hosting: [Vercel](https://vercel.com) and [TiDB Cloud](https://tidbcloud.com).
