# Organ Donation Campaign Analysis Tool - Complete Setup Guide

A Laravel backend with a React frontend for organ donation case management, allocation, hospital coordination and oversight.

> **Shorter guides:** [README.md](README.md) (overview, live demo and demo accounts), [TEAMMATE_SETUP.md](TEAMMATE_SETUP.md) (quick local setup) and [backend/README.md](backend/README.md) (API reference). The live site's hosting is in [DEPLOYMENT.md](DEPLOYMENT.md). This file is the long version, including the Apache, backup and test-safety notes further down.

## System Overview

**Backend**: Laravel 11 API (PHP, MySQL, Sanctum authentication)
**Frontend**: React (Vite)
**Database**: MySQL via XAMPP
**Authentication**: Sanctum SPA + Email verification + Google OAuth 2.0
**Authorization**: RBAC (Role-Based Access Control) with 8 roles and 27 granular permissions

### Key Features

- ✅ Email verified registration with mandatory verification
- ✅ Argon2id password hashing (military-grade security)
- ✅ Rate limiting on sign-in, 2FA codes, registration, password reset, account restore, appeals and public reports
- ✅ Role-based dashboards: Super Admin, Admin, Hospital, Doctor, Data Entry, Auditor, Donor, Recipient
- ✅ Hospital approval workflow with document verification
- ✅ Donor/Recipient case submission and hospital review process
- ✅ Multi-admin appeal system with conflict-of-interest enforcement
- ✅ Soft-delete with 30-day recovery window
- ✅ Comprehensive audit logging and activity tracking
- ✅ 150+ REST API endpoints with full role and hospital scoping
- ✅ Explainable allocation engine, fairness lab, approval board, cold chain, surgery scheduling, outcomes, governance alerts and a public portal

---

## Prerequisites

### Required Software

- **XAMPP** (Apache + MySQL + PHP 8.2+)
  - Download: https://www.apachefriends.org/
  - Ensure MySQL is running on port 3306
  - Ensure Apache is running on port 80

- **Node.js & npm** (v18+)
  - Download: https://nodejs.org/
  - Verify: `node --version` and `npm --version`

- **Git** (optional, for version control)
  - Download: https://git-scm.com/

### Port Requirements

- Backend API: `8000` (Laravel)
- Frontend: `3000` (Vite dev server)
- MySQL: `3306`
- Apache: `80`

---

## Step-by-Step Setup

### Step 1: Start XAMPP and Create Database

1. **Open XAMPP Control Panel** and start:
   - Apache
   - MySQL

2. **Create database** via phpMyAdmin:
   ```
   URL: http://localhost/phpmyadmin
   Create new database: odcat_backend
   Charset: utf8mb4
   ```

### Step 2: Backend Setup

#### 2.1 Navigate to backend directory

```bash
cd backend
```

#### 2.2 Install dependencies

```bash
composer install
```

#### 2.3 Configure environment

Copy `.env.example` to `.env`:
```bash
cp .env.example .env
```

Edit `.env` file with these critical settings:

```ini
APP_NAME="ODCAT"
APP_ENV=local
APP_DEBUG=true
APP_KEY=base64:xxxxx  # Will be generated in next step

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=odcat_backend
DB_USERNAME=root
DB_PASSWORD=  # Leave empty for default XAMPP setup

HASH_DRIVER=argon2id
HASH_ARGON_MEMORY=65536
HASH_ARGON_THREADS=2
HASH_ARGON_TIME=4

FRONTEND_URL=http://localhost:3000
SESSION_DOMAIN=localhost

MAIL_DRIVER=log  # Emails appear in storage/logs/laravel.log during development

SANCTUM_STATEFUL_DOMAINS=localhost:3000,127.0.0.1:3000
```

#### 2.4 Generate app key

```bash
php artisan key:generate
```

#### 2.5 Run database migrations

```bash
php artisan migrate:fresh
```

This creates all tables: users, hospitals, donors, recipients, documents, appeals, activities, notifications, etc.

#### 2.6 Seed demo data

```bash
php artisan db:seed
```

