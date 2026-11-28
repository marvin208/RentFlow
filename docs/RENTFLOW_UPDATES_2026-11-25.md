# RentFlow updates — 2026-11-25

## Advance and security deposit due later

- Landlord registration now offers **Pay later** (default) or **Waived** when Advance & Deposit is not collected. The initial payment remains exact to the categories received. Pay later sets both required amounts to monthly rent and records no advance/deposit receipt; Waived sets both to zero.
- Landlord Tenant Management now includes **Set advance & deposit required** for pending or active rentals with a zero requirement or an outstanding balance. Confirmation is required. The amount for each category is at least monthly rent and at least the verified amount already received. Rental and ledger amounts stay synchronized, and the action is audit-logged.
- Tenant Payments displays category balances, disables categories with nothing due, prefills the selected total, and handles a zero total with a clear message. Tenant Dashboard, My Rental, and landlord View Info show advance/deposit due details.
- Existing move-in rules remain: tenant registration without a verified deposit stays `move_in_pending`. The tenant can view rental/payment pages and pay exact Advance, Deposit, or Monthly Bill amounts, but cannot complete move-in or use active-rental-only actions until move-in is activated. The landlord completes move-in after the deposit is verified, subject to all existing payment, capacity, room-availability, and one-time checks.

## Verification

- Backend: `php artisan test` — see the final implementation report for the completed run.
- Frontend: `npm run lint` and `npm run build` — see the final implementation report for the completed run.
- Browser testing: not performed.
- No migration was added.

## Pending advance/deposit payment status

- Investigation: only verified Advance and Deposit transactions reduce the amount due. Submitting a payment correctly leaves the balance due pending landlord review. No advance/deposit-specific reminder notification is created or stored; the dashboard's due notice is a static rental balance panel. The panel was not showing the pending submission, which made it look as though submission had no effect.
- Tenant dashboard, My Rental, and Payments now show pending payment status with the category amount and date. Due balances remain unchanged until verification. Rejected submissions show the rejection state and the amount due again; partial verified ledger receipts show the remaining due.
- Advance/Deposit categories with an existing pending submission require an in-app confirmation before another submission. The server requires that confirmation flag for duplicate pending submissions, while still blocking categories already covered by a verified payment. Exact totals and verified-only balances remain enforced.
- The dashboard and rental/payment pages refresh on focus and periodically so verified or rejected decisions appear without relying on a stale mounted view. When verified balances reach zero, the due panel disappears; there were no stored advance/deposit reminder rows to resolve.
- Browser testing: not performed.

## Remember Me follow-up (2026-11-25)

- Investigation found no failing server/proxy path in the available environment. Through a temporary Vite proxy and isolated SQLite database, login with `remember=true` issued `remember_web_<hash>` with `Path=/`, `HttpOnly`, `SameSite=Lax`, no `Domain` (host-only), and expiry 30 days later. Removing only `laravel-session` still yielded HTTP 200 from `/api/auth/me`; `remember=false` issued no remember cookie and yielded HTTP 401 after session-cookie removal. Reproduced for administrator, landlord, and tenant on both `127.0.0.1` and `localhost`.
- Therefore the reported real-browser failure could not be attributed to Laravel, Sanctum, the Vite proxy, API helper, or login checkbox through this reproduction. Browser cookie storage/behavior was not tested because no browser automation tool/runtime was available. Host-only cookies are isolated between `localhost` and `127.0.0.1` by design.
- Added opt-in username/email prefill on the login page. Only the identifier is saved in localStorage after successful remembered login; an unchecked successful login removes it. Passwords and tokens are not saved. Added requested device-safety hint.
- No backend authentication rules or migration changed. Server-side remember duration is 30 days; logout and password-change invalidation remain covered by backend tests.
- Changed files: `frontend/src/pages/AuthPages.jsx`, `README.md`, `docs/RENTFLOW_QA_CHECKLIST.md`, and this update log.
- Browser QA remains **NOT TESTED**. Final command results are reported after the requested checks.

## Verification results

