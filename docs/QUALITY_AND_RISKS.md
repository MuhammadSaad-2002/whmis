# WHMIS Quality and Risks

This file tracks verification habits, current coverage, and code areas where
small mistakes can create money, stock, access, or deployment bugs.

## Verification commands

```bash
git status --short
php artisan route:list
php artisan test
npm run build
npm run format:check
```

Avoid `npm run lint` during documentation-only or narrow bug-fix work unless
rewrites are allowed, because the script runs `eslint . --fix`.

## Current test coverage areas

The feature test suite covers authentication, settings, dashboard, notifications,
users, roles, audit log, imports, purchase restock, sales reservation, sales
batch validation, sales incentives, booking flow, Booker scoping/linking,
returns, return cancellation, reports, report netting, stock movement reports,
samples, stock loans, license behavior, financial position, ledger statement
descriptions, list summaries, morph maps, and HTTP smoke coverage.

## Logic hotspots

- `BookerScopingTest` covers employee-profile bulk assignments, preservation of
  other Bookers and primary assignments, audit records, inactive/unlinked
  rejection, and booking submission against unassigned customers.

- HR: `HrModuleTest` covers payroll reconciliation, proration, leave/attendance
  conflicts, month-end dates, stale drafts, locks, duplicate posting/reversal,
  overpayment protection, self-service and audit privacy, reports and exports.
- HR calculations and limitations are documented in [HR_MODULE.md](HR_MODULE.md).
  Never treat salary payments/advances as a second payroll expense or change
  product COGS when posting HR. Apply HR schema before serving updated dashboards.
  Payroll duties are permission-separated, not mandatory two-person approval.
- Full-suite Excel exports may require `php -d memory_limit=512M vendor/bin/phpunit`
  (setting memory on the Artisan wrapper does not propagate to its test subprocess).
  `npx tsc --noEmit` now passes after correcting auth form type aliases and moving
  the welcome-page blend mode to CSS. Production Vite build is a separate check.
- `DistributionOperationsTest` covers scoped visits/repeat bookings, dispatch
  caps/corrections/retries/returns, collection balance parity and promises, role
  boundaries, setup messaging, and additive provisioning. Manual operations SQL
  is verified against a disposable MariaDB schema, not the working database.
  It also covers combined Booker/Salesman access, assignment isolation, weekly
  generation without duplicate tasks, and daily PDF pagination.
- Integrated distribution tests cover verified-collection commission for separate
  Booker/Salesman employees, partial verification, and payouts scoped to an invoice award.
  Finance approval regressions cover two-person posting, private evidence,
  transfers and statement checks, actual surplus, shortage repayment reversals,
  available invoice/receipt credit, refund corrections, commission cap and hold
  policies, and same-calculator split projections.

- Money math: `MarginCalculator` and `resources/js/lib/invoice-math.ts` must stay aligned.
- Stock mutation: `InventoryService` should remain the single mutation path.
- Purchase prices default from the latest posted purchase line for the selected
  warehouse, not the newest batch record or current stock. `PurchaseRestockTest`
  covers depleted batches, sample/loan exclusion, and preserving old rates
  when a new batch is posted.
- Posting/cancellation: invoice, return, sample, loan, and payment cancellation must reverse effects without losing history.
- Ledger: customer/supplier debit-credit meaning must stay consistent across sales, purchases, returns, and payments.
- Manual payment allocations must be checked against live invoice balances at
  submit time. `OpenInvoiceBalanceTest` covers stable ordering, excluded invoices,
  invalid allocations, and a persisted multi-invoice receipt.
- Payment invoice lookup uses `PaymentService::openInvoices`: original invoice
  amount minus completed payment allocations minus linked return amounts. Only
  posted sales returns count; cancelled returns/payments must restore capacity.
  Zero/negative balances are excluded. `OpenInvoiceBalanceTest` covers the
  reported paid-plus-returned invoice, partial/cancelled returns and supplier
  returns. Unlinked supplier returns remain party credits, not invoice credits.
- FIFO: sale posting depends on earliest expiry then id unless a batch is explicitly chosen.
- Bonus sales returns rely on ordered, intact sale stock movements. Post and
  cancel returns under the invoice lock. Do not cancel a sale that still has a
  posted return; that would restore the same stock twice. Keep physical return
  quantities separate from billed-quantity, discount and tax calculations.