This creates:
- **8 roles** with granular permissions
- **3 demo accounts**:
  - `admin@odcat.com` / `Admin@123` (Super Admin)
  - `dr.ali@odcat.com` / `Admin@123` (Admin)
  - `cmh@odcat.com` / `Admin@123` (Hospital)

#### 2.7 Clear caches

```bash
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan cache:clear
```

### Step 3: Frontend Setup

#### 3.1 Navigate to frontend directory

```bash
cd <project folder>
```

#### 3.2 Install dependencies

```bash
npm install
```

#### 3.3 Note: API Integration

The frontend's `src/utils/api.js` is pre-configured to call the backend at:
```
http://localhost:8000/api
```

And `src/utils/auth.js` uses this API service for:
- `login()` → calls `POST /api/login`
- `logout()` → calls `POST /api/logout`
- `registerUser()` → calls `POST /api/register`

All authentication tokens are stored in `localStorage['odcat_token']`.

---

## Running the Application

### Terminal 1: Start Laravel Backend

```bash
cd backend
php artisan serve --port=8000
```

**Expected Output:**
```
INFO  Server running on [http://127.0.0.1:8000].
```

### Terminal 2: Start React Frontend

```bash
cd <project folder>
npm run dev
```

**Expected Output:**
```
  VITE v5.0.0  ready in 500 ms

  ➜  Local:   http://localhost:3000/
  ➜  press h to show help
```

### Terminal 3 (Optional): Check Logs

```bash
cd backend
tail -f storage/logs/laravel.log
```

---

## Testing the Setup

### Health Check

```bash
curl http://localhost:8000/api/health
# Expected: {"status":"ok"}
```

### Login Test (curl)

```bash
curl -X POST http://localhost:8000/api/login \
  -H "Content-Type: application/json" \
  -d '{"email":"admin@odcat.com","password":"Admin@123"}'
```

**Expected Response:**
```json
{
  "user": {
    "id": 1,
    "name": "ODCAT Super Admin",
    "email": "admin@odcat.com",
    "role": "super_admin",
    "status": "approved",
    "permissions": [...]
  },
  "token": "1|xxxxxxxxxxxxx",
  "token_type": "Bearer"
}
```

### Login Test (Browser)

1. Open `http://localhost:3000`
2. Enter credentials:
   - Email: `admin@odcat.com`
   - Password: `Admin@123`
3. Click **Login**
4. Expected: Dashboard loads with metrics

---

## Testing via Postman

### 1. Import Collection

Create a new Postman collection with these endpoints:

#### Auth Endpoints

**POST** `/api/register`
```json
{
  "name": "Test User",
  "email": "test@example.com",
  "password": "SecurePass@123",
  "password_confirmation": "SecurePass@123",
  "role": "donor",
  "phone": "+923001234567"
}
```

**POST** `/api/login`
```json
{
  "email": "admin@odcat.com",
  "password": "Admin@123"
}
```

Response includes `token` - copy this value to use in subsequent requests.

**POST** `/api/logout`
- Header: `Authorization: Bearer <TOKEN>`
- No body needed

**GET** `/api/me`
- Header: `Authorization: Bearer <TOKEN>`

#### Dashboard

**GET** `/api/dashboard/metrics`
- Header: `Authorization: Bearer <TOKEN>`
- Role Required: `super_admin` or `admin`

#### Users

**GET** `/api/users`
- Header: `Authorization: Bearer <TOKEN>`

**GET** `/api/users/{id}`
- Header: `Authorization: Bearer <TOKEN>`

**PATCH** `/api/users/{id}`
- Header: `Authorization: Bearer <TOKEN>`
- Body: `{"name": "New Name", "phone": "+923001234567"}`

#### Hospitals

**GET** `/api/hospitals`
- Header: `Authorization: Bearer <TOKEN>`

**GET** `/api/hospitals/pending`
- Header: `Authorization: Bearer <TOKEN>`
- Role Required: `super_admin` or `admin`

**POST** `/api/hospitals/{id}/approve`
- Header: `Authorization: Bearer <TOKEN>`
- Role Required: `super_admin` or `admin`
- Body:
```json
{
  "feedback": "Documentation complete. Approved for operations."
}
```

