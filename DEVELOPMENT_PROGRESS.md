# Development progress

The active branch is the Phase 6 verification checkout. Local acceptance uses fictional data. Commercial licensing, production security sign-off, physical hardware validation and client acceptance remain release gates.

## Phase 1

- Completed implementation of authenticated route permissions, company and branch isolation, merchant ownership, rider assignment checks, sign-in throttling, and the removal of passwordless demo login.
- Completed implementation of retry-safe booking, AWB collision avoidance, origin branch and destination hub selection, and guarded custody and delivery transitions.
- Updated the four affected Symfony packages. Restored clean Composer platform checks and confirmed zero matches against the retrieved Packagist advisories.
- Added fictional local demo data, Zaventra naming, and private local setup steps. Retained supplied upstream credits.
- OTP verification is enforced. A secure client-approved handoff for delivery PINs is pending before a live rider rollout. The local notification service records queued activity.
- Access currently gives finance users company-wide billing and COD access. Branch operators work within their assigned branch, with scoped access to parcels in branch custody. Confirm these permissions before rollout.
- Browser smoke and automated checks are recorded below.

## Phase 1 handoff — historical

1. Dedicated POS checkout and persisted payments, tender methods, receipts, refunds, cashier close, and configurable ETA.
2. Branch and staff administration, auditable scan-out and scan-in, and reconciled inter-branch transfers and stock views.
3. Sales, purchase receiving, basic ledger posting, and daily and monthly reports.
4. Validate on the intended multi-user database and with the pilot scanner and thermal printer.

## Client confirmation

- Currency, taxes and invoice numbering, service regions and tariff slabs, ETA cut-offs and holidays.
- Tender types, cashier closing and refunds, COD cash deposit and merchant settlement policy.
- Branch access, transfer discrepancies, supplier approval, and purchasing workflow.
- Verify the upstream source identifier and original MIT copyright and permission notice before commercial distribution.

## Verification

- PHPUnit passed all 16 tests with 106 assertions.
- Chrome verified password login, branch and finance access restrictions, live quoting, booking, Code 128 label, printable waybill, inbound scan, public tracking, manifest dispatch by Northport, and receipt by Southwick.
- Both a fresh SQLite database and an upgraded copy of the original SQLite demo completed migration. Frontend build, Blade template compilation, and Composer platform checks passed.
- No matching PHP advisories remained in the retrieved Packagist advisory data.

## Phase 1 files



