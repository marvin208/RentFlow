# RentFlow updates — 2026-11-24

## Batch A — Payments

Added authenticated receipt viewing for the owning landlord and tenant, payment reference details and duplicate-reference warnings, and payment allocation support for monthly rent, advance, and security-deposit combinations. Cash payments record their actual received date. Existing payment records remain separate; the exact-match advance-payment rule was preserved.

Files changed: `backend/app/Http/Controllers/Api/FinancialController.php`, `backend/app/Http/Controllers/Api/PrivateFileController.php`, `frontend/src/pages/CorePages.jsx`, `backend/tests/Feature/RentFlowWorkflowTest.php`.

Migration: none. Verification recorded at batch completion: `php artisan test` **PASSED** (63 tests / 801 assertions); `npm run build` **PASSED** with a chunk-size warning. The initial `npm run lint` **FAILED** on two `react-hooks/set-state-in-effect` findings in `CorePages.jsx`; these were addressed before later batch verification. Browser testing was not performed.

## Batch B — Move-out settlement records and reports

Move-out settlements retain the original advance and deposit, applied advance, categorized deductions, and refund amounts in existing ledger/settlement records. Landlord Reports includes move-out settlement reporting with date, tenant, and room filters and print/PDF support. No new table was required.

Files changed: `backend/app/Http/Controllers/Api/RentalController.php`, `backend/app/Http/Controllers/Api/ReportController.php`, `frontend/src/pages/CorePages.jsx`, `backend/tests/Feature/RentFlowWorkflowTest.php`.

Migration: none. A separate batch-specific test-count summary was not retained; later suite milestones include the workflow feature tests. Browser testing was not performed.

## Batch C — Remember Me and tenant registration information

Remember Me works for all roles with a 30-day persistent cookie; unchecked login uses the normal session settings. Logout and password changes invalidate remembered sign-ins. Administrators can review tenant registration information through an admin-only view that excludes tenant financial and credential data. The landlord's View Info flow is owner-scoped and redacts invitation secrets.

Files changed: `backend/app/Http/Controllers/Api/AuthController.php`, `backend/app/Http/Controllers/Api/AdminController.php`, `backend/app/Http/Controllers/Api/ProfileController.php`, `backend/app/Http/Controllers/Api/RentalController.php`, `backend/config/auth.php`, `backend/routes/api.php`, `backend/tests/Feature/RentFlowWorkflowTest.php`, `backend/tests/Feature/UnifiedAuthenticationTest.php`, `frontend/src/pages/AdminPages.jsx`, `frontend/src/pages/CorePages.jsx`, `frontend/src/utils/reportExport.js`, `README.md`.

Migration: none. Verification at Batch C: `php artisan test` **PASSED** (71 tests / 889 assertions), `npm run lint` **PASSED**, and `npm run build` **PASSED** with a chunk-size warning. Browser testing was not performed.

## Batch D Part 1 — User Management, User Privileges, Activity Logs

Added administrator account management, role-based permission defaults, account status/password controls, and activity-log views. Existing administrator, landlord, and tenant navigation was kept role-scoped.

Files changed: `README.md`, `backend/app/Http/Controllers/Api/AdminController.php`, `backend/app/Http/Controllers/Api/AuthController.php`, `backend/app/Http/Controllers/Api/ProfileController.php`, `backend/app/Models/AdminProfile.php`, `backend/app/Models/User.php`, `backend/app/Http/Middleware/EnsurePermission.php`, `backend/app/Http/Middleware/EnsurePasswordChangeComplete.php`, `backend/bootstrap/app.php`, `backend/database/seeders/PermissionCatalogSeeder.php`, `backend/routes/api.php`, `backend/tests/Feature/AdminManagementTest.php`, `frontend/src/App.jsx`, `frontend/src/app/RequireRole.jsx`, `frontend/src/layouts/DashboardLayout.jsx`, `frontend/src/pages/AdminPages.jsx`, `frontend/src/pages/AuthPages.jsx`.

Migrations: `2026_11_24_000001_add_account_management_fields.php` and `2026_11_24_000002_add_role_defaults_to_permission_catalog.php` (additive).

Verification: `php artisan test` **PASSED** (78 tests / 976 assertions), `npm run lint` **PASSED**, and `npm run build` **PASSED** with a chunk-size warning. Browser testing was not performed.

## Batch D Part 2

Implemented administrator-only database backup and restore, and replaced the placeholder System Settings page with validated RentFlow settings. Backup files use the private local disk under `storage/app/private/backups`; restore requires an exact database-name confirmation, a verified SHA-256, and a successful automatic pre-restore backup. MySQL client calls use Symfony Process argument arrays and a temporary option file for credentials.

