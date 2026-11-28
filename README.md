# RentFlow

RentFlow is a rental-management application with a Laravel API in `backend/` and a React/Vite client in `frontend/`.

## Local development

Use XAMPP for MySQL/MariaDB, PHP 8.2 or newer, Composer, and Node.js. Configure `backend/.env` to use the local MySQL database `rentflow_db`, import the project database if available, then run only pending additive migrations with `php artisan migrate`. Do not use `migrate:fresh` on an existing database.

Run the API and frontend in separate terminals:

```powershell
Set-Location C:\xampp\htdocs\RentFlow\backend
php artisan serve
```

```powershell
Set-Location C:\xampp\htdocs\RentFlow\frontend
npm install
npm run dev
```

The frontend's development proxy expects Laravel at `http://127.0.0.1:8000`; Vite serves the client at `http://127.0.0.1:5173`.

## Calendar system date and rent reminders

The landlord Calendar's RentFlow system date is stored once in `system_settings`, so it is global across landlords. Saving a date runs rent charge generation and reminder synchronization system-wide; the displayed Calendar rent and move events remain limited to the signed-in landlord. Future dates generate real unpaid monthly bills for active rentals from move-in through the selected month, then use the normal reminder stages and idempotency rules. Tenants can open a generated bill from Notifications or the dashboard Reminders panel and pay it through Payments; the reminder resolves after the full bill is verified.

The Calendar asks for confirmation before saving a future date because the run creates real charges and notifications. Test-generated future charges are tagged with `generated_by_date_test`; saving an earlier date, including Reset to today, removes only tagged unpaid charges after that date that have no payment or advance allocation, and supersedes their reminders. Normal daily-job charges, paid charges, and charges with any payment or allocation are retained. Apply the additive migration `2026_11_26_000001_add_generated_by_date_test_to_rent_charges.php` with `php artisan migrate`.

All roles use the same login page at `/login`. `/admin/login` redirects to it; administrators sign in with their administrator account and are routed to the administrator workspace based on their role.

## Background refresh behavior

The React client uses a shared silent background-refresh scheduler. Landlord and tenant dashboards refresh mutable status, reminder, announcement, and notification data every 60 seconds. Tenant Payments, My Rental, Payment History, and the landlord Payment Report refresh every 30 seconds only while a payment submission is pending verification. Other pages do not poll. Refreshes pause while the tab is hidden, a dialog is open, a form has unsaved changes, or a mutating request is in progress. Unchanged responses do not update resource state, and background failures preserve the last good data without logging the user out. Restart the Vite development server after changing its watcher exclusions in `frontend/vite.config.js`.

RentFlow uses one server-side login session per browser profile. Signing in as another role in the same profile replaces the prior login; use two different browsers or a private window to test multiple roles at once. The local Sanctum setup accepts both `http://localhost:5173` and `http://127.0.0.1:5173`; the Vite proxy forwards API and Sanctum requests to Laravel on port 8000.

If an authenticated request discovers that its session has ended or been replaced, RentFlow clears the client-side account state and returns to `/login`. Log in again to continue.

## Invitation codes

Landlords create an invitation from a rental record and provide the code to the tenant. Codes do not expire. An unused code can be revoked or replaced, and a code becomes unusable after registration. Invitation codes are stored as hashes and are shown only when issued or reissued.

## Advance and security deposit

When a landlord registers a tenant without collecting Advance & Deposit, they choose **Pay later** or **Waived**. Pay later is the default and records the room's monthly rent as the required advance and security deposit while recording no receipt. Waived keeps both requirements at zero. The initial payment still must exactly match the categories actually collected.

A Pay later tenant remains in `move_in_pending` after registration until the required security deposit has been received and verified. They can access rental and payment pages and submit exact payments for Advance, Deposit, and an unpaid Monthly Bill. Move-in cannot be completed before the deposit is verified. After the deposit is verified, the landlord completes move-in from Tenant Management; existing payment, capacity, room availability, and one-time move-in checks still apply. Some tenant actions that require an active rental remain unavailable while move-in is pending.

Landlords can use **Set advance & deposit required** on an eligible pending or active rental to set each requirement to at least the monthly rent and at least the verified amount already received. This action is owner-scoped, synchronized with the advance and deposit ledgers, and audit-logged. The tenant's Payments, My Rental, and dashboard views show current due amounts.

## Remember Me

The login checkbox applies to administrator, landlord, and tenant accounts:

