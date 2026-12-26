# Next Steps

What is left, and what only you can do. Everything below is actionable — no
background reading required. Updated December 2026, with the site live at
[odcat.vercel.app](https://odcat.vercel.app).

---

## 1. Things only you can do

### ☐ Turn on the every-5-minutes jobs on the live site

The live API has no background process, so the cold-chain, stalled-offer and
governance sweeps only run when something calls them. Create a free job at
[cron-job.org](https://cron-job.org):

- URL: `https://odcat-api.vercel.app/api/cron/run?key=<CRON_SECRET>`
  (the value is in your private `secrets.env`, never in the repo)
- Schedule: every 5 minutes

Until then organ cold-chain states still show correctly whenever someone opens
the page (they are worked out on read); the reminder emails, stalled-offer
escalation and governance-alert recomputation wait for the cron.

### ☑ Google sign-in on the live site — set up 24 Dec 2026

The live API uses the same Google OAuth client as local development, with
`https://odcat-api.vercel.app/api/oauth/google/callback` added as a redirect
URI. The Google app was published on 26 Dec 2026 (**In production**), so any
Google account can use "Continue with Google"; no test user list is needed.

Google does not show the ODCAT name on its sign-in page until the branding is
verified (Google Auth Platform → Branding). This is optional and does not block
sign-in. Do not upload a logo: that triggers Google's verification review.

### ☐ Change the demo passwords — after the defence

The demo accounts and their passwords are public in the README so examiners
can sign in. Keep them until the defence is over, then change them (or take the
site down).

### ☐ Decide whether the security write-up stays public

`FEATURE_VERIFICATION.md` documents 23 security defects in detail, and the repo
is public. My view: **keep it**. It is strong evidence of engineering rigour for
a defence, every defect is fixed in the same history, and nothing here runs with
real patient data. But it is a deliberate choice, not a default — make it
knowingly.

### ☐ Upgrade to Laravel 12 — after the defence (optional)

Laravel 11 is on its last release and no longer gets security fixes; 35 known
framework advisories are fixed only in Laravel 12. The upgrade is usually small,
but do it after the defence so nothing changes beforehand.

---

## 2. Before every demo

**Live site:** open [odcat.vercel.app](https://odcat.vercel.app) a minute early
and sign in once — the first request after a quiet spell is slower while Vercel
starts the function.

**Local:**

```bash
cd backend
php artisan demo:refresh-dates      # bookings and organ clocks back onto today
```

`DemoDataSeeder` generates data relative to the day it runs. After a week or
two the calendar empties, every utilisation figure reads 0%, and all organs show
as breached. This slides the set back. **Run it the morning of any local demo.**
The live database was built on 20 Dec 2026; refreshing it means running the same
command against TiDB (see DEPLOYMENT.md, "Changing the live database").

The approval board has two sides, so a good demo signs in as **two** hospitals:
one procuring (ticks the checklist, then waits) and one receiving (accepts or
declines the offer). The seeded data puts at least one case at **Offer Pending**
and one at **Declined** so both are visible without clicking anything.

Quick sanity check that the data looks alive:

```bash
php artisan organs:check-cold-chain --dry-run
php artisan offers:check-stalled --dry-run   # unanswered organ offers
php artisan matches:check-replies --dry-run # matched patients nobody has reached
```

---

## 3. Starting the app locally

Open the **XAMPP Control Panel** → start **Apache** and **MySQL**. Then:

```bash
npm run dev                      # frontend on :3000
```

Do **not** run `php artisan serve` — Apache already serves the API on :8000.

The first API request after starting Apache takes ~60s (OPcache compiling from
cold); every one after is ~0.1s. Warm it deliberately so a demo never hits it:

```bash
curl http://localhost:8000/api/health
```

---

## 4. Running the tests

```bash
cd backend && composer run test   # 270+ backend tests, about 10 minutes
npm run test:smoke                # frontend, needs the app running
```

Use `composer run test`, **not** `php artisan test` — it clears the cached
config first. With config cached, `phpunit.xml` is ignored and the suite points
at your real database. There is a hard interlock in `tests/TestCase.php` that
stops this, but the wrapper avoids the situation entirely.

**After editing `.env`, run `php artisan config:cache`** or the change is
ignored.

---

## 5. Audit coverage — what is and is not verified

Every API route was enumerated and checked, twice: once in October and again in
December 2026 after the site went live. Current state:

| Area | Status |
|---|---|
| User management (role, ban, delete, edit, status, read) | ✅ fixed + tested |
| Donor and recipient lists | ✅ fixed + tested (December) |
| Clinical approval (donor / recipient verify) | ✅ fixed + tested |
| Patient documents (read, review, upload, delete) | ✅ fixed + tested |
| Modules 7–9 (approvals, organs, surgery) | ✅ fixed + tested |
| Modules 10–12 (outcomes, governance, public portal, self-service) | ✅ scoped + tested |
| Cross-hospital offers (two-sided approval board) | ✅ fixed + tested |
| Cross-hospital data minimisation (allocation pool) | ✅ fixed + tested + scrubbed at rest |
| Google sign-in / sign-up / account linking | ✅ fixed + tested |
| Public endpoints (rate limits, no internal error text) | ✅ fixed + tested (December) |
| CSV exports (formula injection) and printed reports (XSS) | ✅ fixed + tested (December) |
| Case appeals + ban appeals | ✅ verified scoped |
| Notifications | ✅ verified scoped (own records only) |
| Admin requests | ✅ verified (super-admin only to approve) |
| Allocation engine (Modules 4–6) | ✅ verified scoped |
| Dashboard / activity / audit logs | ✅ verified scoped |
| Live database account | ✅ data-only user (`odcat_app`), no DDL |

That is a statement about *authorization and the known attack surface*, not a
claim that the system is free of all defects.

---

## 6. Known gaps, with my recommendation

| Gap | Recommendation |
|---|---|
| **Permissions are declarative, not enforced.** 24 Spatie permissions exist; no code reads them. Authorization is entirely role-based. | Leave as-is and keep the seeder's warning comment. Enforcing them now is a large refactor with real regression risk and no behaviour change. |
| **Frontend tests are smoke-level.** They catch pages that throw, failing requests, and a role seeing the wrong data — not every button. | Good enough for this project. Extend only if a specific flow keeps breaking. |
| **2FA is off by default.** Users can opt in from Account Settings. | Consider defaulting it **on for hospital and admin accounts** — those hold other people's clinical data. |
| **Laravel 11 advisories.** See section 1. | Upgrade after the defence. |
| **No CI.** Tests run only when someone runs them. | Low value for an FYP. Skip unless your supervisor asks. |
| **Live database backups.** The local backup script covers only the XAMPP database. TiDB Cloud has its own backups; check the cluster's Backup page for what the free plan keeps. | Fine for a demo. Export a dump (`mysqldump`) before any risky change to the live data. |

---

## 7. If something breaks

**Local database:**

```bash
# Restore the database from the latest verified backup
& "C:\xampp\mysql\bin\mysql.exe" -u root -P 3307 odcat_backend < "D:\Sham\fyp\odcat-backups\odcat_backend_<stamp>.sql"

# Rebuild demo data from scratch
cd backend
php artisan db:seed --class=DemoDataSeeder --force
php artisan demo:refresh-dates
```

Backups run daily at 03:00 and are **verified by restore** before being kept.
Check the last run:

```powershell
Get-ScheduledTaskInfo -TaskName 'ODCAT Database Backup'
```

**Live site:** every push to `main` redeploys both Vercel projects. To undo a bad
deploy, open the project on vercel.com → **Deployments** → **⋯** on the last good
one → **Promote to Production**.