The existing inactivity simulator is embedded in System Settings. Saved reminder lead days and landlord inactivity settings now drive scheduling and status evaluation; the saved default rent due day applies to new rentals after settings are saved. Resetting the saved system date synchronizes reminders.

### Files changed

- `README.md`
- `backend/app/Console/Commands/RunRentFlowSchedule.php`
- `backend/app/Console/Commands/UpdateLandlordInactivity.php`
- `backend/app/Http/Controllers/Api/AdminDatabaseBackupController.php`
- `backend/app/Http/Controllers/Api/AdminSystemSettingsController.php`
- `backend/app/Http/Controllers/Api/NotificationController.php`
- `backend/app/Http/Controllers/Api/RentalController.php`
- `backend/app/Services/DatabaseBackupException.php`
- `backend/app/Services/DatabaseBackupService.php`
- `backend/app/Services/DatabaseProcessRunner.php`
- `backend/app/Services/LandlordInactivity.php`
- `backend/app/Services/MysqlDatabaseConnection.php`
- `backend/app/Services/RentFlowSettings.php`
- `backend/config/database.php`
- `backend/routes/api.php`
- `backend/tests/Feature/AdminDatabaseBackupSettingsTest.php`
- `backend/tests/Feature/RentFlowScheduleTest.php`
- `frontend/src/App.jsx`
- `frontend/src/layouts/DashboardLayout.jsx`
- `frontend/src/pages/AdminPages.jsx`
- `frontend/src/pages/DashboardPages.jsx`
- `docs/RENTFLOW_UPDATES_2026-11-24.md`

### Migrations

None. The implementation reuses the existing `database_backups`, `database_restore_logs`, and `system_settings` tables.

### Verification

- `php artisan test` — **PASSED**, 88 tests / 1,065 assertions. Feature tests use SQLite and mock the database process runner.
- `npm run lint` — **PASSED**.
- `npm run build` — **PASSED**. Vite reports the existing large-chunk warning for the main bundle.
- Browser verification — **NOT TESTED**.
- No real MySQL backup or restore process was run. In particular, no restore was run against `rentflow_db`.
- Later backup reliability/download follow-ups passed at 89 tests / 1,083 assertions, 90 / 1,119, and 91 / 1,126. Additional changed files were `backend/app/Services/DatabaseProcessRunner.php`, `backend/app/Http/Controllers/Api/AdminDatabaseBackupController.php`, `backend/tests/Feature/AdminDatabaseBackupSettingsTest.php`, `backend/bootstrap/app.php`, `frontend/src/services/api.js`, `frontend/src/utils/fileDownloads.js`, `frontend/src/components/ui/AuthenticatedFileButton.jsx`, and `frontend/src/pages/CorePages.jsx`. A local-only `.env` update set MySQL client paths; secret values are not included here. Browser UI testing was not performed.

## Manual QA checklist

### Administrator

- [ ] Open **Database Backup & Restore**; create a backup and confirm its filename, size, SHA-256, and creator appear.
- [ ] Download a backup, then delete a disposable backup using the in-app confirmation; check Activity Logs for the actions.
- [ ] Attempt a restore with an incorrect database name and confirm it is rejected and logged.
- [ ] Do not run a restore against `rentflow_db` during QA. A restore integration check must use a separate empty `rentflow_test` database and only be performed if explicitly requested.
- [ ] Save valid settings, try an invalid email or out-of-range value, and confirm invalid values are rejected and changes are audited.
- [ ] Reset the saved system date and confirm it shows today in Asia/Manila and reminders synchronize.
- [ ] Run an inactivity simulation and verify it does not change account records or the saved system date.
- [ ] Confirm backup and settings endpoints reject landlord and tenant accounts.

### Landlord

- [ ] Confirm administrator backup and settings pages/API endpoints are unavailable.
- [ ] After an administrator saves a default rent due day, register a tenant and confirm future monthly charges use that day.
- [ ] Confirm rent and move reminders follow the configured reminder lead days.

### Tenant

- [ ] Confirm administrator backup and settings pages/API endpoints are unavailable.
- [ ] Confirm configured rent reminders appear at the selected lead time and existing payment/rental access remains unchanged.

## Batch E1 — Forgot and reset password

Added username/email-based password reset for administrator, landlord, and tenant accounts. Responses do not reveal whether an account exists; requests are throttled by IP and account. Reset tokens are hashed, expire after 60 minutes, replace older tokens, and are single-use. Successful resets revoke database sessions and remembered sign-ins, clear forced password changes, and create an activity-log record.

The login page links to the new forgot-password page, and reset emails lead to the frontend reset page. `MAIL_MAILER=log` writes the RentFlow-styled email to `backend/storage/logs/laravel.log`; the README documents later Gmail SMTP setup using an app password in `backend/.env`.

