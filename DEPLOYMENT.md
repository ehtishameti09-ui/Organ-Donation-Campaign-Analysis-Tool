# Deploying ODCAT

Written for: whoever is putting this online — you, or a teammate who has never
seen the project. Follow it top to bottom; every step says what to copy where.

---

## The live site today: Vercel + TiDB Cloud (no card needed)

The live demo runs entirely on free plans that do not ask for a card:

| Part | Where | Address |
|---|---|---|
| React (`src/`) | Vercel project `odcat` | https://odcat.vercel.app |
| Laravel (`backend/`) | Vercel project `odcat-api`, PHP runtime | https://odcat-api.vercel.app |
| Database | TiDB Cloud Starter (MySQL-compatible), AWS Oregon | — |
| Every-5-minutes jobs | cron-job.org calling `/api/cron/run` (to set up — see NEXT_STEPS.md) | — |

The guide further down (Render + Aiven) still works, but in December 2026 Aiven no
longer offered free MySQL and Render asked for a card even on its free plan, so it
is kept as the alternative.

**How the backend runs on Vercel.** `backend/vercel.json` sends every request to
`backend/api/index.php`, which runs Laravel through the community `vercel-php`
runtime. A serverless function has no lasting disk and no background process, so:

- Uploaded documents are stored **in the database** (`DOCUMENTS_DISK=database`,
  tables `stored_files` / `stored_file_chunks`). Vercel refuses requests over
  4.5 MB, so `DOCUMENT_MAX_KB=4096`.
- The scheduled jobs in `routes/console.php` run when an outside cron service calls
  `GET /api/cron/run` with the `X-Cron-Key` header or `?key=` set to `CRON_SECRET`,
  every 5 minutes.
- Migrations do not run automatically. Run them from a laptop against the live
  database after adding one (see "Changing the live database" below).

**Environment variables of the `odcat-api` project** (Vercel → Settings →
Environment Variables), on top of the usual `APP_KEY`, `APP_URL`, `FRONTEND_URL`,
`DB_*` and `MAIL_*`:

```
APP_ENV=production            APP_DEBUG=false          LOG_CHANNEL=stderr
MYSQL_ATTR_SSL_CA=/etc/pki/tls/certs/ca-bundle.crt     # TiDB requires TLS
SESSION_DRIVER=database       CACHE_STORE=database     QUEUE_CONNECTION=sync
DOCUMENTS_DISK=database       DOCUMENT_MAX_KB=4096     TRUSTED_PROXIES=*
CRON_SECRET=<long random string>
APP_CONFIG_CACHE=/tmp/config.php     APP_EVENTS_CACHE=/tmp/events.php
APP_PACKAGES_CACHE=/tmp/packages.php APP_ROUTES_CACHE=/tmp/routes.php
APP_SERVICES_CACHE=/tmp/services.php VIEW_COMPILED_PATH=/tmp/storage/framework/views
```

`TRUSTED_PROXIES=*` matters: without it every visitor appears to come from the
same address, and the 5-logins-a-minute limit is shared by everyone at once.

Optional: `SANCTUM_EXPIRATION` sets how long a sign-in lasts, in minutes
(default 480, i.e. 8 hours).

**Two database accounts.** The site connects as `odcat_app`, a TiDB user that can
only `SELECT`, `INSERT`, `UPDATE` and `DELETE` in the `odcat` database. It cannot
create, alter or drop tables, so a compromised app cannot destroy the schema.
`DB_USERNAME` / `DB_PASSWORD` on Vercel hold that account. Migrations need the
TiDB **root** user, so run them from a laptop as below, never through the site.