#### Documents

**POST** `/api/documents/upload`
- Header: `Authorization: Bearer <TOKEN>`
- Form Data:
  - `files[]`: (file)
  - `document_type`: "medical_certificate"
  - `user_id`: (optional, admin can upload on behalf)

**GET** `/api/documents`
- Header: `Authorization: Bearer <TOKEN>`
- Query: `?user_id=1&document_type=medical_certificate`

**GET** `/api/documents/{id}/download`
- Header: `Authorization: Bearer <TOKEN>`

#### Notifications

**GET** `/api/notifications`
- Header: `Authorization: Bearer <TOKEN>`
- Query: `?unread_only=1` (optional)

**PATCH** `/api/notifications/{id}/mark-read`
- Header: `Authorization: Bearer <TOKEN>`

### 2. Set Environment Variable

In Postman, create an environment variable `{{token}}` by:
1. Click **Environment** (top right)
2. Create new environment: `ODCAT`
3. Add variable:
   - Key: `token`
   - Value: `<paste token from login response>`
4. Select this environment before running requests

---

## Database Schema Overview

### Core Tables

**users**
- Base user table with 90+ fields
- Includes: role, status, banned, is_deleted, soft-delete tracking
- Fields: email_verified_at, password (Argon2id), last_login_at

**hospital_profiles**
- Hospital-specific data
- Fields: hospital_name, registration_number, license_number, address, contact_person
- Tracking: approved_at, approved_by, rejected_at, rejection_reason

**donor_profiles**
- Donor case data
- Fields: blood_type, pledged_organs (JSON), verification_status, case_status
- Document tracking: document_statuses (JSON)

**recipient_profiles**
- Recipient case data
- Fields: organ_needed, diagnosis, urgency_score, comorbidity, survival_estimate
- Tracking: case_status, verification_status

**clinical_profiles**
- Shared medical data for all users
- Fields: CNIC, DOB, age, gender, medical_history, emergency_contact

**documents**
- File storage tracking
- Fields: document_type, file_path, mime_type, size, status
- Tracking: reviewed_by, reviewed_at, review_notes

**appeals**
- Ban/delete appeals with multi-admin review
- Conflict-of-interest check: original_admin_id vs review_admin_id
- Response deadline: 7 days

**case_appeals**
- Hospital case rejection appeals
- Status: pending/reopened/rejected_final
- Deadline: 7 days from rejection

**action_logs**
- Comprehensive audit trail
- Captures: user_id (target), admin_id (performer), action_type, reason
- Meta: IP address, user agent, action_details (JSON)

**activities**
- Activity feed for dashboards
- Emoji-coded activity types
- Scope filtering: scope_hospital_id for hospital-level visibility

---

## Demo Accounts

| Email | Password | Role | Hospital | Notes |
|-------|----------|------|----------|-------|
| admin@odcat.com | Admin@123 | Super Admin | - | Hospital approval, network statistics (no patient records) |
| dr.ali@odcat.com | Admin@123 | Admin | - (unlinked) | Admin requests; no patient access until linked to a hospital |
| cmh@odcat.com | Hospital@123 | Hospital | CMH Rawalpindi | Hospital-scoped dashboard and all clinical modules |
| drsanamalik.h3.0@odcat.test | Staff@123 | Doctor | CMH Rawalpindi | Case reviews and clinical sign-off |
| farhanqureshi.h3.3@odcat.test | Staff@123 | Auditor | CMH Rawalpindi | Audit logs, own hospital only |
| ahmed.khan@odcat.com | Donor@123 | Donor | Aga Khan University Hospital | Own case only |
| nadia.qureshi@odcat.com | Recipient@123 | Recipient | — | Own case only |

The staff accounts (`@odcat.test`) come from `DemoDataSeeder`.

**Test Case: Donor Registration Workflow**

1. **Super Admin** (`admin@odcat.com`) logs in → Dashboard shows metrics
2. Create new **Donor**:
   - Name: "Test Donor"
   - Email: "testdonor@example.com"
   - Password: "SecurePass@123"
   - Role: "donor"