No migration was needed. The implementation uses the existing `password_reset_tokens` table.

Files changed: `README.md`, `backend/.env.example` (example configuration only), `backend/app/Http/Controllers/Api/PasswordResetController.php`, `backend/app/Mail/PasswordResetLink.php`, `backend/config/app.php`, `backend/resources/views/emails/password-reset.blade.php`, `backend/routes/api.php`, `backend/tests/Feature/PasswordResetFlowTest.php`, `frontend/src/App.jsx`, `frontend/src/pages/AuthPages.jsx`.

## Batch E2 — Administrator announcements

Administrators can create, edit, archive, and delete system announcements for everyone, all landlords, or all tenants. Active/inactive status maps to existing published/draft values; optional start and end dates use Asia/Manila. Only active notices within their date range appear on the corresponding landlord or tenant dashboard.

Management routes use the existing `announcements.publish.global` permission, defaulted to administrators in User Privileges. Each create, edit, archive, and delete is written to the activity log. System records are distinguished by administrator creator role, leaving landlord-to-tenant announcements and recipient/read tracking unchanged. The administrator navigation adds an Announcements item without removing the existing six items.

No announcements schema migration was needed; the existing `announcements` table is reused. A follow-up additive migration ensures the existing global-announcements permission catalog row is present.

The permission catalog table has no group column. It stores the permission name, description, and JSON `default_roles`; the new migration and seeder use those existing fields and do not overwrite an existing entry.

For the permission repair, the configured MySQL connection was confirmed as `rentflow_db`. The permission row was already present before migration with administrator-only defaults. The migration ran idempotently and left the catalog at 32 rows; a before/after comparison confirmed all permission rows and user-specific grants were unchanged. The permissions API action returned the row. Feature tests confirm the administrator can use management routes while landlords and tenants receive 403.

Files changed: `backend/app/Http/Controllers/Api/AnnouncementController.php`, `backend/app/Http/Controllers/Api/RentFlowDashboardController.php`, `backend/database/seeders/PermissionCatalogSeeder.php`, `backend/tests/Feature/AdminSystemAnnouncementsTest.php`, `frontend/src/layouts/DashboardLayout.jsx`, `frontend/src/pages/AdminPages.jsx`, `frontend/src/pages/DashboardPages.jsx`, and this update log. Permission follow-up files: `backend/database/migrations/2026_11_24_000003_ensure_global_announcements_permission.php` and `backend/tests/Feature/GlobalAnnouncementsPermissionTest.php`.

### Verification

- `php artisan test` — **PASSED**, 105 tests / 1,226 assertions. Tests use SQLite in-memory, including permission migration/seeder idempotency coverage.
- `npm run lint` — **PASSED**.
- `npm run build` — **PASSED**; Vite reports a chunk-size warning for a bundle over 500 kB.
- Browser verification — **NOT TESTED**.
- No migration was run against `rentflow_db`.

## Batch F1 — Landlord inactivity workflow

Landlord activity now includes successful login and authenticated landlord API use, with registration date as the initial fallback. At the configured warning threshold, the scheduled command starts the grace period and sends one in-app notification and one RentFlow-styled email with the deactivation deadline in Asia/Manila (`MM/DD/YYYY`). The grace period defaults to 30 days and is validated from 7 to 90 days. Login or landlord activity clears the warning and deadline.

Automatic deactivation remains disabled by default. When explicitly enabled in System Settings, the command changes only the landlord account status, preserves linked tenant/rental/payment history, revokes active sessions, and writes an activity-log entry. The tenant dashboard displays a clear inactive-landlord notice without exposing additional tenant financial data. Manually deactivated accounts are not eligible for self-reactivation.

Eligible inactivity-deactivated landlords can request a reactivation link from login. Requests are generic and rate-limited per account and IP. Dedicated recovery tokens are hashed, single-use, and expire after 24 hours. Successful reactivation clears warning state and is audited. The administrator’s **Inactive Landlords** User Management filter displays warned, grace-period, deactivated, and recovered stages with warning dates and remaining days; reactivation and grace extensions use existing permission middleware and are audited.

System Settings Test Mode now simulates warning, grace, deactivation, and recovery stages without mutating accounts or sending notifications/email. The inactivity scheduler runs daily at 00:05 Asia/Manila; use `php artisan schedule:run` in the Laravel scheduler or `php artisan rentflow:landlords:update-inactivity` for a controlled command run. Use `MAIL_MAILER=log` to inspect warning and recovery messages in `backend/storage/logs/laravel.log`.

### Migration

- `2026_11_25_000001_add_landlord_inactivity_lifecycle_fields.php` — additive only; adds activity/lifecycle columns to `users` and creates `landlord_recovery_tokens`. No account, tenant, rental, or payment rows are deleted or rewritten. No migration was run against `rentflow_db`; tests use SQLite in-memory.

