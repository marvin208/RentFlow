# RentFlow updates — 2026-11-26

## Selected-date rent charges and reminders

Confirmed cause: selected-date schedule runs skipped monthly charge generation due to the `! $selectedDateRun` guard, then synchronized reminders only for existing charges. The Calendar save response consequently reported synchronization without creating a December bill or tenant reminder.

Implemented real monthly charge generation through the selected month for active rentals, with clamped due dates, no bill due before move-in, unpaid status, unique rental/month idempotency, and a nullable provenance marker for future-date test charges. Selected-date rent reminder processing uses the established reminder stages and keeps inactive/non-active rentals and tenants ineligible. Saving an earlier date removes only marked unpaid test charges with due dates after the new date and no payments or allocations; reminders are superseded through `RentFlowReminderLifecycle`. Paid and daily-job charges are retained.

The system date and schedule run remain global because the system date uses the shared `system_settings` key and the Calendar route does not pass a landlord filter. Calendar rent and move events continue to use the logged-in landlord scope. The save response reports generated charges and distinct notified tenants. Calendar asks for confirmation before future dates, shows the active test date and reset action, and lists rent events with tenant, room, amount, and date. Rent reminder links are available in tenant Notifications and the dashboard Reminders panel.

Migration: `2026_11_26_000001_add_generated_by_date_test_to_rent_charges.php` adds nullable `generated_by_date_test`; apply it with `php artisan migrate`. Feature coverage added for the 12/26/2026 reproduction, generated December bill, overdue notification, tenant notification endpoint, idempotency, and reset cleanup. Browser interaction and the full verification/payment cycle remain manual QA items in `RENTFLOW_QA_CHECKLIST.md`.

Verification: **PASSED** `php artisan test` (SQLite in-memory; 128 tests, 1,693 assertions); **PASSED** `npm.cmd run lint` (0 errors, 2 existing React hook dependency warnings in `AuthProvider.jsx`); **PASSED** `npm.cmd run build` (Vite reports the existing large JavaScript chunk warning). No browser tests were run. No migration was applied to `rentflow_db`, and `backend/.env` was not changed.

## Calendar confirmation serialization and date display

Confirmed the Continue failure: `CalendarPage` used `onConfirm={saveDate}` and `ConfirmDialog` used `onClick={onConfirm}`. React passed its click event as the first argument; `saveDate(dateToSave = selectedDate)` then put the `HTMLButtonElement` into `{ date: dateToSave }`, so `JSON.stringify` reached its circular React Fiber reference. The save now takes no arguments, validates the selected component state string and builds a one-field request body. Confirm buttons discard DOM events, and the API helper reports a clear type error for non-plain bodies.

The handler audit found this was the only event forwarded to an API body. Other direct callbacks inspected (`save`, `resetSystemDate`, `createBackup`, `run`, `reset`, `checkInvitation`, and account/file callbacks) take no event argument; form `onSubmit` handlers intentionally consume submit events and create their API bodies separately. Shared confirm callbacks now also discard click events.

Calendar and date-only report display use the shared ISO date formatter; selected dates are formatted from `YYYY-MM-DD` components without timezone conversion. Confirmation, inline success, and active-date banner include both the long date and numeric form; the input also shows the selected long date. Requests are guarded against repeat clicks, failures appear in the dialog or inline, and success closes the dialog, shows a toast and count message, and reloads the calendar.

Additional frontend verification: **PASSED** `npm.cmd run test:date-format` (3 Node tests covering the specified dates, month ends, plain request body, and invalid bodies); **PASSED** `npm.cmd run test:reports` (10 tests). Final verification after the fix: **PASSED** `php artisan test` (128 tests, 1,693 assertions), **PASSED** `npm.cmd run lint` (0 errors, 2 unrelated hook dependency warnings in `AuthProvider.jsx`), and **PASSED** `npm.cmd run build` (large chunk warning). Browser tests remain not run.

## Tenant requirement confirmation

Removed the nested app confirmation from the landlord's **Set advance & deposit required** action. The inline dialog now owns the request lifecycle, disables both buttons while saving, prevents repeated requests, closes on success, and shows the returned advance and deposit requirements in a success toast. Failures remain visible in the dialog and also produce a toast. Shared confirmation dialogs now close with Escape or a backdrop click; app-level confirms/prompts replace any previous dialog safely and support the same dismissal behavior.