- [.env.example](.env.example)
- [.gitignore](.gitignore)
- [DEVELOPMENT_PROGRESS.md](DEVELOPMENT_PROGRESS.md)
- [PROJECT_DOCUMENTATION.md](PROJECT_DOCUMENTATION.md)
- [README.md](README.md)
- [app/Http/Controllers/Api/ShipmentApiController.php](app/Http/Controllers/Api/ShipmentApiController.php)
- [app/Http/Controllers/AuthController.php](app/Http/Controllers/AuthController.php)
- [app/Http/Controllers/BillingController.php](app/Http/Controllers/BillingController.php)
- [app/Http/Controllers/CodController.php](app/Http/Controllers/CodController.php)
- [app/Http/Controllers/CustomerController.php](app/Http/Controllers/CustomerController.php)
- [app/Http/Controllers/DashboardController.php](app/Http/Controllers/DashboardController.php)
- [app/Http/Controllers/DeliveryController.php](app/Http/Controllers/DeliveryController.php)
- [app/Http/Controllers/HubController.php](app/Http/Controllers/HubController.php)
- [app/Http/Controllers/ManifestController.php](app/Http/Controllers/ManifestController.php)
- [app/Http/Controllers/MerchantPortalController.php](app/Http/Controllers/MerchantPortalController.php)
- [app/Http/Controllers/PickupController.php](app/Http/Controllers/PickupController.php)
- [app/Http/Controllers/PublicWebsiteController.php](app/Http/Controllers/PublicWebsiteController.php)
- [app/Http/Controllers/RtoController.php](app/Http/Controllers/RtoController.php)
- [app/Http/Controllers/ShipmentController.php](app/Http/Controllers/ShipmentController.php)
- [app/Http/Controllers/TrackingController.php](app/Http/Controllers/TrackingController.php)
- [app/Http/Middleware/AuthorizeWorkspace.php](app/Http/Middleware/AuthorizeWorkspace.php)
- [app/Models/Customer.php](app/Models/Customer.php)
- [app/Models/Shipment.php](app/Models/Shipment.php)
- [app/Services/AwbGeneratorService.php](app/Services/AwbGeneratorService.php)
- [app/Services/CodSettlementService.php](app/Services/CodSettlementService.php)
- [app/Services/DeliveryAssignmentService.php](app/Services/DeliveryAssignmentService.php)
- [app/Services/DeliveryProofService.php](app/Services/DeliveryProofService.php)
- [app/Services/HubProcessingService.php](app/Services/HubProcessingService.php)
- [app/Services/InvoiceGenerationService.php](app/Services/InvoiceGenerationService.php)
- [app/Services/ManifestService.php](app/Services/ManifestService.php)
- [app/Services/NotificationService.php](app/Services/NotificationService.php)
- [app/Services/RateCalculationService.php](app/Services/RateCalculationService.php)
- [app/Services/ShipmentBookingService.php](app/Services/ShipmentBookingService.php)
- [app/Services/ShipmentTrackingService.php](app/Services/ShipmentTrackingService.php)
- [composer.lock](composer.lock)
- [config/app.php](config/app.php)
- [database/migrations/2026_11_16_053059_stabilize_booking_and_pickup_scope.php](database/migrations/2026_11_16_053059_stabilize_booking_and_pickup_scope.php)
- [database/migrations/2026_11_16_053060_revoke_legacy_demo_credentials.php](database/migrations/2026_11_16_053060_revoke_legacy_demo_credentials.php)
- [database/seeders/DatabaseSeeder.php](database/seeders/DatabaseSeeder.php)
- [database/seeders/LocalDemoSeeder.php](database/seeders/LocalDemoSeeder.php)
- [resources/views/auth/login.blade.php](resources/views/auth/login.blade.php)
- [resources/views/billing/invoice_detail.blade.php](resources/views/billing/invoice_detail.blade.php)
- [resources/views/customers/show.blade.php](resources/views/customers/show.blade.php)
- [resources/views/dashboard/index.blade.php](resources/views/dashboard/index.blade.php)
- [resources/views/delivery/agent_portal.blade.php](resources/views/delivery/agent_portal.blade.php)
- [resources/views/hubs/inbound.blade.php](resources/views/hubs/inbound.blade.php)
- [resources/views/labels/thermal.blade.php](resources/views/labels/thermal.blade.php)
- [resources/views/layouts/app.blade.php](resources/views/layouts/app.blade.php)
- [resources/views/portal/index.blade.php](resources/views/portal/index.blade.php)
- [resources/views/shipments/create.blade.php](resources/views/shipments/create.blade.php)
- [resources/views/shipments/show.blade.php](resources/views/shipments/show.blade.php)
- [resources/views/tracking/public.blade.php](resources/views/tracking/public.blade.php)
- [resources/views/welcome.blade.php](resources/views/welcome.blade.php)
- [routes/api.php](routes/api.php)
- [routes/web.php](routes/web.php)
- [tests/Feature/ShipmentWorkflowTest.php](tests/Feature/ShipmentWorkflowTest.php)
- [tests/Feature/WorkspaceSecurityTest.php](tests/Feature/WorkspaceSecurityTest.php)

## Phase 2 — Counter checkout