### Verification

- `php artisan test` — **PASSED**, 118 tests / 1,345 assertions. Tests use SQLite in-memory.
- `npm run lint` — **PASSED**.
- `npm run build` — **PASSED**; Vite reports a chunk-size warning for a bundle over 500 kB.
- Browser verification — **NOT TESTED**.
- No real account was deactivated or changed during development.

Files changed: `backend/app/Console/Commands/UpdateLandlordInactivity.php`, `backend/app/Http/Controllers/Api/AdminController.php`, `backend/app/Http/Controllers/Api/AdminSystemSettingsController.php`, `backend/app/Http/Controllers/Api/AuthController.php`, `backend/app/Http/Controllers/Api/LandlordInactivityRecoveryController.php`, `backend/app/Http/Middleware/EnsureAccountActive.php`, `backend/app/Http/Middleware/RecordLandlordActivity.php`, `backend/app/Mail/LandlordInactivityWarning.php`, `backend/app/Mail/LandlordReactivationLink.php`, `backend/app/Models/User.php`, `backend/app/Services/LandlordInactivity.php`, `backend/bootstrap/app.php`, `backend/resources/views/emails/landlord-inactivity-warning.blade.php`, `backend/resources/views/emails/landlord-reactivation.blade.php`, `backend/routes/console.php`, `backend/tests/Feature/AdminDatabaseBackupSettingsTest.php`, `backend/tests/Feature/LandlordInactivityRecoveryTest.php`, `backend/tests/Feature/LandlordInactivityTest.php`, `frontend/src/App.jsx`, `frontend/src/pages/AuthPages.jsx`, `frontend/src/pages/AdminPages.jsx`, `frontend/src/pages/DashboardPages.jsx`, `README.md`, and this update log. Four guarded test scripts are under `backend/scripts/`; they were not run.

## Batch G — Legacy code audit, approved moves, and documentation

### G1 audit

The read-only audit identified unreachable public-listing and legacy landlord/tenant code, landing/public pages, and unused starter assets. Migration- or test-referenced models and public static assets were retained. No browser testing was performed for the audit.

### G2 approved moves

Moved 14 approved files to `C:\RentFlow_removed_20261124-215207\`, preserving their paths under `backend\` and `frontend\`. No files were deleted. No migrations or database rows were changed. `DatabaseUserPrivilege.php`, `AuditLog.php`, `TestReminderPreview.php`, `favicon.svg`, and `icons.svg` were kept.

Moved files:

- `backend/app/Http/Controllers/Api/PublicListingController.php`
- `backend/app/Http/Controllers/Api/LandlordController.php`
- `backend/app/Http/Controllers/Api/TenantController.php`
- `backend/app/Services/MessagingService.php`
- `frontend/src/pages/LandingPage.jsx`
- `frontend/src/layouts/LandingLayout.jsx`
- `frontend/src/pages/PublicPages.jsx`
- `frontend/src/pages/LandlordPages.jsx`
- `frontend/src/pages/TenantPages.jsx`
- `frontend/src/components/SiteHeader.jsx`
- `frontend/src/assets/rentflow-mark.svg`
- `frontend/src/assets/hero.png`
- `frontend/src/assets/vite.svg`
- `frontend/src/assets/react.svg`

Verification after the moves: `php artisan test` **PASSED** (118 tests / 1,345 assertions, SQLite in-memory); `npm run lint` **PASSED**; `npm run build` **PASSED** with the existing >500 kB chunk warning; `php artisan route:list` **PASSED**, showing 106 routes. Browser testing was not performed.

### G3 documentation

Updated `README.md` and added `docs/RENTFLOW_QA_CHECKLIST.md` and `docs/RENTFLOW_SETUP_GUIDE.md`. All checklist cases are explicitly marked not browser-tested. Documentation work added no migrations.

Final G3 verification: `php artisan test` **PASSED** (118 tests / 1,345 assertions, SQLite in-memory); `npm run lint` **PASSED**; `npm run build` **PASSED** with the existing >500 kB chunk warning. No browser testing was performed.

## Migration inventory for Batches A–G

- `2026_11_24_000001_add_account_management_fields.php` — Batch D Part 1.
- `2026_11_24_000002_add_role_defaults_to_permission_catalog.php` — Batch D Part 1.
- `2026_11_24_000003_ensure_global_announcements_permission.php` — Batch E permission follow-up.
- `2026_11_25_000001_add_landlord_inactivity_lifecycle_fields.php` — Batch F1.

All other batches in this range reused existing tables or added no schema changes. The G2 moves did not alter migrations or database data.
