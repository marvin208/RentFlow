# RentFlow manual QA checklist

Automated coverage for the selected-date charge/reminder workflow passes in SQLite in-memory feature tests. Browser-only verification below remains not tested.

- [ ] **NOT TESTED in browser** — Enter 12/26/2026 in RentFlow system date. Confirm the helper reads `Selected: December 26, 2026`, and Continue shows `December 26, 2026 (12/26/2026)`. Click Continue once and rapidly twice. Expected: the request contains only `{ date: "2026-12-26" }`, both buttons disable and show Saving…, no second request occurs, and success closes the dialog, shows a toast and `Generated N rent charges. N tenants notified. Saved date: December 26, 2026 (12/26/2026).`, refreshes events, and updates the banner.
- [ ] **NOT TESTED in browser** — Save today's date or an earlier date. Expected: no future-charge confirmation appears. Force a server error on save. Expected: its server message appears in the open dialog or inline and does not open another dialog.
- [ ] **NOT TESTED in browser** — Check 11/12/2026, 12/11/2026, 01/05/2027, and February/month-end selections. Expected: long and MM/DD/YYYY forms match the date input without timezone shifts or day/month swaps.

## Calendar selected-date rent test

- [ ] **NOT TESTED in browser** — As a landlord with an active tenant and rent due day 25, ensure monthly bills exist through November and save 12/26/2026. Confirm the in-app dialog explains that real rent charges and notifications will be created, then continue. Expected: December bill exists for 12/25/2026 as unpaid, one overdue notification appears, and Calendar reports the generated charge and distinct tenants notified.
- [ ] **NOT TESTED in browser** — Open the tenant Notifications page and dashboard Reminders panel. Expected: the same rent notice appears once in each view and its View Monthly Bills link opens Payments. Submit and have the landlord verify the exact full Monthly Bill. Expected: the reminder resolves.
- [ ] **NOT TESTED in browser** — Save 12/26/2026 a second time, then choose Reset to today. Expected: the repeated save creates no duplicate bill or reminder; Reset removes the unpaid test-generated December bill and supersedes its reminder. Paid charges, charges with any payment/allocation, and normal daily-job charges remain.
- [ ] **NOT TESTED in browser** — Check the Calendar banner while the saved date differs from today's Asia/Manila date. Expected: `Test date active: MM/DD/YYYY`; Reset to today clears it. Calendar lists rent due, due today, and overdue events with tenant, room, amount, and MM/DD/YYYY date alongside move events.
- [ ] **NOT TESTED in browser** — Confirm another landlord sees the system-wide effective date and reminder processing, while rent/move events in each Calendar remain landlord-scoped.

**Browser status:** Every item below is **NOT TESTED in a browser**. Run only with designated test accounts and disposable data; never perform a real restore or deactivate a real account.

## Administrator

- [ ] **NOT TESTED** — Review landlord and tenant registration, profile, Add Tenant, View Info, and report/print screens. Expected: email fields and email columns use the label **Email** or **Email address** as appropriate.
- [ ] **NOT TESTED** — Sign in at `/login` with an administrator account. Expected: the administrator workspace opens; `/admin/login` redirects to the unified login.
- [ ] **NOT TESTED** — Sign in with Remember Me, close/reopen the browser, then sign out. Expected: the session is remembered for its configured period and logout invalidates it.
- [ ] **NOT TESTED** — Request a password reset for an existing and an unknown username/email. Expected: the same generic response; a valid email link works once and expires after 60 minutes.
- [ ] **NOT TESTED** — Inspect User Management and open a tenant's **View Info**. Expected: account and registration/rental information is shown, without payment, receipt, balance, advance, or deposit data.
- [ ] **NOT TESTED** — Update a user and change active status; reset a non-admin user's password. Expected: role restrictions hold, confirmation/toast UX is used, and activity is logged.
- [ ] **NOT TESTED** — Open User Privileges, change a role default, and reload. Expected: saved permissions persist; administrator safety permissions remain enabled.
- [ ] **NOT TESTED** — Open Activity Logs and filter by actor, role, action, and search term. Expected: matching audit events and actor identity are shown.
- [ ] **NOT TESTED** — Create, download, and delete a disposable Database Backup. Expected: file metadata and activity events appear; non-admin roles are denied.
- [ ] **NOT TESTED** — Attempt restore confirmation with the wrong database name. Expected: restore is refused. **Do not restore against `rentflow_db`; only use a separate disposable database when explicitly authorized.**
- [ ] **NOT TESTED** — Save valid System Settings and submit an invalid value. Expected: validation feedback; successful changes are audited.
- [ ] **NOT TESTED** — Run each Test Mode inactivity simulation. Expected: simulated stages are clearly labeled and no real account, saved date, notification, or email is changed.
- [ ] **NOT TESTED** — With a designated dummy landlord in a disposable local database, trigger the inactivity warning and rerun the scheduler. Expected: the first run sends one notification/email and the second does not resend it.
- [ ] **NOT TESTED** — Log in or perform an authenticated action as that warned landlord. Expected: warning and grace state are cleared.
- [ ] **NOT TESTED** — Keep deactivation disabled and run the scheduler past the grace deadline, then repeat only in an isolated test setup with deactivation enabled. Expected: disabled mode preserves active status; enabled mode deactivates only the designated dummy account and retains tenant history.
- [ ] **NOT TESTED** — Create, edit, archive, and delete system announcements for each audience; set future and expired dates. Expected: active notices appear only for the matching audience and date range; actions are audited.
- [ ] **NOT TESTED** — Review an inactivity warning, extend grace, and manually reactivate a designated test landlord. Expected: confirmation is required and each action is audited.