3. Donor completes registration → submits to hospital
4. **Hospital Admin** (`cmh@odcat.com`) reviews case:
   - Approves or requests more info
5. **Admin** (`dr.ali@odcat.com`) sees all activity in audit logs

---

## Troubleshooting

### Issue: "Target class [App\Http\Controllers\AuthController] does not exist"

**Solution**: Auth controllers are in `App/Http/Controllers/Auth/` namespace. Routes file must use:
```php
use App\Http\Controllers\Auth\AuthController;
```

### Issue: "Rate limiter [api] is not defined"

**Solution**: Rate limiters are defined in `AppServiceProvider.php` boot() method. Ensure they're registered:
```php
RateLimiter::for('api', function ($request) {
    return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
});
```

### Issue: MySQL connection error

**Solution**:
1. Verify XAMPP MySQL is running (green indicator)
2. Check `.env`: `DB_HOST=127.0.0.1`, `DB_USERNAME=root`, `DB_PASSWORD=` (empty)
3. Test: `mysql -u root` from command line

### Issue: Frontend can't reach backend API

**Solution**:
1. Verify backend is running: `http://localhost:8000/api/health` returns `{"status":"ok"}`
2. Check `src/utils/api.js`: API_BASE should be `http://localhost:8000/api`
3. CORS is configured in `backend/config/cors.php`: it allows `FRONTEND_URL`, plus any `localhost` port when `APP_ENV=local`

### Issue: "Email already exists" on registration

**Solution**: Email must be unique. Use a new email like `user-` + timestamp or clear database:
```bash
php artisan migrate:fresh --seed
```

---

## Production Deployment Checklist

Before deploying to production:

- [ ] Set `APP_ENV=production` in `.env`
- [ ] Set `APP_DEBUG=false` in `.env`
- [ ] Generate new `APP_KEY`: `php artisan key:generate`
- [ ] Configure real database (not local XAMPP)
- [ ] Set up proper email service (not `log` driver)
- [ ] Configure Google OAuth credentials in `.env`
- [ ] Set up database backups (see "Backups" below, or your database host's own backups)
- [ ] Configure HTTPS/SSL certificates
- [ ] Run `php artisan optimize` for production caching
- [ ] Set proper file permissions on `storage/` and `bootstrap/cache/`
- [ ] Test all APIs with Postman/browser before going live

---

## Development Tips

### Enable Debug Mode

Edit `.env`:
```ini
APP_DEBUG=true
```

Errors will appear in JSON responses with stack traces.

### View Activity Logs

```bash
tail -f backend/storage/logs/laravel.log
```

All actions (register, login, ban, appeal, etc.) are logged here.

### Database Commands

Reset everything (WARNING: deletes all data):
```bash
php artisan migrate:fresh --seed
```

Migrate only (keep existing data):
```bash
php artisan migrate
```

Seed only (add demo data):
```bash
php artisan db:seed
```

### API Rate Limiting

Named limiters live in `AppServiceProvider.php`, route limits in `routes/api.php`:
- Login: 5 attempts per key in the controller, plus a lockout after repeated failures
- Two-factor codes: 5 attempts, with a resend cool-down
- Registration: 10 a minute per IP; password reset and email verification: 20 a minute per IP, plus per-code attempt limits
- Account restore without a session: 5 a minute per account, 20 per IP
- Public appeals: 5 a minute; public reports and portal: their own limiters
- General API: 300 requests per minute

---

## Documentation

- **Controllers**: `backend/app/Http/Controllers/` (20 controllers plus `Auth/`)
- **Models**: `backend/app/Models/` (29 models)
- **Migrations**: `backend/database/migrations/` (50+ migration files)
- **Middleware**: `backend/app/Http/Middleware/` (roles, email verification, bans, audit, security headers)
- **Routes**: `backend/routes/api.php` (150+ endpoints)
- **API Service**: `src/utils/api.js` (frontend API client)
- **Auth Utilities**: `src/utils/auth.js` (1400+ lines of helper functions)

---

## Support & Issues

For issues or questions:
1. Check `storage/logs/laravel.log` for backend errors
2. Check browser console (F12) for frontend errors
3. Verify all services are running:
   - `curl http://localhost:8000/api/health`
   - `http://localhost:3000/` loads in browser
   - MySQL is running in XAMPP

---

## License

Internal use only. All rights reserved.

---

**Last Updated**: December 2026

---

# Running the backend (updated)

## The API is now served by Apache, not `php artisan serve`

`php artisan serve` is single-threaded on Windows — `PHP_CLI_SERVER_WORKERS`
needs `fork()`, which Windows does not have — so the app's parallel requests
were handled strictly one at a time. With OPcache also disabled, each request
cost ~1.5s and the dashboard alone took ~13 seconds to settle.

Apache serves the same app on the **same port 8000**, so `APP_URL`, the CORS
config and the frontend's `API_BASE` are all unchanged.

Measured, same machine, same code:

| | artisan serve | Apache + OPcache |
|---|---|---|
| Warm API request | ~1.5s | **~0.14s** |
| Dashboard settle | ~13s | **~4.1s** |
| Page open | ~5s | **~0.9s** |
| 60 concurrent requests | serialized | 60 × HTTP 200, 0 errors |

### To start it
Open the **XAMPP Control Panel** and start **Apache** and **MySQL**.
Then `npm run dev` in the project root for the frontend.

Do **not** also run `php artisan serve` — it will fail with "port already in use".

### What was changed outside this repo
| File | Change | Backup |
|---|---|---|
| `C:\xampp\apache\conf\httpd.conf` | added `Listen 8000` | `httpd.conf.odcat-backup` |
| `C:\xampp\apache\conf\extra\httpd-vhosts.conf` | added the ODCAT vhost | `httpd-vhosts.conf.odcat-backup` |
| `C:\xampp\php\php.ini` | enabled OPcache (incl. CLI) | `php.ini.odcat-backup` |

**To revert:** stop Apache, restore those three `.odcat-backup` files, and go
back to `php artisan serve`.

OPcache is configured with `validate_timestamps=1` and `revalidate_freq=0`, so
code edits are picked up immediately — it removes the compile cost, not the
ability to develop.

---

## ⚠️ Cached config — read this before editing `.env`

Apache runs a **threaded** MPM. PHP's environment handling is process-global and
races under threads, which produced intermittent 500s where Laravel fell back to
its default SQLite connection. The fix is `php artisan config:cache`: with config
cached, Laravel never reads `.env` at runtime at all, so there is nothing to race.

The consequence you must remember:

> **After editing `.env`, run `php artisan config:cache` or the change is ignored.**

To go back to reading `.env` live: `php artisan config:clear` (but then the race
returns under Apache — clear it only while running `artisan serve`).

---

## Running tests — use `composer run test`

```bash
composer run test
```

This clears the cached config, runs the suite, then re-caches. Use it rather
than `php artisan test` directly.

**Why this matters.** `phpunit.xml` points the suite at `odcat_backend_test`, but
`<env>` entries in `phpunit.xml` are **silently ignored when config is cached** —
cached config never consults the environment. In that state `RefreshDatabase`
would drop every table in the real `odcat_backend`.

`tests/TestCase.php` now has a hard interlock: it checks the connected database
in `setUpTraits()` — after the app boots but *before* any trait touches the
database — and aborts with a clear message if it is not a `*_test` database.
The check must live there, not in `setUp()`: `RefreshDatabase` drops the tables
*inside* `parent::setUp()`, so a guard placed after that call reports the damage
instead of preventing it.

---

## Cold chain alerting needs the scheduler running

Module 8's unattended alerts come from `organs:check-cold-chain`, which the
scheduler runs every five minutes. Something must actually drive the scheduler:

```bash
php artisan schedule:work
```

Leave that running in a terminal. For a setup that survives reboots, add a
Windows Task Scheduler entry running `php artisan schedule:run` every minute
from the `backend` directory instead.

Without it the alerts still appear in the UI the moment anyone opens the organ
registry (the state is derived on read), but **no email is sent to an empty
room** — which is the whole point of the scheduled sweep.

Check it by hand any time:

```bash
php artisan organs:check-cold-chain --dry-run
```

---

## Backups

Without the scripts below there is **no database backup**. MySQL binary logging is off
(`log_bin=OFF`), so there is no point-in-time recovery either: if the database
is lost, it is lost. The PowerShell scripts below take and verify backups with `mysqldump`.

### Taking a backup

```powershell
cd backend
.\scripts\backup.ps1
```

That dumps the database, archives the uploaded files, and then **verifies the
dump by restoring it into a throwaway database and comparing every table's row
count against the live one**. An unverified backup is not a backup: if the
comparison fails the file is renamed `.FAILED` and the script exits non-zero, so
a corrupt dump can never sit in the folder looking healthy. A dump that fails
part-way is deleted rather than left behind as a plausible-looking empty file.

Backups land in `D:\Sham\fyp\odcat-backups` - deliberately **outside the git
repo**, because the dump contains real user data and password hashes and must
never be committed. Anything older than 30 days is pruned (`-KeepDays 0` keeps
everything).

### Restoring

```powershell
& "C:\xampp\mysql\bin\mysql.exe" -u root -P 3307 odcat_backend < "D:\Sham\fyp\odcat-backups\odcat_backend_<stamp>.sql"
```

Uploaded files, if you need them back too:

```bash
tar -xzf odcat_files_<stamp>.tar.gz -C backend/storage/app
```

Run the backup before anything risky - migrations, `db:seed`, or any schema work.

---

## Frontend smoke tests

```bash
npm run test:smoke
```

Drives a real browser against the running app and checks that every page loads,
renders its own data, and makes no failing API calls - as the hospital, as the
super admin (asserting the supervision-only view leaks no patient records), and
unauthenticated. Exits non-zero on failure.

Needs the app running and the demo data seeded. It is a smoke suite, not a full
UI suite: it catches a page that throws, an endpoint that starts refusing, or a
role seeing something it should not - which is where the real regressions are.

## Refreshing stale demo data

```bash
cd backend
php artisan demo:refresh-dates            # add --dry-run to preview
```

`DemoDataSeeder` generates bookings and organ clocks relative to the day it runs,
so after a week or two the calendar is empty, the utilisation window reads 0%
across the board, and every organ has aged past its cold-ischemia limit. This
slides the whole set back onto today, preserving relative spacing, and
redistributes the organ clocks so all four cold-chain bands are represented
again. Run it before a demo.

## Automatic daily backups

```powershell
cd backend
.\scripts\install-backup-task.ps1              # daily at 03:00
.\scripts\install-backup-task.ps1 -At 02:30    # different time
.\scripts\install-backup-task.ps1 -Remove      # uninstall
```

Registers a Windows Scheduled Task running the verified backup script. Runs as
the current user, catches up if the machine was off at the scheduled time, and
logs to `D:\Sham\fyp\odcat-backups\backup-task.log`.

```powershell
Start-ScheduledTask -TaskName 'ODCAT Database Backup'      # run it now
Get-ScheduledTaskInfo -TaskName 'ODCAT Database Backup'    # last result
```

A manual backup only protects you if somebody remembers to run it - and the one
time this project lost its data, nobody had.

### Off-machine copy

Each verified backup is mirrored to OneDrive automatically:

```
C:\Users\global\OneDrive - Punjab Group of Colleges\odcat-backups
```

The destination comes from `$env:OneDrive`, so it follows whichever account
Windows is signed into. Override or disable it:

```powershell
.\scripts\backup.ps1 -MirrorTo "D:\some\other\place"
.\scripts\backup.ps1 -MirrorTo ""        # local only
```

It mirrors **after** verification, so only a backup that restored cleanly is
synced, and `.FAILED` files are excluded. If OneDrive is paused or signed out the
mirror is skipped with a warning - the local backup still succeeds, because a
cloud problem must not turn a good backup into a failed run.

A backup on the same disk as the database does not survive the failure it exists
to protect against. **The `.sql` files contain real user data and password
hashes - keep that folder private and do not share it.**