- Incentives: rules fill line fields; posting math should not special-case incentive internals.
- `CustomerMonthlyIncentiveTest` covers append-only monthly rule versions,
  exact invoice-date filtering with whole-month balances, full-payment
  eligibility, PDF totals, field role restrictions and payout isolation from
  sales incentive rules, trade receivables and inventory.
  The Financial report reuses that projection and is tested for date scope,
  whole-month payout balances, export contents, and permissions.
- Reports: netting returns, bonus quantities, sample/loan segregation, and PHP date grouping exist to keep SQLite tests and MySQL production aligned. Keep invoice-cohort reports distinct from transaction-date activity reports, and always net returned COGS with returned revenue. The Stock on Loan report uses `loan_date`, groups rows by product, includes settled loan transactions, and derives dated returns from stock movements while loan items retain aggregate quantities. Dashboard period figures and charts must use the selected range and `ReportService` math so posted credit/debit notes are deducted consistently.
- Stock-loan return history is derived from the append-only stock movements and
  aggregated by product/day. Do not substitute `closed_at` for a physical return
  date. Cancellation stock reversals share return movement types; cancelled
  loans must not be presented as ordinary returned loans. The Stock on Loan
  period filters loan dates, while return dates and balances reflect current
  lifetime activity for the matching loans.
- `SupplierPurchaseValueReportTest` covers posted bonus cost, return reversal,
  supplier splits on mixed invoices, archived products, and export reconciliation.
- Report visualizations are views of the returned rows and totals; they must not
  recalculate or replace server-authoritative financial values. Ranked chart
  definitions are supplied by `ReportVisualizationService` to both Inertia and
  PDF exports, while PDF SVGs are generated server-side for Dompdf compatibility.
- `CustomerReceiptReport` separates completed incoming money from allocations
  that settle invoices. Never sum salesman-reported or counted cash, count
  applied credit twice, or treat an employee shortage as money received. Receipt
  reports use payment dates; Sales Register receipts follow the selected invoice
  cohort regardless of receipt date. Tests cover shortages, reversed receipts,
  linked credits, on-account receipts and historical opening matches.
- Generic report PDFs reserve a real page margin and draw the footer on the
  PDF canvas after pagination. Don't reset the HTML root margins in report
  CSS; `ReportPdfLayoutTest` checks separation in portrait and landscape.
- The executive dashboard's period-only request must not query aging, loans or
  inventory. `ExecutiveDashboardTest` covers this request and checks that
  batched customer aging still matches the individual ledger calculation.
- Search pickers: keyboard highlight scrolling must not be overridden by hover events when a highlighted row scrolls beneath a stationary pointer.
- Permissions: frontend hiding is convenience only; route middleware is the boundary.
- License: Super Admin must not be locked out.
- Morph maps: any new morph model must be registered before production use.

## Evidence-backed risks

- `.cpanel.yml` now chains critical migration/provision/cache/doctor steps. It
  does not make a live deployment atomic; production workflow checks and a backup
  are still required. Doctor checks setup, not financial reconciliation or restore.
- `vendor/` and `public/build` are intentionally committed for cPanel. Package or frontend changes must update and commit the generated/runtime assets needed by production.
- `CLAUDE.md` contains important existing architecture rules. Keep this docs set and `CLAUDE.md` synchronized or future agents may follow stale guidance.
- The route inventory is large, so route/permission changes should be checked with `php artisan route:list` and at least targeted HTTP tests.
- Manual SQL files in `database/manual/` can drift from migrations if schema changes are made without updating both paths.
- Permission-only DB changes can be missed in production if they do not have a
  manual seed SQL file for phpMyAdmin imports.
- Untracked workspace state can exist. Do not clean or reset files unless explicitly asked.
- Verify workspace Back with an applied list filter and a scrolled list. A dirty
  editor must not close on navigation, **Close all**, or logout without consent.
  Save Draft must check for a successful save, not just a successful HTTP redirect.

## Safe-next-work notes

- Add an explicit docs update checklist to future feature PRs or commits.
- When introducing a new report, write tests for totals, return netting, filters, and export shape.
- When introducing a new stock flow, test stock movements, batch quantities, cancellation, and ledger/payment isolation.
- When changing stock-loan people fields, test loan-in internal users separately
  from loan-out outside-party text names and internal handler users.
- When changing permissions, test both route access and frontend navigation/control visibility.
- When changing database schema or seed data, update migrations/seeders and the
  matching `database/manual/*.sql` production import file in the same commit.
- When changing deployment, test the production-like path: committed assets, committed vendor changes, `.cpanel.yml`, migrations, seeders, and `.env.production.example`.