- `php artisan test`: **PASSED** — 124 tests, 1,655 assertions; SQLite in-memory.
- `npm run lint`: **PASSED** — no errors; two existing React hook dependency warnings in `frontend/src/app/AuthProvider.jsx`.
- `npm run build`: **PASSED** — Vite production build completed; emitted the existing large-chunk advisory.
- A cookie-jar HTTP script exercised the temporary Vite proxy for both local hosts and all three roles. This was not a browser test; browser cookie storage, close/reopen behavior, localStorage prefill UI, and host switching remain **NOT TESTED in a browser**.

## Modern Maroon report export (2026-11-25)

- Replaced the previous DOM-snapshot print path and separately assembled PDF path with a shared structured document layout used by both renderers.
- Applied the maroon header/logo, Manila generated timestamp and number formats, three report summary tiles, consistent table styling, repeated headers, page numbering, totals, and signatures. Seven or more columns use A4 landscape.
- Updated landlord report lists and added the missing Payment Report export controls, verified-only payment receipt actions, and a one-tenant move-out settlement statement. The uploaded payment proof remains distinct from the generated receipt.
- Rebuilt the View Info export from allowlisted registration fields, omitting its invitation code and any password/hash values. Tenant Payment History exports all pages from the tenant-scoped API; verified receipts are available in both tenant payment views.
- Added npm run test:reports Node tests for peso format, Manila dates/times, orientation, page labels, and registration export secret omission.
- Changed files: frontend/src/utils/documentLayout.js, frontend/src/utils/reportExport.js, frontend/src/utils/reportDocuments.js, frontend/src/utils/formatters.js, frontend/src/pages/CorePages.jsx, frontend/src/pages/TenantPaymentHistoryPage.jsx, frontend/tests/report-layout.test.js, frontend/package.json, README.md, this update log, and docs/RENTFLOW_QA_CHECKLIST.md.
- No backend endpoint or migration was needed. Role/ownership checks remain on existing endpoints. No database was written.
- Browser print behavior, visual print/PDF parity, real font glyph rendering, and multi-page print counters are NOT TESTED in a browser; the manual checks are in the QA checklist.
- Final verification: `php artisan test` **PASSED** (124 tests, 1,655 assertions; SQLite in-memory); `npm run lint` **PASSED** (two warnings in `AuthProvider.jsx`, no errors); `npm run build` **PASSED** (Vite large-chunk advisory); `npm run test:reports` **PASSED** (5 tests).

## Print dialog and pagination follow-up (2026-11-25)

- Old click flow: the page-level “Print / Save PDF” button opened an in-app choice dialog; choosing Print opened a separate about:blank popup and printed it. Choosing Save as PDF generated a download only. The flows were separate; one click did not do both.
- Print now targets a temporary off-screen iframe in the current tab, waits for document load, fonts, and logo decode, sets the iframe title, focuses and prints, and cleans up on afterprint or timeout. Print and Save PDF are separate visible buttons; PDF export does not invoke print.
- PDF continuation pages now use a slim maroon running header, rather than repeating the full logo band; page planning reserves at least three final rows with totals/signatures. Print HTML repeats table heads, prevents row splitting, and wraps the final rows/totals/signatures in a keep-together container. Compact summary/table/signature spacing. Payment Report filters and summary/status labels corrected.
- Pagination helper tests pass for 1, 5, 8, 12, 25, and 60 rows and exact/over-boundary cases. The helper's expected page plan contents are the full first header, then slim-header pages; rows are retained in order; the final page contains the signature tail and page labels are generated as Page X of Y.
- Real PDFs were **not generated or text-extracted**, so per-page content in actual files is **NOT VERIFIED**. No browser print-preview test was run. The checklist documents these manual checks.
- Changed files: `frontend/src/utils/reportExport.js`, `frontend/src/utils/documentLayout.js`, new `frontend/src/utils/documentPagination.js`, `frontend/src/pages/CorePages.jsx`, `frontend/src/pages/TenantPaymentHistoryPage.jsx`, `frontend/tests/report-layout.test.js`, `README.md`, `docs/RENTFLOW_QA_CHECKLIST.md`, and this update log. No backend changes or migration.
- Checks: `php artisan test` **PASSED** (124 tests, 1,655 assertions); `npm run lint` **PASSED** (no errors; two existing `AuthProvider.jsx` warnings); `npm run build` **PASSED** (Vite large-chunk advisory); `npm run test:reports` **PASSED** (8 tests).
