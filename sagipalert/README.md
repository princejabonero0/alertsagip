# SagipAlert

SagipAlert is a community emergency incident reporting and coordination system for Minglanilla, Cebu.

**Status:** Module 1 foundation is implemented. Authentication, reporting, dispatch, and role dashboards are being added module by module.

## Technology foundation

- PHP 8.2+
- PostgreSQL 14+
- Custom PSR-4 application structure
- PDO prepared statements
- Secure PHP sessions and CSRF protection
- Apache mod_rewrite-compatible front controller
- Leaflet/OpenStreetMap frontend (added in reporting modules)
- PHP WebSocket-compatible real-time design (added with live tracking)

## Prerequisites

1. PHP 8.2 or newer with `pdo_pgsql`, `openssl`, `json`, `mbstring`, and `fileinfo`.
2. PostgreSQL 14 or newer.
3. Composer 2.
4. Apache with `mod_rewrite`, or PHP built-in server for development.

## Installation

```bash
cd /path/to/sagipalert
composer install
cp .env.example .env
```

Edit `.env` and set a strong `APP_KEY` and database credentials.

Create PostgreSQL databases and owner role:

```sql
CREATE DATABASE sagipalert;
```

Apply migrations and the demo seed as the PostgreSQL owner:

```bash
psql -d sagipalert -f server/db/migrations/001_schema.sql
psql -d sagipalert -f server/db/migrations/002_security.sql
psql -d sagipalert -f server/db/seeds/001_seed.sql
psql -d sagipalert -c "ALTER ROLE sagip_app LOGIN PASSWORD '<strong-random-password>';"
php scripts/migrate.php
php scripts/seed.php
```

Demo account password:

```text
ChangeMe!2026
```

## Run for development

Apache/XAMPP:

1. Place the project in a web-accessible directory.
2. Point Apache to the `public` directory, or serve `/public` through a virtual host.
3. Copy `.env.example` to `.env`.
4. Open `/public/index.php` or configure the virtual host.

PHP built-in server:

```bash
php -S localhost:8080 -t public public/index.php
```

Then verify:

```text
http://localhost:8080/api/health
```

## Foundation behavior

- Requests enter through `public/index.php`.
- API routes use `src/core/Router.php`.
- Database access uses PDO and PostgreSQL prepared statements.
- CSRF tokens are available from `GET /api/csrf`.
- JSON responses use `src/core/Response.php`.
- Session cookies are HTTPOnly, Secure in HTTPS environments, and SameSite=Lax.
- Security headers and a restrictive Content Security Policy are set at the front controller.
- The database schema includes append-only hash-chained audit logs.

## Audit verification

```bash
psql -d sagipalert -c "SELECT verify_audit_chain();"
```

A result of `NULL` means the audit chain is intact.

## Database notes

- Barangay coordinates are approximate placeholders and must be replaced with verified Minglanilla/PSA data before pilot use.
- The seed is development-only.
- The schema currently has 18 seeded barangays; verify the official current Minglanilla list before production.
- Seed users use fake phone numbers and should never receive live reports or SMS.

## Module 1 complete

The project foundation, environment configuration, database bootstrap, migration/seed commands, front controller, router, JSON responses, CSRF support, input validators, security headers, and health endpoint are implemented.

## Module 2: Authentication and account management

Implemented APIs:

- `GET /api/csrf`
- `POST /api/auth/register`
- `POST /api/auth/login`
- `POST /api/auth/logout`
- `POST /api/auth/password-reset/request`
- `POST /api/auth/password-reset/confirm`
- `GET /api/auth/me`
- `GET /api/profile`
- `PUT /api/profile`
- `GET /api/admin/users`
- `POST /api/admin/users`
- `PUT /api/admin/users/{id}/status`
- `GET /api/admin/responder-units`
- `POST /api/admin/responder-units`

Security behavior:

