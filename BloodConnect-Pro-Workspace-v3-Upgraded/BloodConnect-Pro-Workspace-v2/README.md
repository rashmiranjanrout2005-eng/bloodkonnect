# BloodConnect

BloodConnect is a responsive blood-donation coordination app with a PHP REST API and persistent SQLite database. It includes donor/requester/staff/admin roles, emergency matching, contact privacy, FEFO blood-bank inventory, camp registrations and digital passes, notifications, and an OpenStreetMap view.

## Run on XAMPP

1. Copy `BloodConnect-Pro-Workspace-v2` into `D:\Xampp\htdocs\` (or use the existing location).
2. Start Apache in the XAMPP Control Panel. Enable `pdo_sqlite` in the active PHP configuration if it is not already enabled.
3. Open `http://localhost/BloodConnect-Pro-Workspace-v2/frontend/`.
4. The first API request creates `backend/data/bloodconnect.sqlite` and applies `backend/database/schema.sql`. Demo seed data is disabled by default. For local evaluation only, add `SetEnv BLOODCONNECT_DEMO_MODE 1` to Apache's `httpd.conf` before the first database initialization, restart Apache, and use the demo credentials below. Remove that setting and delete the local demo database before creating a non-demo environment. PHP does not automatically read `.env` files. Keep Apache's `.htaccess` protection enabled for `backend/data`, `backend/database`, `backend/include` and `backend/src`.

The database persists through page reloads and Apache restarts. To reset the local demo, stop Apache, remove only `backend/data/bloodconnect.sqlite`, and start Apache again; the next API request reseeds it. Never use demo data or credentials in a public deployment. For a fresh non-demo installation, create the first administrator from a terminal with `D:\Xampp\php\php.exe backend\tools\create_admin.php` (run from the project root); this script refuses to create a second admin. If using another XAMPP folder, adjust the PHP executable path.

## Demo accounts

Only when `BLOODCONNECT_DEMO_MODE=1` is enabled before first database creation, demo accounts use `demo1234`:

| Role | Email |
| --- | --- |
| Donor | `donor@bloodconnect.test` |
| Requester | `requester@bloodconnect.test` |
| Blood bank staff | `staff@bloodconnect.test` |
| Admin | `admin@bloodconnect.test` |

Donor accounts can accept compatible open requests and toggle their availability. Requesters can create requests and mark their own requests fulfilled. Staff can manage stock, publish camps, verify passes, and fulfill requests. Admins can also grant roles. Public sign-up is limited to donor/requester roles; staff/admin access is granted by an admin.

## Main workflows

- **Donors:** sign up with blood group, age, city/area and phone; optionally share browser coordinates; manage availability; view a server-enforced 90-day whole-blood cooldown and private donation history.
- **Requests:** publish routine, urgent or critical requests; ABO/Rh-compatible, eligible donors are ranked by distance where coordinates exist. A donor must accept before requester contact details are returned. Critical requests create persisted in-app notifications for eligible compatible donors; dashboard and request states refresh every 20 seconds while the page is visible.
- **Inventory:** staff receive batches and issue stock by group/component. Issuing is transactional and FEFO-ordered; expired batches are excluded and recorded in the audit history.
- **Camps:** staff publish camps; signed-in attendees reserve a slot and receive a QR digital pass. Staff scan/enter the pass code to verify and check in.
- **Map and guide:** Leaflet/OpenStreetMap shows facilities and camps; authorized requesters can filter for compatible donor areas, shown as rounded neighborhood-level aggregates. Location is optional, routes open in OpenStreetMap, and exact donor coordinates are never exposed. The guide includes donation basics and a simplified red-cell compatibility matrix.

## Backend API

The API is `backend/api/index.php?route=<endpoint>`. It uses PHP sessions, PDO SQLite, password hashing, role checks and JSON request/response bodies. Key routes include:

| Route | Methods | Access |
| --- | --- | --- |
| `auth/signup`, `auth/login`, `auth/logout`, `auth/me`, `auth/switch-role` | POST/GET | Public or signed in |
| `dashboard`, `requests`, `inventory`, `camps`, `map` | GET | Public data; private fields are filtered |
| `requests`, `requests/respond`, `requests/fulfill`, `matches` | POST/GET | Role and ownership checked |
| `donor/profile`, `donor/availability`, `donor/donation` | GET/POST | Donor |
| `inventory/add`, `inventory/issue` | POST | Staff/admin |
| `camps`, `camps/book`, `camps/verify` | POST | Staff/admin, signed-in attendee |
| `notifications`, `notifications/read` | GET/POST | Signed-in user |
| `admin/grant-role` | POST | Admin |

SQLite is the default and needs no database server. Set `BLOODCONNECT_DB_PATH` in the Apache/PHP environment to choose another writable database path. `backend/.env.example` lists supported deployment settings; PHP does not load `.env` files automatically. Configure alert-provider credentials only in the server environment. A production SMS/email/push adapter can be attached to the critical-request/acceptance notification hooks; the local app uses the persisted in-app notification center.

## Capacitor / Android

The static frontend is configured as the Capacitor `webDir`. From the project root:

```powershell
npm install
npm run android:add
npm run android:sync
npm run android:open
```

Before packaging, point `window.BLOODCONNECT_API_URL` in `frontend/assets/js/app.js` to the deployed HTTPS API base, including its route query prefix, for example `https://api.example.org/backend/api/index.php?route=`. Configure the backend's `BLOODCONNECT_ALLOWED_ORIGIN` to the Capacitor origin and use HTTPS with `BLOODCONNECT_COOKIE_SAMESITE=None` for a cross-origin mobile API. Do not use wildcard credentialed CORS. Ensure the API host, database directory and session storage are durable.

## Project layout

```text
frontend/
  index.html
  assets/css/style.css
  assets/js/app.js
backend/
  api/index.php
  database/schema.sql
  database/seed.php
  data/.htaccess
  .env.example
capacitor.config.ts
package.json
```

The C DSA simulator from the original capstone is still in `backend/src/`; it is not used as the app's persistence/API layer.


## Real-world deployment and safety boundary

This repository is a functional coordination prototype, not a certified blood-bank, hospital, diagnostic, or emergency-dispatch system. It must not make clinical decisions or promise that blood is available. A request or donor match is a lead for human verification; hospitals/blood banks must confirm blood group, component, compatibility testing, donor eligibility, stock, expiry, and release under their own licensed procedures. In a life-threatening situation, users must contact emergency services and a licensed hospital/blood bank directly rather than wait for an app notification.

Before any public pilot:

1. Deploy only on HTTPS with a durable database, automated encrypted backups, tested restore, monitoring and a named incident contact.
2. Configure a trusted exact CORS origin only if frontend and API are separate. Keep session cookies secure, HttpOnly and SameSite appropriate to the deployment. CSRF protection is enabled for all POST routes.
3. Create the first administrator through the CLI setup script; remove or deny web access to setup tools afterwards. Do not enable demo seed data.
4. Replace demo content with facilities and camps verified by the responsible hospital/blood-bank staff. Do not advertise unverified donor counts or stock as confirmed availability.
5. Add organization onboarding, staff identity checks, donor consent and verification, privacy notice, retention/deletion process, access audit review, grievance contact and incident response before collecting real personal data.
6. Obtain legal, clinical, data-protection and institutional review for the operating jurisdiction. Confirm applicable Indian blood-bank, donor, health-data, consumer and emergency-service requirements with qualified authorities.
7. Configure and test a real SMS/email/push provider, delivery failures, retries, opt-outs and abuse controls. In-app notifications alone are not emergency alerts.
8. Run security testing, dependency review, load testing and end-to-end tests with synthetic data. Never test with real patient or donor information.

### Current known limitations

- The app does not verify a donor's identity, medical fitness, blood group, hospital authorization, or real-time stock.
- No external SMS/email/push gateway is configured by default.
- No hospital/facility verification workflow or regulatory approval is included. The map now avoids presenting hard-coded sample hospitals as real facilities; only staff-entered camp records are displayed.
- Demo seed records, when deliberately enabled for local evaluation, are fictional and must be deleted before any real-data use.
- The built-in login throttle is session-scoped and is not a substitute for a production-wide rate limiter/WAF.
- The included SQLite setup is suitable for local evaluation and a small controlled pilot only after operational review; assess a managed database for multi-instance production.