## Landlord

- [ ] **NOT TESTED** — Sign in with Remember Me and without it; sign out and test forgot/reset password. Expected: role-scoped landing, remembered-session behavior, and single-use reset.
- [ ] **NOT TESTED** — Create and manage rooms, register a tenant, and open **View Info**. Expected: owner-scoped tenant registration details are visible; invitation secrets and other landlords' records are not.
- [ ] **NOT TESTED** — Register with Monthly Bill only and choose Pay later, then repeat with Waived. Expected: Pay later keeps advance/deposit due and Waived keeps both at zero; the initial amount matches only the received categories.
- [ ] **NOT TESTED** — For an eligible rental, use **Set advance & deposit required**. Expected: one confirmation appears; both actions disable while saving; success shows resulting amounts and refreshes the tenant list; errors appear in the dialog and a toast; Escape and backdrop dismiss the dialog; requirements match at least monthly rent and amounts already received; ledger values update; other landlords, tenants, and administrators are denied; audit entry is recorded.
- [ ] **NOT TESTED** — Complete a Pay later tenant registration before the deposit is verified. Expected: rental stays `move_in_pending`; attempting move-in fails. After deposit verification, landlord completes move-in subject to the existing payment, room, capacity, and one-time checks.
- [ ] **NOT TESTED** — Open View Info and inspect the tenant's My Rental and dashboard. Expected: required, received, and due advance/deposit values are shown; dates use MM/DD/YYYY.
- [ ] **NOT TESTED** — Submit tenant GCash/bank payments with PDF receipts. Expected: each payment remains a separate record; the landlord can securely view receipts and sees a duplicate-reference warning without the payment being blocked.
- [ ] **NOT TESTED** — Submit advance only, deposit only, rent only, and combinations. Expected: selected categories and exact amounts are allocated to their correct ledgers.
- [ ] **NOT TESTED** — Record cash for each payment category using a selected received date. Expected: the saved date is the received date and reports use it.
- [ ] **NOT TESTED** — Complete move-in, then move out with no deductions and with itemized deductions. Expected: original advance/deposit, deductions, and refund reconcile; unsupported deductions are rejected.
- [ ] **NOT TESTED** — Open Records/Reports, filter move-out settlements by date, tenant, and room, then Print/Save PDF. Expected: settlement totals and deduction breakdown match the record.
- [ ] **NOT TESTED** — Review system announcements. Expected: only active notices for landlords within their date range appear; landlord-to-tenant announcements continue to work separately.
- [ ] **NOT TESTED** — Try administrator pages/API functions. Expected: access is denied.

## Tenant

- [ ] **NOT TESTED** — Register with a valid landlord invitation code, then try an invalid, used, and revoked code. Expected: valid non-expiring code works once; invalidated codes are rejected.
- [ ] **NOT TESTED** — Sign in with and without Remember Me; sign out; request and complete a password reset. Expected: session and token behavior matches the documented rules.
- [ ] **NOT TESTED** — Submit GCash/bank receipts and inspect payment history. Expected: the tenant can view only their own receipt and payment record.
- [ ] **NOT TESTED** — On a Pay later rental, submit Advance only, Deposit only, Advance + Deposit, and combinations with a Monthly Bill. Expected: each checkbox shows its amount due, fully paid categories show “Nothing due”, full amount is prefilled, and exact allocations appear after verification.
- [ ] **NOT TESTED** — Submit an Advance or Deposit payment and leave it pending. Expected: dashboard, My Rental, and Payments show “Payment submitted - waiting for landlord verification” with category amount and date; due stays unpaid until verification.
- [ ] **NOT TESTED** — Verify, reject, and partially fund Advance/Deposit in an isolated test rental. Expected: verified balances reduce due and the dashboard due panel disappears at zero; rejection restores the due state; partial verified balances show the remainder.
- [ ] **NOT TESTED** — Try submitting a category already pending. Expected: an in-app confirmation appears; cancel keeps the current submission, while confirm allows another pending submission. A verified payment still prevents a duplicate.
- [ ] **NOT TESTED** — View advance, security deposit, charges, and payment history after landlord cash/payment entries. Expected: allocated categories and dates are accurate; private records of other tenants are inaccessible.
- [ ] **NOT TESTED** — Review rental/move-in/move-out history and settlement/refund information made available to the tenant. Expected: the displayed history matches the retained settlement record.
- [ ] **NOT TESTED** — Print/save a payment-history report or open a PDF receipt. Expected: the correct tenant-owned records and receipt are used.
- [ ] **NOT TESTED** — Review system announcements. Expected: only active tenant/everyone notices within their date range appear.
- [ ] **NOT TESTED** — Try administrator or landlord management routes. Expected: access is denied.
- [ ] **NOT TESTED** — For a test landlord deactivated for inactivity, attempt login and request recovery. Expected: login is refused with a **Reactivate my account** link; the request response is generic; the recovery link works once and reuse fails. A manually deactivated account cannot self-recover.