- Passwords use Argon2id.
- Demo seed passwords use compatible bcrypt and continue to work with `password_verify()`.
- Sessions are HTTPOnly, Secure on HTTPS, and SameSite=Lax.
- Sessions expire after the configured inactivity period.
- State-changing API requests require a CSRF token.
- Login is limited with five failed attempts and a fifteen-minute lockout.
- Password reset tokens are stored only by SHA-256 hash and expire after thirty minutes.
- Phone numbers are HMAC-normalized before indexed matching.
- Administrator role checks happen on every route.
- Login, logout, password reset, profile, and account changes are appended to the audit log.

Example login flow:

```bash
curl -c cookies.txt http://localhost:8080/api/csrf
curl -b cookies.txt -c cookies.txt -H "X-CSRF-Token: <token>" -H "Content-Type: application/json" \
  -d '{"email":"admin@sagipalert.test","password":"ChangeMe!2026"}' \
  http://localhost:8080/api/auth/login
curl -b cookies.txt http://localhost:8080/api/auth/me
```

## Module 2 complete

Resident registration, login, logout, password reset, profile management, administrator account listing/creation/activation/deactivation, responder-unit creation, role authorization, CSRF enforcement, failed-login lockout, and audit logging are implemented.

## Module 3: OTP and emergency reporting

Implemented APIs:

- `GET /api/barangays`
- `POST /api/reports/otp/send`
- `POST /api/reports/otp/verify`
- `POST /api/reports`
- `GET /api/track/{trackingToken}`
- `POST /api/track/{trackingToken}/feedback`
- `GET /api/resident/incidents`
- `POST /api/admin/blacklisted-numbers`
- `DELETE /api/admin/blacklisted-numbers/{phone}`

Reporting behavior:

- Guest and resident reports accept incident type, description, GPS/pin/manual location, barangay, reporter details, and an optional photo.
- Guest mobile numbers require OTP verification.
- OTP codes expire after five minutes and permit five incorrect attempts.
- Verified devices are tied to their HMAC-normalized phone hash.
- Submission is limited to the configured reports-per-phone hourly setting.
- Blacklisted numbers are rejected.
- Possible duplicates are detected by incident type, configured radius, and time window.
- Duplicate matches remain suggestions; no incident is merged without dispatcher confirmation.
- Offline submissions use `client_report_id` UUID idempotency keys.
- Uploaded photos are resized to 1600 px and JPEG/WebP/PNG-compressed with GD.
- A private random tracking token is issued and stored only as a SHA-256 hash.
- SMS notifications use a provider abstraction with a mock/console provider by default.
- Tracking, feedback, and report actions are audited where applicable.

Example report:

```bash
curl -b cookies.txt -c cookies.txt -H "X-CSRF-Token: <token>" -H "Content-Type: application/json" \
  -d '{"type":"fire","description":"Smoke near a residence","phone":"09000000031","device_id":"phone-123","location_source":"gps","lat":10.2522,"lng":123.7800,"barangay_id":4,"is_panic":false}' \
  http://localhost:8080/api/reports
```

## Module 3 complete

Guest OTP verification, duplicate detection, resident report history, panic-report submission, photo compression, tracking tokens, guest tracking, feedback, SMS fallback logging, rate limits, and administrator number blacklisting are implemented.

## Module 4: Dispatcher verification and incident queue

Implemented APIs:

- `GET /api/dispatcher/incidents`
- `GET /api/dispatcher/incidents/{id}`
- `PUT /api/dispatcher/incidents/{id}/verification`
- `POST /api/dispatcher/incidents/{id}/contact-attempts`
- `POST /api/dispatcher/incidents/{id}/duplicate-action`
- `GET /api/dispatcher/alerts`
- `PUT /api/dispatcher/alerts/{id}/acknowledge`
- `GET /api/records/incidents`

Dispatcher behavior:

- Dispatchers and administrators can filter and prioritize the incident queue.
- Opening an incident records contact-detail access in the audit log.
- Reporters and contact attempts are visible only to authorized dispatch roles and administrators.
- Dispatchers can mark incidents Verified, Needs More Information, or Rejected.
- Verified incidents require priority and severity.
- Rejected incidents require a reason.
- Every contact attempt is stored with dispatcher, method, outcome, time, and notes.
- Status changes append immutable history records.
- Search and archive endpoints support operational filters.
- A dispatcher can merge a confirmed duplicate or dismiss a duplicate suggestion.
- Merging keeps all original report records and sets the newer incident as linked to the older primary incident.
- Open escalation alerts can be reviewed and acknowledged manually.