- Completed the Zaventra-branded counter, manual weight pricing, configurable countries, categories, services, routes, charges, tax, ETA and document requirements.
- Bookings reuse the AWB and shipment services. The shipment, invoice, line item, and any initial payment commit atomically. Later payments and authorized reversals preserve the history. Sales are the same invoices and payment records, with branch-scoped filters and CSV export.
- Added A4 invoice and waybill, A4 or thermal receipt, and Code 128 label with browser print and PDF download.
- Verified 22 tests with 222 assertions, fresh and upgrade SQLite migrations, asset build, and Chrome booking, rate quote, partial and final payment, documents, barcode scan, tracking privacy, and branch access. Physical print and scan hardware await pilot validation.
- Brand reference: [Zaventra Holdings](https://www.zaventraholdings.com/). Demo currency XTS, tariff, country names, service labels, and checklists are fictional. Commercial licensing remains unresolved.

## Phase 3 — Branch custody

- Added branch staff administration, session revocation when access changes, audit entries, and branch-specific inventory permissions.
- Added a parcel movement ledger linked to shipment events. Checkout enters physical custody, scans receive or dispatch, and destination receipt can confirm parcels individually without advancing unscanned parcels. Duplicate scans do not double-count stock.
- Added opening, received, released and closing counts by branch/date, on-hand inventory, event history, damaged and missing exceptions, CSV and browser printing.
- Verified 24 tests with 255 assertions, SQLite upgrade and Chrome checkout through Northport dispatch and Southwick receipt. The opening import seeds current custody; older parcel history remains in the original shipment timeline.

## Phase 4 — Purchases and basic accounts

- Added supplier records, purchase quantities and costs, partial supplier payments, outstanding balances and branch-scoped views.
- Added paid operating expenses and cashier close by branch, date and currency, with opening cash, counted cash, tender totals and a variance. Same-day payment and expense postings lock after close.
- Counter invoices, customer payments and reversals, supplier bills, supplier payments and paid expenses post once to branch and currency accounts in the existing ledger. Existing counter invoices can be posted with the idempotent pos:backfill-ledger command.
- Verified 25 tests with 280 assertions on SQLite and MySQL 8.4, the SQLite upgrade, and Chrome supplier setup, partial payment, expense entry and ledger posting. Client confirmation remains required on posting accounts, cash close/reopen policy and supplier approvals.

## Phase 5 — Reporting and administration

- Added daily, monthly and custom branch reports from bookings, audited inventory movements, sales, receipts, purchases, expenses and branch ledger postings. Branch, date and AWB filters, CSV exports and print views are available.
- Financial figures keep currencies separate. Outstanding balances are calculated at period end; operating P&L uses posted revenue and expense entries excluding tax and tender transfers.
- Added customizable print headings, footer, address and logo with admin-only access and audit. New invoices snapshot their print profile. Postal codes are optional for addresses that do not use them.
- Verified 27 tests with 299 assertions on SQLite and MySQL 8.4. Chrome verified monthly and daily reports, CSV download metadata, settings and staff pages.

## Phase 6 — Final local acceptance and release preparation

- Added audited, manager-issued delivery codes. New counter codes are hashed, absent from public tracking and cleared on successful use. Delivery verification attempts are limited.
- Built Tailwind, Alpine and Chart.js from locked local packages and pinned the existing Lucide asset locally with its license. The browser acceptance run blocked all external HTTPS requests and completed successfully.
- Final SQLite suite: 28 passed with 313 assertions. The MySQL-only concurrency case was skipped on SQLite by design. Final MySQL 8.4.13 suite: all 29 passed with 327 assertions. Four concurrent workers submitted two distinct booking tokens twice each, resulting in two AWBs, two invoices, two payments, and four balanced journal entries.
- Chrome on MySQL verified booking, weight/ETA/checklist, split counter payment, printable documents and barcode, sales, branch separation, inbound and outbound scan, destination receipt, monthly reports and the ledger. Previous phase Chrome runs verified purchases, supplier payments, operating expenses, reports and settings.
- MySQL dump and restore rehearsal matched the source shipment, invoice and receipt totals, custody, and journal counts in a separate schema. See [user and operating guide](USER_GUIDE.md) for installation, backup, restore and release preparation.
- Local demo uses fictional information. Keep commercial release on hold pending the original upstream license and notice, client rules and acceptance, final security sign-off, and physical scanner/printer tests.

## Phase 6 follow-up — deployment readiness (2026-11-28)

- Resumed the existing `zaventra/phase-6` checkout at `f917dbd`; no completed POS module was rebuilt or replaced.
- Re-ran the full configured SQLite suite: 28 passed with 314 assertions; the opt-in MySQL concurrency test was skipped because this environment has no configured MySQL test schema. No database was reset or recreated.
- Browser-verified an isolated fictional demo: password login, dashboard, live weight-based quote, ETA and document checklist, full counter payment, booking, A4 invoice, Code 128 label, parcel inventory, reports and purchases/accounts. No browser console errors were recorded.
- Removed the legacy hardcoded `password` hint from the sign-in page and added a regression assertion to the workspace security test.
- Completed the private VPS runbook and deployment assets: immutable releases, separate staging/production MySQL accounts, encrypted backups, health checks, guarded provisioning, schema-aware rollback, Nginx/FPM/systemd configuration and recovery instructions.
- Forced debug mode off outside local development and added guarded staging seed, deployment validation and first-admin commands.
- Corrected the runbook's disposable MySQL test schema to `zaventra_verify` and documented that the opt-in concurrency test recreates only that isolated schema.
- Outstanding release gates remain unchanged: upstream MIT/copyright verification, commercial licensing, client business-rule confirmation and acceptance, physical scanner/printer testing, final security review, and an Ubuntu VPS rehearsal. The previous MySQL 8.4 result of 29 passed with 327 assertions remains the last recorded MySQL run.

## Phase 6 follow-up — endpoint verification (2026-11-29)

- Fixed commercial invoice generation: a stray query-builder argument produced invalid SQL and HTTP 500. The new regression verifies that each credit shipment is billed once, duplicate generation creates no invoice, and the detail page renders.
- Added numeric constraints for web route `id` and `payment` parameters. A permanent regression now checks 23 malformed numeric endpoints; all return 404 instead of reaching typed controller arguments and failing with HTTP 500.
- Completed isolated browser and merchant API verification across counter booking and payment, documents and Code 128 labels, scanning and branch custody, manifests, pickups, delivery and OTP proof, failure/RTO, COD deposit and settlement, billing, suppliers, purchases, expenses, cashier close, reports, settings, staff, and merchant tracking. A valid staff role update was saved and audited.
- Verified CSV exports for inventory, sales, reports and finance. CSV/Excel import is not implemented and remains an incomplete item from `todo.txt`; no import route or controller exists.
- Final configured SQLite suite: 30 passed with 348 assertions. The opt-in MySQL concurrency test was skipped because no MySQL verification schema is configured. Blade compilation, SQLite integrity checks and foreign-key checks passed. The final browser network audit contained no HTTP 500 responses; intentional malformed-route probes returned 404.
- The existing main demo database had four pending additive migrations. A consistent backup was saved to `storage/app/private/main-demo-before-migrations-20261129.sqlite`, then the migrations were applied without resetting or deleting data. The migrated database reports `integrity_check = ok` with no foreign-key violations, and the main demo remains available at `http://127.0.0.1:8004/login`.
- Release gates remain unchanged: upstream license and copyright verification, commercial licensing, client business rules and acceptance, physical scanner/printer testing, final security review, and an Ubuntu VPS rehearsal.

## Phase 6 follow-up — Vercel testing deployment (2026-11-29)

- Added the official Vercel container path for the existing Laravel app: FrankenPHP/Caddy, production Composer dependencies, a locked Node/Vite asset build, PHP MySQL/PDF/barcode extensions, writable runtime directories and database-backed sessions/cache.
- Added `Dockerfile`, `Caddyfile`, `vercel.json`, `.dockerignore` and `.vercelignore`. Both ignore files exclude environment files, local SQLite databases, demo backups, logs, compiled local caches, `vendor` and `node_modules` from deployment contexts.
- Added environment-controlled trusted proxy handling for Vercel's HTTPS proxy path. Proxies remain untrusted by default outside the container configuration.
- Documented a preview-only Vercel runbook in `DEPLOYMENT.md`: external MySQL, separate migrations, fictional local-environment seeding, stable preview keys, secure cookies, synchronous testing queues, ephemeral filesystem limits and no commercial production deployment.
- Validation passed: Vite production build, PHP syntax, `vercel.json` parsing, 85 application routes, Blade compilation, whitespace checks and the full SQLite suite (30 passed, 348 assertions, 1 MySQL-only test skipped).
- Authenticated and linked the existing Vercel project `logistics-zaventra`. Remote container builds succeeded from 203 deployment files; local SQLite databases, backups, logs, `vendor`, `node_modules` and environment files remained excluded.
- Initial CLI deployments were assigned to Production by project defaults and Vercel's first-deployment rule. Those temporary deployments and their domain aliases were removed; their URLs return 404. The runbook now requires `--environment=preview` and documents the one-time `--skip-domain` bootstrap procedure.
- The current deployment is Preview `dpl_Gt3aZwveua3juY5y5VmCnwpxqGp6` at `https://logistics-zaventra-nj8m81wta-gkaka2182-4460s-projects.vercel.app`. Its container build is Ready and `/up` returns 200 through Vercel's authenticated protection bypass.
- Corrected a malformed Preview `APP_KEY` without exposing its value. Runtime logs now confirm the remaining `/`, `/login` and `/track` HTTP 500 responses are the expected missing-MySQL blocker (`SQLSTATE HY000 2002`, default host `127.0.0.1`). No external preview database credentials are configured yet.
- Restored the local demo at `http://127.0.0.1:8004/login` to HTTP 200 and reran the full suite: 30 passed, 348 assertions, 1 opt-in MySQL concurrency test skipped. No local database, backup, environment secret or credential was uploaded.

## Phase 6 follow-up — TiDB-backed Vercel Preview (2026-11-29)

- Provisioned the disposable TiDB Cloud Starter database `zaventra_preview` in AWS Tokyo and configured the Vercel Preview with its MySQL-compatible port 4000 endpoint, dedicated credentials and TLS CA. The database password remained in Vercel Secret storage and was not printed or committed.
- Completed all 16 Laravel migrations and the fictional `LocalDemoSeeder`. Interrupted TiDB DDL required bounded, one-time recovery attempts because Vercel starts containers within approximately 30 seconds and can terminate idle instances after roughly 37 seconds; all temporary migration guards, chunking and initializer routes were removed afterward.
- Deployed the clean Preview `dpl_559fvKcRDw7BLT5xRQ59w4gZTkSD` at `https://logistics-zaventra-53jdgifdr-gkaka2182-4460s-projects.vercel.app`. It uses the permanent FrankenPHP command with no build-time or startup database mutation.
- Set Preview `APP_ENV=production`, retained secure cookies and database sessions/cache, and removed the now-unneeded Preview `DEMO_PASSWORD` Secret. Existing hashed fictional demo credentials remain valid. Vercel SSO Deployment Protection was later disabled only for public fictional-demo access; the deployment remains Preview-only and the Production domain remains unpublished.
- Verified `/up`, `/`, `/login` and `/track`, confirmed the temporary initializer returns 404, signed in as the fictional admin, and received HTTP 200 from the dashboard, POS, shipments, inventory, reports, finance, hubs, manifests and pickups. Final runtime logs contained no application errors or HTTP 500 responses.
- Re-ran the full configured SQLite suite after restoring the original migrations: 30 passed with 348 assertions and 1 opt-in MySQL concurrency test skipped. PHP syntax, route registration, whitespace checks and the clean source diff passed. The local demo database was not reset, deleted or migrated during this Preview work.
- Vercel remains testing-only. Commercial licensing, client business rules and acceptance, physical scanner/printer validation, final security review and the Ubuntu VPS rehearsal remain open release gates.

## Phase 6 follow-up — Preview performance (2026-11-29)

- Measured the public TiDB Preview before optimization: login GET took 2.55–3.66 seconds, login POST 6.93 seconds, and the admin dashboard 7.53 seconds. The runtime was in `iad1` while TiDB was in Tokyo.
- Pinned the Preview runtime to `hnd1` in `vercel.json`, matching the TiDB region. The optimized deployment is `dpl_4yDfwLvMvSzyYLQiupv1mP5StYSg` at `https://logistics-zaventra-px52pu17f-gkaka2182-4460s-projects.vercel.app`; response headers and deployment details confirm `hnd1`.
- Collapsed repeated admin and operations shipment aggregates into conditional-aggregate queries, combined COD totals, removed unused dashboard eager loads and removed an unused operations shipment query. Added a regression test covering dashboard totals, revenue, SLA and branch filtering.
- Removed the unused Lucide request from the login page, deferred Lucide on authenticated layouts, and anchored deployment ignore patterns so `public/vendor` assets are included without uploading Composer's root `vendor` directory. The previously missing Lucide asset now returns HTTP 200.
- Re-measured the optimized Preview: login GET took 0.67–1.13 seconds, login POST 1.55 seconds, and the admin dashboard 0.82 seconds. POS, shipments and reports remained below one second in the sampled requests. Public browser verification showed the login form with no console errors.
- Full configured regression suite: 31 passed with 360 assertions and 1 opt-in MySQL concurrency test skipped. No local or Preview database reset, destructive migration, secret disclosure or Production deployment was performed.

## Phase 6 follow-up — USDT-only currency (2026-11-29)

- Standardized new quotes, counter records, reports, documents, exports, notifications, settings, seeders and provisioning on USDT only. No FX conversion or currency selector was added, and stored monetary amounts are never recalculated.
- Added the additive `2026_11_29_000000_normalize_currency_to_usdt` migration. It changes currency metadata and POS ledger labels while preserving amounts and legacy `NULL` shipment currencies, and stops before changes if cashier-close or ledger-account collisions are found. Its down path intentionally cannot reconstruct historical currencies.
- Added regression coverage for USDT checkout and reports, rejection of other currencies, missing POS configuration, amount-preserving migration behavior, legacy shipment semantics and migration collision safety. Final configured suite: 34 passed with 391 assertions and 1 opt-in MySQL concurrency test skipped.
- Backed up the main demo to `storage/app/private/main-demo-before-usdt-20261128220717.sqlite`, then applied the migration without resetting or deleting data. Pre/post shipment freight remained `120.81`; invoice, payment and journal totals remained zero; all three legacy shipment currencies remained `NULL`. SQLite integrity and foreign-key checks passed.
- Applied the equivalent metadata-only migration to the fictional TiDB Preview after confirming no cashier-close or POS-ledger collisions. Company and POS metadata changed from INR/XTS to USDT; all transaction tables remained empty, seven standard ledger accounts retained a `0.00` balance, and migration batch 13 was recorded. No Preview secret was printed or committed.
- Updated `USER_GUIDE.md` and `DEPLOYMENT.md` for USDT-only operation and safe metadata migration. Vercel remains a public fictional Preview only; commercial Production and all existing release gates remain unapproved and open.

## Phase 6 follow-up — public tracking correction (2026-11-29)

- Corrected the public tracking timeline to render each milestone title, location, and description instead of blank text, and aligned the example AWB with the fictional `TL100003` fixture.
- Added regression assertions for milestone title and description rendering. Final configured suite: 34 passed with 393 assertions and 1 opt-in MySQL concurrency test skipped; Blade compilation and whitespace checks passed.
- Confirmed `TL100003` exists in the preserved local demo but not in the separate TiDB Preview. Inserted only that missing fictional shipment and its four milestones inside one transaction after a read-only preflight; no existing Preview record was overwritten or deleted. Public tracking now returns HTTP 200 with the AWB, status, locations, and descriptions, with no browser console errors.

## Phase 6 follow-up — shipment cancellation correction (2026-11-29)

- Removed the misleading manual “Transition Status” control. The shipment record now offers “Cancel Shipment” only for unpaid booked shipments and otherwise directs operational users to the scan, manifest, pickup, or delivery workflow.
- Replaced the generic HTTP 409 response with a clear redirect and session error when an ineligible cancellation is submitted directly. The server-side rule still rejects paid, partially paid, collected, and non-booked shipments without changing their status, custody, tracking events, invoice, or ledger.
- Added regression coverage for valid cancellation, hub-received shipment rejection, and paid booked shipment rejection. Final configured SQLite suite: 36 passed with 416 assertions and 1 opt-in MySQL concurrency test skipped; PHP syntax, Pint, Blade compilation, route registration, and whitespace checks passed.
- Pushed commit `49c370f` to GitHub and verified Preview deployment `dpl_DAxuonz1PoJcdiNsEbWyZANaJwm4` at `https://logistics-zaventra-5uyozrayv-gkaka2182-4460s-projects.vercel.app`. Repointed `https://logistics-zaventra-preview.vercel.app` to this Ready `hnd1` build and browser-verified public `TL100003` tracking with all four milestones and no console errors. The authenticated visual click-through could not be repeated because the in-app Browser panel was unavailable and no saved Preview session existed; the cancellation UI and server responses are covered by feature tests.
- Vercel remains a public fictional Preview only. Commercial licensing, client business-rule acceptance, physical hardware validation, final security review, Ubuntu VPS rehearsal, and commercial Production remain open release gates.