- When checked, Laravel issues an encrypted remember cookie that is valid for 30 days. It can restore the account after the ordinary session expires or the browser is restarted.
- When unchecked, sign-in uses the normal session settings from `SESSION_LIFETIME` and `SESSION_EXPIRE_ON_CLOSE`.
- Remember cookies are scoped to the host used at sign-in, so `localhost` and `127.0.0.1` have separate cookies. Use the same host on the next visit.
- After a successful remembered login, RentFlow stores only the username/email identifier in localStorage and prefills it next time. A later successful login with Remember me off removes that identifier.
- Logging out or changing a password rotates the server-side remember token, invalidating previously issued remember cookies. Changing a password also signs out the current device.
- Passwords and authentication tokens are not stored in browser local storage or session storage.

The password can be changed from the account profile page. The current password is required, and the account must sign in again after a successful change.

## Forgot and reset password

Administrators, landlords, and tenants can request a password reset from the login page using their username or email. The API returns the same message for matching and non-matching accounts, skips deactivated accounts, and limits requests by both IP and account. Reset tokens are stored as hashes, expire after 60 minutes, and are single-use; a new request replaces an earlier token. A successful reset signs out existing sessions, revokes remembered sign-ins, clears any forced password change, and is recorded in the activity log.

The email link opens the frontend `/reset-password` page. Set `FRONTEND_URL` in `backend/.env` to the frontend's public URL. For local development, `MAIL_MAILER=log` writes the message and reset link to `backend/storage/logs/laravel.log`.

To use Gmail SMTP later, create a Google App Password for the sending account and configure the mail values in `backend/.env` (never commit the app password):

```dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=your-sender@gmail.com
MAIL_PASSWORD=your-google-app-password
MAIL_FROM_ADDRESS=your-sender@gmail.com
MAIL_FROM_NAME="${APP_NAME}"
```

After changing environment configuration on a deployed server, refresh Laravel's configuration cache as part of deployment.

## Administrator account access

The administrator User Management page supports searching and filtering account records, editing name, username, email, and contact number, and activating or deactivating accounts. Account roles cannot be changed from this page. Tenant detail views include the registration information already visible to administrators, but do not expose credentials, invitation-code hashes, or financial records.

An administrator password reset generates a temporary password that is returned once and shown in a one-time dialog. The user's existing sessions and remembered sign-ins are revoked, and the user must choose a new password before using the application. The temporary password is not written to the audit log.

User Privileges stores role defaults in the existing permission catalog and applies them through API middleware. Existing user-specific permission grants remain effective. Administrator access to User Management and User Privileges cannot be removed, and administrator access to tenant financial data is prohibited. Changes to accounts, password resets, role defaults, and account status are audited.

The administrator dashboard is separate from these six management pages: **User Management**, **User Privileges**, **Activity Logs**, **Database Backup & Restore**, **System Settings**, and **Announcements**. Tenant registration records are available from the tenant's **View Info** action and show registration/contact and rental information only; they do not expose tenant payments, receipts, balances, advances, or deposits.

## System announcements

Administrators can create, edit, archive, and delete system announcements from **Announcements**. Each notice targets everyone, all landlords, or all tenants, and may have optional start and end dates interpreted in Asia/Manila. Active notices within their date range are listed on the appropriate landlord and tenant dashboards. Inactive, archived, future, and expired notices are not shown there.

Management endpoints use the `announcements.publish.global` permission in User Privileges, whose default is administrator-only. An additive migration ensures its catalog row exists without overwriting existing permission settings. System announcement changes are written to the activity log. These notices use the existing announcements table and remain separate from landlord-to-tenant announcements and their recipient/read tracking.

## Database Backup & Restore

Administrators can create and manage full MySQL/MariaDB backups from **Database Backup & Restore**. Backup files are stored under `backend/storage/app/private/backups`; the API only serves and deletes files whose recorded path resolves inside that directory. Each backup records its size and SHA-256 digest.

The configured database connection is used by default. `BACKUP_DB_CONNECTION` may select another configured MySQL/MariaDB connection. `MYSQLDUMP_PATH` and `MYSQL_PATH` can point to the respective client executables; on Windows, the defaults are `C:\xampp\mysql\bin\mysqldump.exe` and `C:\xampp\mysql\bin\mysql.exe`. Client credentials are supplied through a temporary MySQL option file, not command-line arguments, and the file is removed after the process completes.