Example verification:

```bash
curl -b cookies.txt -H "X-CSRF-Token: <token>" -H "Content-Type: application/json" \
  -X PUT -d '{"verification":"verified","priority":"critical","severity":"severe","reason":"Caller confirmed flames and people inside"}' \
  http://localhost:8080/api/dispatcher/incidents/1/verification
```

## Module 4 complete

Dispatcher queue, incident detail view, verification, priority/severity classification, contact attempt logging, duplicate merge/dismiss, escalation alert listing/acknowledgment, and searchable incident records are implemented.

## Module 5: Dispatch and responder assignment

Implemented APIs:

- `GET /api/dispatcher/responders/availability`
- `GET /api/dispatcher/incidents/{id}/suggestions`
- `POST /api/dispatcher/incidents/{id}/assignments`
- `GET /api/responder/assignments`
- `PUT /api/responder/assignments/{id}/response`
- `PUT /api/responder/availability`

Dispatch behavior:

- Only Active responders in Active responder units are candidates.
- Nearest responder suggestions include estimated distance and ETA; assignments remain manual.
- A responder cannot receive a second live assignment.
- Assignment timeout defaults to 120 seconds and is configurable through `assign_timeout_sec`.
- Timed-out assignments change to `timed_out` and raise an escalation alert.
- Pending responders become available after timeout or decline.
- A decline requires a reason and creates a dispatcher/admin reassignment alert.
- Accepted assignments set the incident to `accepted` and the responder to `busy`.
- Responder availability can only be toggled Active or Inactive outside assignments.

Process assignment timeouts periodically:

```bash
C:\xampp\php\php.exe scripts\process_assignment_timeouts.php
```

Example assignment:

```bash
curl -b dispatcher-cookies.txt -H "X-CSRF-Token: <token>" -H "Content-Type: application/json" \
  -d '{"responder_id":1}' -X POST \
  http://localhost:8080/api/dispatcher/incidents/1/assignments
```

Example decline:

```bash
curl -b responder-cookies.txt -H "X-CSRF-Token: <token>" -H "Content-Type: application/json" \
  -d '{"action":"decline","reason":"Currently handling another emergency"}' -X PUT \
  http://localhost:8080/api/responder/assignments/1/response
```

## Module 5 complete

Live availability, distance/ETA suggestions, manual dispatch, accept/decline responses, mandatory decline reasons, reassignment alerts, assignment timeout processing, and responder assignment queues are implemented.

## Module 6: Responder coordination and live GPS

Implemented APIs:

- `PUT /api/responder/incidents/{id}/status`
- `POST /api/responder/incidents/{id}/location`
- `GET /api/incidents/{id}/live-location`
- `GET /api/incidents/{id}/live-stream`
- `POST /api/incidents/{id}/activities`
- `GET /api/track/{token}/live-location`
- `PUT /api/incidents/{id}/close`

Coordination behavior:

- Responders update En Route, On Scene, and Resolved.
- Accepted GPS sharing updates every 5–10 seconds from the browser.
- Server-side ping throttling defaults to 3 seconds and is configurable.
- Location updates are validated and stored with accuracy, heading, speed, and timestamps.
- Dispatcher/admin live-location access is server-authorized.
- Guest tracking access requires a valid private tracking token.
- Live tracking stops after resolved or closed status.
- Authorized users can receive a 30-second Server-Sent Events location stream; browser polling remains supported.
- Responders and authorized staff can document response activities.
- Resolution creates response documentation and notifies connected registered reporters plus SMS reporters.
- Only dispatchers and administrators can close resolved incidents.
- Location history can be purged through a retention script.

Process location retention:

```bash
C:\xampp\php\php.exe scripts\purge_location_history.php
```

Example GPS ping:

```bash
curl -b responder-cookies.txt -H "X-CSRF-Token: <token>" -H "Content-Type: application/json" \
  -d '{"lat":10.2431,"lng":123.7954,"accuracy_m":8,"heading":180,"speed_mps":12}' -X POST \
  http://localhost:8080/api/responder/incidents/1/location
```