## Remember Me follow-up

- [ ] **NOT TESTED** — Sign in with Remember me, close/reopen the same browser profile, then sign out. Expected: a 30-day remembered session works on the same host, logout invalidates it, and `localhost`/ `127.0.0.1` remain separate hosts.
- [ ] **NOT TESTED** — Sign in with Remember me and return to login. Expected: only the username/email identifier is prefilled and the password is blank. Sign in successfully with Remember me off; expected: saved identifier is removed.

## Option F branded print/PDF manual QA ? NOT TESTED in a signed-in browser

- [ ] **NOT TESTED** ? For each printable document below, click **Print**. Expected: the current tab opens the browser print dialog from an off-screen iframe; no popup or download occurs; the iframe is removed after print/cancel. Click **Save PDF** separately; expected: only a PDF download occurs.
- [ ] **NOT TESTED** ? Landlord Payment Report: try All dates and bounded dates, tenant and room filters. Confirm all rows, the four cards (Verified total, Payments, Pending review, Cash), status pills, total verified, Prepared by/Verified by, and 9-column widths.
- [ ] **NOT TESTED** ? Records: print/save Tenant Record, All Payment Record, Individual Record, selected Individual Tenant Record, and Move-out Settlements. Confirm each report type's data and filters, layout, page orientation, signatures, totals where applicable, and pagination.
- [ ] **NOT TESTED** ? Individual Move-out Settlement Statement: confirm both card rows, deduction description/reason/funding/amount, refund box, and Tenant/Landlord signatures fit one portrait page.
- [ ] **NOT TESTED** ? Landlord View Info Tenant Registration Record: confirm Tenant details, Emergency contact, optional Additional occupant, Room and rent terms, Account username/email/registration date, Requirements, Tenant acknowledgement, and Date; verify no invitation code, password, or hash appears and it fits one portrait page.
- [ ] **NOT TESTED** ? Tenant Payment History: confirm only the logged-in tenant's rows, the 7 requested columns, three summary cards, totals, and signatures.
- [ ] **NOT TESTED** ? Verified payment receipts from landlord and tenant screens: confirm four cards plus optional Reference card, per-category Description/Amount rows, Total paid, Verified badge, verifier/date, and Received by signature; pending/rejected/reversed payments expose no receipt action.
- [ ] **NOT TESTED** ? Compare Print and Save PDF for A4/16 mm, 960 px document width, logo size/radius, color fields, statuses, footer/page numbering, row splits, continued-page headers, totals, and signature placement. Test 1, 5, 8, 12, 25, and 60 rows plus exact/over-boundary cases.
- [ ] **NOT TESTED** ? Check print-color-adjust output and black-and-white legibility; verify peso symbol, correct filters (All dates/date range, All tenants, All rooms, All payments), and no Any-Any text.

## Background refresh idle checks

- [ ] **NOT TESTED** — Administrator: leave the dashboard and user lists idle for three minutes. Expected: no periodic API requests, no loading flash, redirect, or DOM remount.
- [ ] **NOT TESTED** — Landlord: leave the dashboard idle for three minutes. Expected: one dashboard refresh per 60 seconds; unchanged data causes no visible update. Leave other landlord pages idle; they do not poll, except Payment Report while a payment is pending verification (one refresh every 30 seconds).
- [ ] **NOT TESTED** — Tenant: leave the dashboard idle for three minutes. Expected: dashboard, announcements, and notification resources refresh together every 60 seconds. Payments, My Rental, and Payment History refresh every 30 seconds only while a submission is pending verification; otherwise they make no periodic requests.
- [ ] **NOT TESTED** — On each role, hide the tab, open a dialog, change a form field, select a file, and submit a form before a scheduled refresh. Expected: no refresh runs until the page is visible and no modal, dirty form, or mutation is active; entered values, files, selections, dialogs, and scroll remain intact.
- [ ] **NOT TESTED** — Return focus after more than 60 seconds; force a background request to fail with a network error, 419, 401, and 5xx. Expected: focus refresh runs only when stale; background failures keep the last data, do not show an error, log out, or redirect, and polling stops after 401.
- [ ] **NOT TESTED** — Leave a page open while running `npm run build` in another terminal. Expected: Vite ignores generated `dist`, docs, backup, storage, and backend files; restart Vite after changing watcher configuration.

Automated scheduler coverage is in `frontend/tests/background-refresh.test.js`; it uses controlled fake timers because React component test packages are not installed. It does not replace the manual three-minute idle checks above.