**A TiDB quirk.** TiDB fails some `OR` + `GROUP BY` queries (the Approval Board's)
with "Can't find column _tidb_rowid" when it picks an index-merge plan.
`config/database.php` therefore sends `SET SESSION tidb_enable_index_merge = OFF`
whenever `DB_HOST` is a `tidbcloud.com` address. Plain MySQL never gets it.

The `odcat` project needs one variable: `VITE_API_BASE=https://odcat-api.vercel.app/api`.

**Changing the live database.** From `backend/`, point Laravel at TiDB for one
command by setting the variables in the shell (they override `.env`), and send the
config cache somewhere else so your local cache is untouched:

```bash
APP_CONFIG_CACHE=/tmp/odcat-live-config.php DB_HOST=<tidb host> DB_PORT=4000 \
DB_DATABASE=odcat DB_USERNAME=<tidb root user> DB_PASSWORD=<tidb root password> \
MYSQL_ATTR_SSL_CA=<path to a CA bundle> php artisan migrate --force
```

Seeding a fresh live database row by row from a laptop is too slow over the
distance, and TiDB drops long transactions. Seed a scratch local database
instead, then copy the data across in bulk with `mysqldump --no-create-info`.

---

## Why this takes three services

ODCAT is not a static site. It is a React frontend **and** a Laravel 11 API **and**
a MySQL database, and the three have genuinely different hosting needs:

| Part | Needs | Goes on |
|---|---|---|
| React (`src/`) | Static file serving | **Vercel** — free, fast, never sleeps |
| Laravel (`backend/`) | PHP 8.2, persistent disk, cron | **Render** — free Docker container |
| MySQL | Managed database | **Aiven** or **Clever Cloud** — free MySQL |

Vercel has no built-in PHP and wipes the filesystem on every deploy, which is why
this route puts Laravel on Render. (The live site does run the backend on Vercel,
through a community PHP runtime and with documents stored in the database. See
the section above.)

Render has no free MySQL (only Postgres), which is why the database is a third
provider.

---

## Before you start

Generate an app key and keep it somewhere safe:

```bash
cd backend
php artisan key:generate --show
```

Copy the whole thing, `base64:` prefix included. Laravel uses it to encrypt
sessions and the Google OAuth `state` parameter. **If it changes later, everyone
is signed out** — so set it once and do not regenerate it per deploy.

---

## Step 1 — MySQL

Using **Aiven** (no card required for the free plan):

1. Sign up at [aiven.io](https://aiven.io) → **Create service** → **MySQL**.
2. Pick the **Free** plan and any region near your clients.
3. Wait for it to say *Running* (3–5 minutes).
4. Open the service → **Connection information**. Note these five values:

| Aiven field | Render variable |
|---|---|
| Host | `DB_HOST` |
| Port | `DB_PORT` |
| Database | `DB_DATABASE` |
| User | `DB_USERNAME` |
| Password | `DB_PASSWORD` |

Aiven requires TLS. The blueprint already sets `MYSQL_ATTR_SSL_CA` to the
container's system CA bundle, which is what makes that work — leave it alone.

---

## Step 2 — Backend on Render

1. Push this repository to GitHub if you have not already.
2. At [render.com](https://render.com) → **New** → **Blueprint**.
3. Select the repo. Render reads [`render.yaml`](render.yaml) and proposes a
   service called **odcat-api**. Approve it.
4. It will ask for every variable marked `sync: false`. Fill in:

   | Variable | Value |
   |---|---|
   | `APP_KEY` | the key from *Before you start* |
   | `APP_URL` | `https://odcat-api.onrender.com` (adjust if your name differs) |
   | `FRONTEND_URL` | leave blank for now — Step 4 |
   | `DB_*` | the five Aiven values |
   | `MAIL_*` | see *Email* below |
   | `GOOGLE_*` | optional, see *Google sign-in* below |

5. Deploy. The first build takes 5–10 minutes because it compiles PHP extensions.

The container runs `php artisan deploy:prepare` on boot, which migrates, seeds
demo data **only if the database is empty**, links storage and caches config.
Watch the logs — you should see `[entrypoint] handing over to Apache`.

Check it:

```bash
curl https://odcat-api.onrender.com/api/health
```

### Email

Registration emails a verification link, so **nobody can finish signing up
without working SMTP**. For Gmail:

| Variable | Value |
|---|---|
| `MAIL_HOST` | `smtp.gmail.com` |
| `MAIL_PORT` | `587` |
| `MAIL_USERNAME` | your Gmail address |
| `MAIL_PASSWORD` | a [Google App Password](https://myaccount.google.com/apppasswords) — **not** your account password |
| `MAIL_FROM_ADDRESS` | your Gmail address |

---

## Step 3 — Frontend on Vercel

1. At [vercel.com](https://vercel.com) → **Add New** → **Project** → import the repo.
2. Vercel detects Vite and reads [`vercel.json`](vercel.json). Leave the build
   settings as they are.
3. Add one environment variable, for **all** environments:

   ```
   VITE_API_BASE = https://odcat-api.onrender.com/api
   ```

   Mind the trailing `/api` and no trailing slash.

4. Deploy. You get a URL like `https://odcat.vercel.app`.

> `VITE_API_BASE` is baked into the JavaScript bundle at build time, not read at
> runtime. Changing it requires a **redeploy**, not a restart.

---

## Step 4 — Introduce them to each other

The two services each need the other's URL, so this cannot be done before both
exist.

Back on **Render** → odcat-api → **Environment**:

```
FRONTEND_URL = https://odcat.vercel.app
```

Save; Render redeploys. This is what puts your Vercel domain into the CORS
allow-list in [`backend/config/cors.php`](backend/config/cors.php). **Until you do
this, every request from the deployed site is blocked by the browser** and the app
looks completely broken with nothing useful in the UI — check the browser console
for `No 'Access-Control-Allow-Origin' header` if you see that.

Now open the Vercel URL and sign in.

---

## Step 5 — Load the ODCAT dataset (optional)

The live database starts with the demo accounts only. The ODCAT dataset — 40
hospitals, 2,200 donors and 2,200 recipients, all made-up people — is loaded by
flipping a switch, because Render's free plan has no terminal to type commands in.

**To load it:**

1. Render → **odcat-api** → **Environment** → **Add Environment Variable**.
2. Key `IMPORT_DATASET`, value `true` → **Save changes**. Render restarts the backend.
3. Open the **Logs** tab. Within a minute or so of the restart you should see
   `importing the ODCAT dataset in the background`, then a table ending
   `Done in …s`. The site keeps working while it runs.

It is safe to leave the switch on: on later restarts the import sees everything
is already there and adds nothing.

Log in to a dataset account to check it, for example `hsp-001@odcat-dataset.test`
/ `Hospital@123` (hospital), `dnr-00001@odcat-dataset.test` / `Donor@123`, or
`rcp-00001@odcat-dataset.test` / `Recipient@123`.

**To take it out again:**

1. Change `IMPORT_DATASET` to `false`, and add `REMOVE_DATASET` = `true`. Save.
2. After the restart, the logs show `Removed the "odcat_dataset" import.` Only the
   dataset's own accounts, and anything made from them, are deleted.
3. Delete the `REMOVE_DATASET` variable (or set it to `false`), so the next
   restart does not try to remove it again.

---

## Google sign-in (optional)

Skip this and the "Continue with Google" button hides itself automatically.

In the [Google Cloud console](https://console.cloud.google.com) → your OAuth
client → **Authorised redirect URIs**, add exactly:

```
https://odcat-api.onrender.com/api/oauth/google/callback
```

Then set on Render:

```
GOOGLE_CLIENT_ID      = ...
GOOGLE_CLIENT_SECRET  = ...
GOOGLE_REDIRECT_URI   = https://odcat-api.onrender.com/api/oauth/google/callback
```

**Set `GOOGLE_REDIRECT_URI` explicitly.** Its fallback in
[`config/services.php`](backend/config/services.php#L41) points at
`/api/auth/google/callback`, but the actual route is `/api/**oauth**/google/callback`
— relying on the default gives you a `redirect_uri_mismatch` that is tedious to
diagnose.

---

## What the free tier will and will not do

Be aware of these **before** you put the link in front of a client.

### The backend sleeps

A free Render service shuts down after ~15 minutes of no traffic. The next request
wakes it, which takes **about 50 seconds**. A client clicking your link cold will
watch a blank screen for the better part of a minute and conclude it is broken.

Two ways to handle it:

- **Warm it before the meeting.** Open the API health URL a minute beforehand.
- **Keep it awake** with a free uptime pinger ([cron-job.org](https://cron-job.org))
  hitting `/api/health` every 10 minutes. The Apache config already excludes that
  path from the access log so it will not drown out real requests.

### Uploaded documents do not survive a deploy

Render's free plan has no persistent disk. Documents uploaded through the app live
in the container and are **deleted on every redeploy**. Fine for a demo; for
anything real, attach a Render disk (paid) or move uploads to S3-compatible object
storage.

The seeded demo data references documents that were never uploaded to this
instance, so document previews will 404 until you upload something. The rest of
the app is unaffected.

### Scheduled sweeps only run while awake

`organs:check-cold-chain`, `offers:check-stalled` and `matches:check-replies` are
set to run every five minutes, via `schedule:work` inside the container. A sleeping instance runs
nothing. If timely alerting matters, either keep the instance awake as above, or
set `RUN_SCHEDULER=false` and drive the commands from an external cron.

---

## Security — read this before sharing the link

Going public changes the risk picture in two specific ways.

1. **The demo accounts are publicly known.** The seeders create hospital and
   admin logins with fixed passwords, and the README lists them on purpose so
   examiners can sign in. On a public URL that means strangers can sign in as a
   hospital administrator and change demo data. They stay until the defence is
   over; after that, change those passwords:

   ```bash
   php artisan tinker
   # >>> User::where('email','admin@odcat.com')->first()->update(['password' => 'something-else'])
   ```

2. **`FEATURE_VERIFICATION.md` documents 23 security defects**, and the repository
   is public. They are all fixed, but the file is a precise map of what to try, and
   the vulnerable code is still in the git history. That was low-risk while nothing
   was deployed. A live instance makes it a real target.

   If clients are the only intended audience, consider making the GitHub
   repository private — which also hides the history, something deleting the file
   would not.

Also confirm `APP_DEBUG` is `false` wherever the API runs (it is on the live
Vercel project). With debug on, error responses include file paths and internal
details. With it off, the API returns a plain "Server error." and keeps the
details in the log.

What the live site already does: security headers and a Content-Security-Policy
on both projects, rate limits on every public form, sign-in tokens that expire
after 8 hours, CSV exports protected against formula injection, and the
data-only database account described above.

---

## Redeploying

Both hosts deploy on push to `main`. Render rebuilds the container and re-runs
`deploy:prepare`; Vercel rebuilds the bundle. Neither drops the database.

To reset the demo data deliberately, from Render's shell:

```bash
php artisan migrate:fresh --force && php artisan deploy:prepare --force-seed
```

To slide the demo dates back onto today without touching anything else:

```bash
php artisan demo:refresh-dates
```