The endpoint response now includes `advance_required` and `security_deposit_required`. Existing landlord ownership checks, transactional locking, and audit logging remain in place. Feature coverage exercises zero requirements, partly paid requirements, already fully received requirements, and authorization denials.

Files changed: `backend/app/Http/Controllers/Api/RentalController.php`, `backend/tests/Feature/RentFlowWorkflowTest.php`, `frontend/src/pages/CorePages.jsx`, `frontend/src/components/ui/ConfirmDialog.jsx`, `frontend/src/components/ui/ToastHost.jsx`, `docs/RENTFLOW_QA_CHECKLIST.md`.

Browser verification: **NOT TESTED**. No browser session or browser automation was used.

## Option F branded print and PDF redesign

Replaced the prior maroon band format with the supplied Option F card/table design through shared document model/theme values. Print remains a current-tab browser print from an off-screen iframe; Save PDF remains a separate jsPDF download. Added real logo sizing, embedded Arial in print/PDF, correct 9-column Payment Report widths, 4/3 summary cards, tenant-owned payment history columns, receipt cards and signature, settlement cards/refund, and registration sections that omit invitation/password data. The HTML tail keeps the last three table rows with the total/signatures; the PDF paginator reserves final rows, total, and signatures.

Comparison artifacts: docs/print-reference/option-f-payment-report.html, reference.png, and print.png are saved. Both PNGs were rendered at 960 px wide in headless Edge and visually inspected; the shared print output matches the reference card/table/footer positions within a few CSS pixels. The jsPDF sample is app-generated.pdf; its test text stream decodes to one landscape page with expected rows, peso signs, totals, signatures, and footer. Edge headless PDF viewer rendered a blank grey page for the jsPDF file, so pdf.png could not be generated and the PDF was not visually compared. The generated print/HTML flow was not tested by clicking inside a signed-in RentFlow browser.

Automated checks after implementation: php artisan test, npm run lint, npm run build, and npm run test:reports; final results are in the completion report.

The final print HTML keeps each section's rows in one table, preserving a single correctly ordered header; totals and signatures remain grouped. The PDF viewer limitation remains: no page image was available for visual comparison.

## Shared background refresh scheduler

Removed the independent 15-second list/dashboard/payment timers and replaced them with one page scheduler backed by silent resource refreshes. Landlord and tenant dashboards refresh mutable dashboard, announcement, and notification resources every 60 seconds. Tenant Payments, My Rental, Payment History, and landlord Payment Report poll every 30 seconds only while an item is pending verification. The admin dashboard and all other pages have no recurring request. Focus/visibility refreshes are stale-only, with jitter and exponential retry backoff.

Background refreshes preserve the last good state, skip equal JSON responses, and do not toggle loading or display failures. Refreshes pause for hidden tabs, open dialogs, dirty controls/files, and mutating API requests. In-flight resource requests abort after unmount or path change. Background 401 responses stop that scheduler without dispatching the session-ending event; ordinary requests keep the existing friendly 401 flow. AuthProvider now coalesces StrictMode's initial `/auth/me` effect and exposes non-401 auth failures for retry instead of redirecting to login. Vite watcher exclusions cover generated output and non-frontend project folders (restart Vite to apply).

No notification bell exists in the shared header; tenant dashboard notifications use the dashboard's 60-second schedule. There are no recurring polling calls on notification pages.

Automated checks: `php artisan test`, `npm run lint`, `npm run build`, and `npm test` are recorded in the final completion report. Fake-timer tests cover scheduler pausing, focus age, in-flight suppression, data equality, backoff, 401 stop, no logout event, and disposal. Headless idle measurements: not run in this update; browser behavior needs a signed-in session for each role.

Expected requests during a quiet three-minute window after initial load (derived from the configured schedules, not browser measurements; jitter makes eligible counts a range): admin dashboard 12 → 0; mounted admin user lists 0 → 0; landlord dashboard 12 → 2–3; tenant dashboard 36 → 6–9; tenant Payments 48 → 0 without pending submissions, or 25–30 with a pending submission; My Rental 12 → 0 or 5–6 pending; Payment History 0 → 0 or 20–24 pending; landlord Payment Report 0 → 0 or 10–12 pending. Legacy admin landlord/tenant list components were not mounted by the current router. Counts exclude each page's initial data requests.

Edge is installed, but no signed-in browser idle run was performed. Playwright/Puppeteer are absent, and the configured frontend proxy points at port 8000, which was already occupied by an unknown service; I did not send browser traffic through it or risk accessing the configured database. No browser measurements/remount counts are claimed.