Example status update:

```bash
curl -b responder-cookies.txt -H "X-CSRF-Token: <token>" -H "Content-Type: application/json" \
  -d '{"status":"on_scene","activity":"Responder arrived and established scene perimeter"}' -X PUT \
  http://localhost:8080/api/responder/incidents/1/status
```

## Module 6 complete

Responder status updates, GPS pings, live location authorization, live stream delivery, incident activities, SMS/in-app status notifications, resolution, incident closure, and location-history purging are implemented.

## Module 7: Notifications, records, analytics, and retention

Implemented APIs:

- `GET /api/notifications`
- `PUT /api/notifications/{id}/read`
- `GET /api/admin/dashboard`
- `GET /api/reports/incidents`
- `GET /api/reports/incidents?format=csv`
- `GET /api/reports/incidents?format=pdf`
- `GET /api/admin/audit-logs`
- `GET /api/admin/retention-settings`
- `PUT /api/admin/retention-settings/{key}`

Implemented behavior:

- Registered users can list and mark notifications as read.
- Analytics include incident totals, active/resolved/critical counts, type and barangay distributions, response time, decline rate, unit workload, feedback, and heat-map coordinates.
- CSV exports and print-ready browser PDF reports are available.
- Audit logs are visible only to administrators.
- Retention settings are configurable and privacy cleanup scripts are scheduled-ready.

Run privacy cleanup jobs:

```bash
C:\xampp\php\php.exe scripts\mask_reporter_phones.php
C:\xampp\php\php.exe scripts\purge_location_history.php
C:\xampp\php\php.exe scripts\process_assignment_timeouts.php
```

## Module 7 complete

Notifications, analytics, reports, exports, audit viewing, retention settings, and privacy cleanup jobs are implemented.

## Module 8: React PWA interface

The mobile-first React PWA is in `frontend/`.

```bash
cd frontend
npm install
npm run dev
```

Vite runs on `http://localhost:5173` and proxies `/api` to `http://localhost:8080`.

Implemented screens:

- Public emergency reporting and guest OTP controls
- Offline report queue through IndexedDB
- Private guest tracking with live Leaflet map updates
- Resident report history
- Login and registration
- Dispatcher queue, alerts, live map, and availability board
- Responder assignments, accept/decline, status, and GPS controls
- Administrator metrics and account overview
- English/Cebuano toggle
- PWA manifest and service worker shell
- Leaflet/OpenStreetMap map

The current environment does not expose `npm` on PowerShell `PATH`. Install Node.js/npm and run the frontend build with:

```bash
cd frontend
npm install
npm run build
npm run preview
```

## Module 8 complete

The mobile-first PWA structure, role screens, shared API client, protected routes, offline queue, Leaflet mapping, and emergency UI shell are implemented.

## Module 9: SQL finalization and deployment setup

### SQL setup

PostgreSQL 14 or newer is required because the audit log uses hash chaining, advisory locks, JSONB, and SQL functions.

```powershell
psql -d sagipalert -f server/db/migrations/001_schema.sql
psql -d sagipalert -f server/db/migrations/002_security.sql
psql -d sagipalert -f server/db/seeds/001_seed.sql
C:\xampp\php\php.exe scripts\health_check.php
```

Verify the audit chain:

```powershell
psql -d sagipalert -c "SELECT verify_audit_chain();"
```

The demo seed is for development only. Replace fake responder units and approximate barangay coordinates with verified data before production use.

### XAMPP setup

1. Copy `.env.example` to `.env`.
2. Set `APP_KEY` to at least 32 random characters.
3. Set the PostgreSQL application-role credentials.
4. Set `APP_URL` to the public HTTPS origin.
5. Set `CORS_ALLOWED_ORIGINS` to the PWA origin, for example `http://localhost:5173`.
6. Enable Apache `rewrite_module` and `headers_module`.
7. Configure `deploy/apache-sagipalert.conf` or set `public/` as the document root.
8. Run `C:\xampp\php\php.exe scripts\setup_xampp.ps1 -SkipDatabase`.

