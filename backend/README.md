# ODCAT API — Laravel back end

This is the REST API behind **[ODCAT](../README.md)**, the Organ Donation Campaign Analysis Tool. It handles accounts and roles, donor and recipient cases, the allocation engine and fairness checks, the approval board, organs, surgery, outcomes, governance alerts and the public portal.

**Live API:** [odcat-api.vercel.app/api/health](https://odcat-api.vercel.app/api/health) &nbsp;·&nbsp; **Front end:** [odcat.vercel.app](https://odcat.vercel.app)

- **Laravel 11** on PHP 8.2+
- **Sanctum** bearer tokens; **Spatie Laravel Permission** for roles
- **MySQL / MariaDB** locally, **TiDB Cloud** (MySQL-compatible) in production
- **PHPUnit**: 270+ feature and unit tests

---

## Getting started

**You need:** PHP 8.2+ (with `pdo_mysql`), Composer, and MySQL or MariaDB (XAMPP works).

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
```

Set your database in `backend/.env`:

```env
DB_DATABASE=odcat_backend
DB_USERNAME=root
DB_PASSWORD=
```

Create the database, then migrate and seed:

```sql
CREATE DATABASE odcat_backend CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

```bash
php artisan migrate --seed
php artisan serve --port=8000      # API at http://localhost:8000/api
```

The React front end (project root, `npm run dev`) expects the API at `http://localhost:8000` and runs on `http://localhost:3000`. Keep `FRONTEND_URL=http://localhost:3000` in `.env` for CORS.

### Demo data

`php artisan migrate --seed` creates the roles and permissions, blood-group compatibility, allocation policies, the demo hospitals and the demo accounts listed in the [main README](../README.md#try-it).

More demo data, and the dataset:

| Command | What it does |
| --- | --- |
| `php artisan db:seed --class=DemoDataSeeder` | Hospital staff (doctors, data entry, auditors), documents and cases |
| `php artisan db:seed --class=OutcomeDemoSeeder` | Transplants with follow-up history for the outcome dashboards |
| `php artisan demo:refresh-dates` | Moves demo dates forward so the data looks current (`--dry-run` to preview) |
| `php artisan dataset:import` | Loads the ODCAT dataset (4,400 donors and recipients) |
| `php artisan dataset:remove` | Removes everything the dataset import added, and nothing else |

### Email

With `MAIL_MAILER=log`, verification and two-factor codes are written to the log in `storage/logs/`, so no mail account is needed locally. To send real email, fill in the `MAIL_*` SMTP settings (a Gmail app password works).

---

## Running the tests

```bash
composer run test                              # whole suite (about 10 minutes)
composer run test -- --filter=OutcomeTest      # one class
```

Tests run against a separate database, `odcat_backend_test`, set in `phpunit.xml`. Create it once:

```sql
CREATE DATABASE odcat_backend_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

The `test` script clears the config cache before the run and restores it afterwards, so `phpunit.xml` is always honoured.

---

## Roles

| Role | Scope |
| --- | --- |
| `super_admin` | The whole network: approves hospitals, creates admins, sets the network security rule |
| `admin` | Linked to one hospital, or network-wide when not linked |
| `hospital` | Its own patients, staff, organs, theatres and clinical limits |
| `doctor` | Clinical review and sign-off at its hospital |
| `data_entry` | Case data entry at its hospital |
| `auditor` | Read-only audit logs and security alerts |
| `donor`, `recipient` | Their own case only |

Every controller scopes data by role. Hospital staff only see the people tied to their hospital, and patients only see themselves. The `role:` route middleware guards the admin and hospital-only routes.

---

## API overview

All routes are under `/api`. Signed-in routes need an `Authorization: Bearer <token>` header from `POST /api/login`, and most also need a verified email.

| Area | Main routes | Controller |
| --- | --- | --- |
| Sign-in & accounts | `/register`, `/login`, `/logout`, `/me`, `/password-reset/*`, `/2fa/email/*`, `/auth/email/*`, `/oauth/google/*` | `Auth\*` |
| Users & hospitals | `/users`, `/hospitals`, `/admin-requests` | `UserController`, `HospitalController`, `AdminRequestController` |
| Donors & recipients | `/donors`, `/recipients`, `/documents` | `DonorController`, `RecipientController`, `DocumentController` |
| Patient self-service | `/me/case-timeline`, `/me/donor/*`, `/me/recipient/*`, `/patient-reports` | `MyCaseController`, `PatientReportController` |
| Allocation & fairness | `/allocation/policies`, `/allocation/run`, `/allocation/simulate`, `/allocation/runs`, `/allocation/decisions`, `/allocation/runs/{id}/fairness` | `AllocationController` |
| Approval board | `/approvals`, `/approvals/{id}/checklist`, `/approvals/{id}/doctor-approve`, `/approvals/{id}/admin-confirm` | `CaseApprovalController` |
| Organs & cold chain | `/organs`, `/organs/{id}/status`, `/organs/{id}/events` | `OrganController` |
| Surgery | `/surgery/resources`, `/surgery/bookings`, `/surgery/calendar`, `/surgery/utilization` | `SurgeryController` |
| Outcomes | `/outcomes/transplants`, `/outcomes/dashboard`, `/outcomes/risk-trends`, `/outcomes/export.csv` | `OutcomeController` |
| Governance | `/governance/dashboard`, `/governance/alerts`, `/governance/settings` | `GovernanceController` |
| Appeals, notifications, audit | `/appeals`, `/case-appeals`, `/notifications`, `/activities`, `/audit-logs`, `/security/alerts` | `AppealController`, `NotificationController`, `ActivityController` |
| Dashboards | `/dashboard/metrics`, `/dashboard/chart-data`, `/dashboard/summary` | `DashboardController` |
| Public (no sign-in) | `/public/overview`, `/stats/public`, `/public/reports/*.csv`, `/health` | `PublicPortalController` |
| Scheduler | `/cron/run` (needs `CRON_SECRET`) | `CronController` |

The full list, with middleware, is in [`routes/api.php`](routes/api.php), or run `php artisan route:list --path=api`.

---

## Scheduled jobs

Defined in [`routes/console.php`](routes/console.php):

| Command | When | What it does |
| --- | --- | --- |
| `organs:check-cold-chain` | every 5 min | Warns when an organ nears or passes its cold ischemia limit |
| `offers:check-stalled` | every 5 min | Flags organ offers nobody has answered in time |
| `matches:check-replies` | every 5 min | Tells a hospital to phone a matched patient who has not replied within 30 minutes |
| `governance:evaluate` | every 5 min | Recomputes the governance alerts for every hospital |
| `activity:purge-daily` | daily 00:05 | Archives and clears the previous days' activity feed (the audit trail is kept) |
| `sanctum:prune-expired` | daily 03:30 | Deletes expired sign-in tokens |

**Locally:** run `php artisan schedule:work`.

**On Vercel:** there is no long-running process, so an external cron service calls `GET /api/cron/run?key=<CRON_SECRET>` every 5 minutes, and that runs whatever is due.

---

## Configuration

`.env.example` documents every setting. The ODCAT-specific ones:

| Variable | Purpose |
| --- | --- |
| `FRONTEND_URL` | Front-end address, used for CORS and links in emails |
| `HASH_DRIVER` | `argon2id` by default |
| `SANCTUM_EXPIRATION` | Sign-in token lifetime in minutes (default 480 = 8 hours) |
| `MAIL_*` | SMTP for verification, two-factor and notification emails |
| `MAIL_SKIP_DOMAINS` | Never email these domains (the demo data uses made-up ones) |
| `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI` | Optional Google sign-in |
| `DOCUMENTS_DISK`, `DOCUMENT_MAX_KB` | Where uploads are stored (`database` on Vercel) and their size cap |
| `TRUSTED_PROXIES` | Take the visitor's IP from the proxy, so per-IP limits work behind Vercel |
| `CRON_SECRET` | Key for `/api/cron/run`; the endpoint is off when unset |
| `MYSQL_ATTR_SSL_CA` | CA bundle for databases that require TLS (TiDB Cloud) |

---

## Deployment

The live API runs on **Vercel** with the community PHP runtime and uses a **TiDB Cloud** database:
- [`api/index.php`](api/index.php) is the entry point.
- [`vercel.json`](vercel.json) holds the runtime settings.
- Storage and caches go to `/tmp`.
- Uploaded documents are stored in the database, so they survive redeploys.

Every push to `main` redeploys. Migrations are run by hand against TiDB.

A [`Dockerfile`](Dockerfile) is also included for hosts that run containers, such as Render.

The full guide, including the database, email, cron and Google sign-in, is in [DEPLOYMENT.md](../DEPLOYMENT.md).

---

## Security

- Passwords are hashed with Argon2id and must pass a strong-password rule. Tokens expire after 8 hours and are revoked on logout and password reset.
- Rate limits cover sign-in, two-factor codes, registration, password reset, account restore, appeals, patient reports and the public reports.
- Server errors return a generic message, and the details go to the log only.
- Every response carries `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy` and a deny-all `Content-Security-Policy`.
- CSV exports are protected against spreadsheet formula injection.
- Every important action is recorded in the audit log.

---

## Project structure

```
backend/
├── api/index.php              # Vercel entry point
├── app/
│   ├── Console/Commands/      # Scheduled jobs, dataset import/remove, deploy:prepare
│   ├── Http/Controllers/      # One controller per area (see the API overview)
│   ├── Http/Middleware/       # Role checks, email verification, bans, audit, security headers
│   ├── Models/                # Eloquent models: users, profiles, organs, allocation runs, approvals, …
│   ├── Rules/                 # Validation rules (strong password, names, phone numbers, …)
│   ├── Services/              # Allocation, cold chain, surgery, outcomes, governance and public statistics
│   └── Support/               # CSV helper, database file storage, mail filter
├── bootstrap/app.php          # Middleware, rate limits and the JSON error handler
├── config/                    # Laravel config, plus governance_alerts.php and the documents disk
├── database/
│   ├── migrations/            # Database schema
│   └── seeders/               # Roles, policies, demo hospitals and accounts, demo data, dataset
├── routes/
│   ├── api.php                # Every API route
│   └── console.php            # The schedule
└── tests/                     # PHPUnit feature and unit tests
```
