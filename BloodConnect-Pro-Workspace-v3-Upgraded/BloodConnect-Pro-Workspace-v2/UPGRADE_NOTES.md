# BloodConnect Pro v2 – hardening update

## Changes made
- Added session-bound CSRF tokens to all POST requests and wired the frontend to request/send them.
- Hardened PHP session settings and added baseline response security headers.
- Added a session-scoped login attempt throttle (8 failed attempts per 15-minute session window).
- Disabled fictional demo records by default; removed the pre-populated SQLite database from the package.
- Added a CLI-only first-admin bootstrap script with a 12-character minimum password.
- Removed hard-coded sample Pune hospitals from the map so sample facilities are not represented as real services.
- Filtered critical request notifications to donors in the same city and prevented unavailable donors from accepting requests.
- Hid requester names from users who do not own/manage the request.
- Added Apache access restrictions for database, include and C source directories.
- Expanded deployment, clinical-safety and operational-readiness guidance in README.md.

## Verification performed
- PHP syntax checks for all PHP files.
- JavaScript syntax check for the frontend application.
- SQLite schema execution and integrity validation using Python's SQLite runtime.

## Not verified here
The current build environment does not have PHP's `pdo_sqlite` extension, so a full PHP-to-SQLite HTTP integration test could not be run in this environment. Run the included health check and complete the local test checklist on XAMPP before using it.

## Important
This is still a coordination prototype. It is not a licensed blood bank, medical eligibility system, compatibility-testing system, hospital inventory source, emergency dispatch service, or government-approved product. Do not put real patient/donor data into it or launch publicly until the operational, legal, clinical, privacy and security checks in README.md are completed.