### PHP server

```powershell
C:\xampp\php\php.exe -S 127.0.0.1:8080 -t public public/index.php
```

### React PWA server

```powershell
cd frontend
npm install
npm run dev
npm run build
```

The PWA is installable from HTTPS origins. Local Vite HTTP is suitable only for development.

### HTTPS production

- Configure Apache or a reverse proxy with a valid TLS certificate.
- Force HTTP to HTTPS.
- Keep `.env`, migrations, seeds, and `storage/` outside public document roots.
- Set `secure=true` cookies through HTTPS.
- Restrict CORS to exact SagipAlert origins.
- Back up PostgreSQL and uploaded photos using encrypted storage.
- Do not log full tracking tokens or OTP values.

### Scheduled Windows tasks

Follow `deploy/windows-scheduled-tasks.md` for:

- Assignment timeout processing every minute
- Location-history purging daily
- Reporter-phone masking daily
- Health checks every five minutes

### SMS providers

`SMS_PROVIDER=console` is the default mock provider. Provider integration instructions are in `deploy/sms-provider.md`.

### Smoke test

```powershell
.\tests\smoke_test.ps1 -BaseUrl http://127.0.0.1:8080
C:\xampp\php\php.exe scripts\health_check.php
```

## Module 9 complete

PostgreSQL setup, XAMPP deployment, PWA build/development configuration, Apache security guidance, HTTPS guidance, scheduled jobs, SMS provider integration notes, health checks, and smoke testing are implemented.

## Module 10: Test checklist and final verification

The complete manual test checklist is in `tests/TEST_CHECKLIST.md`.

Run database smoke tests:

```powershell
C:\xampp\php\php.exe tests\api_smoke_test.php
C:\xampp\php\php.exe tests\privacy_retention_test.php
C:\xampp\php\php.exe scripts\health_check.php
.\tests\smoke_test.ps1 -BaseUrl http://127.0.0.1:8080
```

Run PHP syntax validation:

```powershell
Get-ChildItem -Recurse -Filter *.php | ForEach-Object { & C:\xampp\php\php.exe -l $_.FullName }
```

### Final implementation status

Implemented modules include:

- PostgreSQL schema and seeded reference data
- PHP API foundation and secure sessions
- Authentication and role authorization
- Guest OTP reporting and tracking
- Incident verification and duplicate linking
- Manual dispatch and assignment
- Responder accept/decline and availability
- GPS update storage and live tracking endpoints
- Status lifecycle, activities, feedback, and resolution
- Notifications and console SMS abstraction
- Analytics, CSV/PDF reporting, audit logs, and retention controls
- React PWA role screens and offline queue
- Deployment, scheduling, and smoke-test guidance

### Known production requirements

- PostgreSQL must be running and the `.env` database credentials must belong to the application role.
- The 18 seeded barangays must be reconciled against the official current Minglanilla list before production.
- Approximate seed coordinates must be replaced with verified barangay coordinates.
- A production SMS provider must implement the SMS provider interface.
- Real Socket.IO/WebSockets can be added behind the existing location APIs when a WebSocket broker is available.
- PWA installation and browser Geolocation require HTTPS or approved localhost development.
- The application supports digital coordination only and must not be represented as rescue or dispatch authority.

## Module 10 complete

Manual role/module test coverage, database smoke tests, privacy setting tests, and final verification instructions are implemented.

## Final PWA completion enhancements

The PWA now includes:

- Persistent browser device identifiers for guest OTP verification
- OTP gating before guest report submission
- One-tap panic state with GPS capture
- Clear offline queued-report status
- Guest tracking feedback submission after resolution
- Dispatcher assessment controls for priority and severity
- Manual responder assignment confirmation in the dispatcher screen
- Shared English/Cebuano label support for key public-reporting actions
- Print-ready incident report export support
- Production-build output in `frontend/dist`

Verified runtime services:

```text
React PWA: http://127.0.0.1:5173
PHP API:   http://127.0.0.1:8080
PostgreSQL: postgresql-x64-18 on port 5432
```

Demo administrator:

```text
admin@sagipalert.test
ChangeMe!2026
```

## Final production boundary

SagipAlert is a working development prototype. Before real operational deployment:

- Confirm the official Minglanilla barangay list and coordinates.
- Replace mock barangay/unit phone and location data with verified operational information.
- Configure a production SMS provider and HTTPS domain.
- Replace console SMS delivery with Semaphore, Twilio, or Infobip implementation.
- Deploy behind HTTPS and a production reverse proxy.
- Configure scheduled jobs with the Windows Task Scheduler.
- Complete legal/privacy and Philippine Data Privacy Act review.
- Conduct physical-device GPS, offline queue, and role-based access testing.
- Add production WebSocket infrastructure if sub-second real-time delivery is required.

The system is designed for digital coordination and must not be described as replacing trained emergency responders or emergency hotlines.

## Capstone workflow verification

Executable demonstrations:

```powershell
Set-ExecutionPolicy -Scope Process Bypass -Force
.\tests\capstone_e2e_test.ps1
.\tests\decline_reassign_test.ps1
.\tests\duplicate_detection_test.ps1
C:\xampp\php\php.exe scripts\health_check.php
C:\xampp\php\php.exe tests\api_smoke_test.php
C:\xampp\php\php.exe tests\privacy_retention_test.php
```

Validated workflows:

- Guest OTP issue and verification
- Guest emergency report creation and private tracking lookup
- Dispatcher login and incident verification/classification
- Manual responder assignment
- Responder login and assignment acceptance
- En Route, On Scene, GPS ping, and Resolved transitions
- Live tracking shutdown after resolution
- Guest resolved-feedback submission
- Responder decline with mandatory reason
- Escalation alert creation and manual reassignment
- Possible duplicate detection
- Confirmed duplicate merge
- Resolved incident closure
- PostgreSQL audit chain integrity
- PWA production build

Latest verification result:

```text
PHP syntax: passed
PWA build: passed
Database health: passed
Audit chain: intact
Guest-to-resolution: passed
Decline/reassignment: passed
Duplicate detection: passed
Duplicate merge: passed
```

This is a functioning capstone prototype, not an operational emergency dispatch authority. Final deployment still requires verified real responder identities, barangay data, HTTPS, production SMS credentials, real-device GPS testing, backups, and legal/privacy review.

## Completed realtime and export integrations

### Socket.IO realtime tracking

A dedicated authorized Socket.IO server is included at `server/realtime/`.

```powershell
Set-Location server/realtime
npm install
$env:APP_KEY='your-app-key'
$env:REALTIME_PUBLISH_SECRET='your-app-key'
$env:CORS_ALLOWED_ORIGINS='http://127.0.0.1:5173'
$env:REALTIME_PORT='9090'
npm start
```

Set `WEBSOCKET_ENABLED=true`, `WEBSOCKET_URL=http://127.0.0.1:9090`, and `REALTIME_PUBLISH_SECRET` in `.env`. PHP publishes location/status events only after server-authorized incident updates. Realtime room joins require an HMAC room token returned by authenticated/valid tracking APIs.

### PDF report export

The `format=pdf` report endpoint now returns a dependency-free downloadable PDF document:

```text
/api/reports/incidents?format=pdf
```

CSV export remains available through `format=csv`.

### Production SMS providers

Set `SMS_PROVIDER` to `console`, `semaphore`, `twilio`, or `infobip`.

Semaphore variables:

```dotenv
SMS_PROVIDER=semaphore
SMS_API_KEY=
SMS_SENDER_NAME=SagipAlert
SEMAPHORE_API_URL=https://semaphore.co/api/v4/messages
```

Twilio variables:

```dotenv
SMS_PROVIDER=twilio
TWILIO_ACCOUNT_SID=
TWILIO_AUTH_TOKEN=
TWILIO_FROM_NUMBER=
```

Infobip variables:

```dotenv
SMS_PROVIDER=infobip
INFOBIP_BASE_URL=https://your-base-url.api.infobip.com
INFOBIP_API_KEY=
INFOBIP_FROM_NAME=SagipAlert
```

SMS delivery status and provider references are logged in `sms_logs`.