A restore is available only for a recorded backup, requires typing the exact configured database name, verifies the SHA-256 digest, and first creates an automatic pre-restore backup. If that backup cannot be completed, the restore is not run. Restore attempts and outcomes are recorded in the existing restore-log and activity-log tables.

## System Settings

Administrators can manage the system name, support email, default rent due day, reminder lead days, and landlord inactivity warning/grace/deactivation settings. Values are validated and saved in the existing `system_settings` table. The saved Asia/Manila system date is shown here and can be reset to today; that reset synchronizes scheduled reminders. The inactivity test-mode simulator is available on this page and does not change accounts or the saved system date.

## Landlord inactivity and account recovery

RentFlow measures landlord inactivity from the latest successful login or authenticated landlord API activity, falling back to the account registration date. The warning threshold defaults to one year and remains configurable in System Settings. When reached, RentFlow sends an in-app notification and a RentFlow-styled email with the deactivation deadline in Asia/Manila (`MM/DD/YYYY`). The warning is sent once for each inactivity period.

The grace period defaults to 30 days and is configurable from 7 to 90 days. A landlord login or authenticated landlord activity clears the warning and grace period. Automatic deactivation is disabled by default; `LANDLORD_INACTIVITY_DEACTIVATION_ENABLED=false` supplies the default, and an administrator must explicitly enable the System Settings option before the scheduled command can deactivate an account. Deactivation changes account status only and preserves landlord, tenant, rental, and payment history. Tenants with a deactivated landlord see an account-status notice on their dashboard.

An eligible landlord deactivated for inactivity can use **Reactivate my account** on the login screen. The request response is generic and throttled by account and IP. A one-time hashed token is emailed, expires after 24 hours, and is not available for accounts deactivated manually by an administrator. Administrators can review warning date, stage, and remaining days in **User Management → Inactive Landlords**, then reactivate an account or extend its grace period; these actions are audited.

The System Settings Test Mode can simulate the warning, grace, deactivation, and recovery stages, or evaluate a selected date. It is read-only and does not change real account data, send notifications, or send email. For local email testing, set `MAIL_MAILER=log`; warning and reactivation emails will appear in `backend/storage/logs/laravel.log`.

The additive migration adds landlord activity/lifecycle fields and a dedicated `landlord_recovery_tokens` table. It does not remove or rewrite existing account or rental data. The scheduler runs `rentflow:landlords:update-inactivity` daily at 00:05 Asia/Manila; run `php artisan schedule:run` from the Laravel scheduler, or invoke `php artisan rentflow:landlords:update-inactivity` directly for a controlled check. To test safely, use Test Mode or run `php artisan test --filter=LandlordInactivity`; feature tests use SQLite in-memory and do not target `rentflow_db`.

## Automated test status

The latest recorded backend suite contains **125 passing tests and 1,662 assertions**. Tests use SQLite in-memory as configured in `backend/phpunit.xml`; they do not run against `rentflow_db`. Run `php artisan test` from `backend/`, and run `npm run lint` and `npm run build` from `frontend/`.


## Option F branded print and PDF exports

Printable documents use the shared Option F layout in the frontend. Print renders the document in an off-screen iframe in the current tab and calls the browser print dialog. Save PDF downloads the jsPDF file without opening a print view. Both use A4, 16 mm margins, landscape at seven or more columns, the existing RentFlow logo, embedded Arial fonts, Manila timestamps, branded summary cards, table headers, colored text badges, totals, signatures, and page numbering. Payment Report columns use the 6/11/9/6/19/8/15/14/12 percent reference widths. Receipts are available only for verified payments. Registration records omit invitation codes, passwords, and hashes. Tenant Payment History is built from the authenticated tenant-only payment API.

Printable documents: landlord Payment Report; all four Records report choices (Tenant Record, All Payment Record, Individual Record, Move-out Settlements) and a selected individual tenant record; individual move-out settlement statements; the landlord View Info Tenant Registration Record; tenant Payment History; and verified-payment receipts on landlord and tenant payment-history screens. The source reference is docs/print-reference/option-f-payment-report.html.

Run npm run test:reports for layout and pagination helpers. Headless HTML comparison was rendered; Edge headless PDF viewer produced a blank raster for the generated jsPDF sample, so no PDF visual match is claimed. The generated PDF text and page count were inspected instead. The real signed-in application click flow still needs manual browser QA.

