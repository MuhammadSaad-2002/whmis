# WHMIS Functionality Index

Payment allocation lookups show only positive invoice balances after completed
payments and linked returns. Posted sales return credits and purchase return
debits reduce the amount due; cancelled sales returns and cancelled payments
are excluded. This calculation uses existing records, including historical
returns, without altering invoice totals or ledger entries.

This inventory describes the current product surface and the code areas most
likely to matter when changing each module.

## Overview and workspace

- Dashboard: `/dashboard`; Booker users receive their own-data dashboard, while users with `dashboard.executive` receive Executive Overview. Its period menu defaults to 12 months and includes Today, Yesterday, This Month, Last Month, rolling 3/6/9/12 months, Year to Date, and a custom date range. Both ends are inclusive and presets use Pakistan business dates. Period KPIs and the sales/profit/margin and stock build-up charts use posted sales net of credit notes and purchases net of debit notes. Rankings use their underlying product and customer profitability reports; percentage shares use the total positive net revenue for that report's population. Top Products switches between revenue and share; chart legends toggle series. Recent Sales filters, searches and sorts the latest eight invoices.
- Receivables aging, loan quantities, expiring in-stock batches, invoice pipeline and staff balances are current snapshots. Working-capital days are estimates using current balances and the selected period's sales, COGS and purchases; missing activity yields no estimate.
- Period changes request only date-dependent dashboard props. The original view,
  chart legends, and invoice search remain in place while the update loads.
  Snapshot cards keep their timestamp; **Refresh dashboard data** in the period
  menu updates them without navigating away. Charts draw immediately on first
  load, then animate data changes unless reduced motion is enabled.
- Executive Overview's Export PDF opens a server-generated report for the applied date range. Charts appear before the detail tables.
- The Executive Overview **Sections** menu can hide or show the Operational snapshot and Needs attention independently. Both start visible; the browser remembers choices for each account on that device.
- Top Products shows full product names in ranked rows, with exact net revenue or percentage share beside each bar. Share uses all positive product net revenue for the selected period, not only the rows shown.
- Workspace: `/workspace`. Ordinary links and the top bar navigate in the
  current view. **Back** restores the previous screen's list filters and scroll.
  Desktop booking, sale, and purchase rows have a separate **Open in workspace
  tab** action for comparing records. The strip appears only when multiple tabs
  are open and is hidden on phones and narrow tablets. Tab URLs restore only in
  the same authenticated session and browser tab; a new login starts at home.
- Reopening the login screen while still signed in returns the user to the
  workspace, which picks a landing page their account can access.
- Booking, sale, and purchase drafts prompt **Stay**, **Discard**, or **Save
  Draft** before leaving, closing a workspace tab, or logging out. A failed
  save keeps the editor open. The browser shows its own warning for browser
  close or reload.
- All roles use the top bar. Wide screens show permitted **Daily Work** links
  with remaining pages under **More**. Narrow screens use **Pages**.
- **Search pages** in the top bar (Ctrl+K or Cmd+K) finds allowed pages and
  individual reports by name. Selecting a result opens it in the current view
  and respects the same unsaved-draft prompt as ordinary navigation.
- Field Bookers can change the workspace appearance, but their profile and
  signed-in password settings and account deletion are not self-service.
- Navigation source: `resources/js/components/nav-config.ts`.

## Monetary totals

New booking, sales and purchase invoice totals are saved to the nearest rupee
(50 paisa rounds up). The rounding difference is saved separately from prices,
taxes and line amounts. New cash and bank payments also save whole-rupee totals;
their exact tender is retained for Cash & Bank and reconciliation. Allocations
retain paisa, including when paying a fractional legacy balance. A rounding
difference alone cannot be refunded as customer credit.

Return totals for newly rounded invoices apply rounding to the credit/debit
note, not the product lines; the last monetary return can settle the remaining
invoice amount. Historical posted documents are not rewritten. Live reports
sum the selected data and round the final monetary aggregates for the screen
and exports, without rounding each detail row or storing stale filter totals.

## Actual customer receipts in reports

- **Actual Customer Receipts** filters completed customer receipts by payment
  date (PKT) and optionally by customer, including on-account receipts. Salesman
  reports and counted cash are not receipts until Finance verifies and posts
  them. Reversed and non-cash payments are excluded; employee shortages are
  separated from the money received. Amounts are before customer refunds.
- **Sales Register** filters by invoice date and shows lifetime actual money
  allocated to those invoices alongside their current outstanding amounts.
  **Customer Sales**, **Booker Sales / Performance**, **Monthly Sales & Profit**
  and the **Executive Dashboard** show actual receipts by payment date. Booker
  reports count only amounts allocated to attributed invoices.
- **Daily Payment Reconciliation** and **Daily Collection Summary** distinguish
  money received from amounts settled on invoices, including in PDF and CSV
  exports. Their day filter is the salesman's reporting day; the receipt may
  have been posted on a later date. The invoice summary and Net Position PDF
  also show actual money, non-cash settlement, and applied credit separately.
- Posted sales, profits, and stock continue to follow invoices and returns.
  Receipts are not allocated to products or supplier lines. No inventory,
  accounting, or commission posting rules have changed.

## Master data

The Products, Customers, Suppliers, and Product Categories lists share the Sales
Invoices register styling, including a compact-row toggle and filter-aware
search, pagination, and empty states. The Sales and Purchase Returns, Incentive
Rules, and HR registers use the same layout. Booking & Delivery Schedules uses
the same header and filter tabs while retaining its inline schedule editor.

- Suppliers: `/suppliers`; implemented by `CompanyController` and `Company`.
- Categories: `/categories`; implemented by `ProductCategoryController`.
- Products: `/products`, product import, and product template download.
  Product editors can turn off **Show to Bookers** per product. The default is
  on. This hides products from field Booker searches and new orders without
  deactivating the product for staff or changing saved orders.
- Customers: `/customers`, customer import, template download, primary Booker, assigned Bookers, and assignment audit.
  Customer managers can record the drug license expiry date and attach or replace a
  PDF, JPEG, PNG, or WebP (up to 10 MB) in the Add/Edit Customer form. Authorized
  users can download it from the register, which also flags expired licenses.
  These details are hidden from field Bookers and do not block bookings.
- Incentive rules: `/incentives`; supports global, supplier, product, and customer scopes.

## Transactions

The [integrated distribution workflow](INTEGRATED_DISTRIBUTION.md) covers split
booking invoices, batch pickup and custody, Salesman Workday, daily collection
verification, Cash & Bank, refunds, and employee commissions.

- Booker Workday (`/booker/workday`): assigned-customer visit planning, account
  balances, customer-preselected bookings and repeat quantities at current prices.
- Daily Staff Activity (`/staff-activity`): Super Admin report under People & Payroll.
  Only Bookers and Salesmen with active logins appear in the report and its staff filter.
  A Pakistan business date shows bookings made, posted sales, recorded delivery
  units (including bonuses), reported/submitted/verified collections, calculated
  and earned commissions, payouts, and commission payable through that date.
  The summary cards follow the role and staff filters. A shared invoice can appear
  under more than one employee, but is counted once in the sales and delivery summaries.
  Use Employee Commissions and Finance Approvals to review or request an actual payout.
- Employee Commissions (`/commissions`): the selected employee's all-time payout,
  earnings, and recovery balances, with invoice earnings and history tabs and
  the live rate register. New rate versions default to verified collections.
  Once due, commission can be requested for an individual invoice award; payout
  and recovery requests still go through Finance Approvals.
- Dispatch (`/dispatch`): posted invoice picking/packing, staff assignment, dated
  partial delivery attempts, corrections, return-settled closure and basic picking
  list printing. Tracking does not move stock or create payments.
  Salesmen work their assigned deliveries, and Admins can set customer booking
  and delivery weekdays and print a daily stop sheet per assignee.
  My Deliveries defaults to today (PKT), with older open assignments carried
  forward. Use Filters to view another day. In both My Deliveries and My Workday,
  fully delivered and settled invoices and closed deliveries move to a collapsed
  Completed deliveries section. Reported collections still awaiting Finance do
  not count as settlement.
  The Admin queue offers a live stage pipeline, board, sortable list, invoice
  activity preview, and a picking PDF for pending or picking invoices. The
  individual delivery detail also exports its recorded picking or delivery
  quantities for Admins and the authorized Salesman. Stage changes still run
  through the individual delivery workflow.
- Collections (`/collections`): live positive invoice balances, return/payment
  breakdown, overdue/latest-follow-up filters, responsible staff and promises.
  Follow-ups do not settle invoices. See [DISTRIBUTION_OPERATIONS.md](DISTRIBUTION_OPERATIONS.md).

- Purchases: list/create/edit/post/cancel/duplicate/print under `/purchases`.
  The register shares the Sales Invoices layout, with status counts, supplier
  and invoice search, purchase type, date presets, sorting, and row density.
  Returns in the summary keep their existing supplier/date scope.
  The purchase document has a compact header, scrollable item grid, and pinned
  totals. Posting from New saves a draft before using the standard posting
  checks; posted invoices use stored totals and show a stock and margin summary.
  When selecting a product, the purchase, trade, and retail rates default to
  its latest posted purchase in that warehouse, even if the stock is sold out.
  Products with no posted purchase use their product master prices. New rates
  on a posted purchase become the next defaults; earlier invoices and separate
  batches keep their rates. Sample and loan batches are not purchase-restock options.
  Supplier balances on the document require ledger access.
- Sales: list/create/edit/post/cancel/print/summary/net-position under `/sales`.
  The list includes status counts, date presets, sortable net-of-return figures,
  an invoice preview, CSV export, a PDF for the current filtered page or selected
  rows, and posting selected drafts. Posting
  still requires `sales.post` and uses the same stock and credit checks as the
  invoice editor.
- Bookings: draft, submit, approve, reject, cancel, and convert to linked draft sales invoice.
  The booking list shares the Sales Invoices styling, with status counts and
  values, customer and date filters, sorting, and mobile cards with timestamps.
  List rows, counts, and values all use the same Booker scope.
- In booking, sales, purchase, and both return item grids, Up/Down move between existing rows without changing values. They stay in the same field when available; Enter and Add Row still create new rows.
- On phones and tablets the booking form puts customer selection above compact
  product cards. Product selection opens a touch-friendly picker with pack size,
  stock status, and separate trade and retail prices. Search stays above the
  scrolling results. Each booking line keeps quantity, bonus, unit price,
  incentives, and line total within reach. Optional
  details and adjustments expand on demand, and Discount/GST validation errors
  expand their fields automatically. Read-only bookings show item values as text.
  The footer keeps the total and enabled workflow actions visible, with a
  collapsible subtotal breakdown. Desktop retains its grid and keyboard shortcuts.
- Booking lists show first-save and latest-change timestamps, with current-status
  time. On phones and tablets, bookings appear as cards with collapsible filters
  and timestamp details. The desktop table retains keyboard navigation.
  The form's expandable activity panel shows creation, last draft save,
  submission, approval/rejection, conversion, and cancellation in Asia/Karachi
  (PKT), independently of the business booking date. This is a milestone summary,
  not a log of every draft save. Unknown historical times remain unrecorded.
- Reopened bookings load supplier, current retail price, and live stock for the
  booking warehouse using the same quantity aggregation as the product picker.
  Saved quantities, bonuses, trade prices, discounts, tax, remarks, and incentive
  selections remain on the booking items; displayed stock is current, not a
  historical stock snapshot or reservation.
- The field-Booker booking form hides booking date, warehouse, and supplier
  labels (including product search); booking approvers retain these details.
  Hidden date/warehouse values are retained, and stock/retail remain visible.
  The incentive picker wraps mobile rule details, bounds its scroll area to
  the viewport, and provides a Done button without changing rule eligibility.
- Returns: sales and purchase return flows under `/returns`; lookups expose returnable invoice/item data.

## Samples

- Sample receipts: free-of-charge stock in from supplier, draft/edit/post/cancel/print.
- Sample issues: free-of-charge stock out to customer, draft/edit/post/cancel/print.
- Sample flows do not create money or ledger entries; they use segregated stock.

## Stock loans

- Loan stock in and out use `/loans/in` and `/loans/out`.
- Flows support create/edit/post/record return/cancel/close.
- Loan stock is segregated from normal stock and reports outstanding stock by partner and product. Loan reporting and dashboard totals keep loan-out and borrowed-in quantities separate; the report can filter and group by direction.
- Loan stock out stores outside-party requested/received people as text names,
  while request-received-by and handed-over-by remain internal user fields.

## Inventory

- Inventory summary: `/inventory` uses the Sales register styling with stock
  totals, low-stock and supplier filters, a sortable table, and mobile cards.
  The all-inventory value stays global; quantity and table totals use the active filters.
- Batches: `/inventory/batches`.
- Movements: `/inventory/movements`.
- Adjustments: `/inventory/adjustments`.
- All stock changes should pass through `InventoryService`.

## Finance

- Payments: `/payments`; the register shows completed receipt/payment totals and net movement, with filters for direction, payment/receipt number, method, and date. Mobile uses payment cards. Recording, allocation, and cancellation are permission-gated.
- Ledger position: `/ledger/position` and PDF export.
  The PDF opens with a chart summary; receivables, payables, and payment activity
  tables start on page two and continue if necessary.
  Expand a customer or supplier for unpaid documents. The date window filters paid
  amounts and the payments log, not the current ledger balances or aging. The
  settlement planner is a preview and does not record transactions.
  The shared payment form fills allocations oldest invoice date first, then invoice
  ID; staff can override them or leave funds on account. Editing the total restores
  automatic allocation.
- Customer statements: `/ledger/customers/{customer}` and PDF.
- Supplier statements: `/ledger/suppliers/{company}` and PDF.
- Ledger is morphic across customers and suppliers.

### Customer monthly incentives

Finance & Recovery → Monthly Incentive Rules (`/customer-incentives/rules`)
lists named rules by customer and product. Create the same rule for one, several,
or all currently active customers in one step. Each customer receives their own
rule history; existing rules for the same scope are left unchanged, and customers
created later are not automatically included. Add a new version from a later open
or future month to change an existing rule. History shows each
saved version, its effective month and who recorded it. Product rules override
the all-products rule; a no-incentive version can exclude a product. Initial
rules can be backdated for setup where they won't affect posted payouts.

Finance & Recovery → Customer Incentives (`/customer-incentives`) calculates
matching sales automatically and groups them by customer and invoice month.
Filter by exact invoice dates (up to two years) and optionally by customer.
Open a customer to see the applied rule, product totals, invoice and MP
references, full-payment status, billed and returned units, net charges and
each line's incentive. Bonus units are excluded. The date filter changes the
matched sales and estimates, not the full-month amounts already paid or payable.
Percentage rates use the price actually charged across those units, after line
and invoice discounts and tax, before invoice round-off.

An invoice unlocks only when verified cash or bank receipts cover its net amount
in full. Partial payments, unverified collections, and non-cash credits or
shortages do not unlock it. Late receipts unlock the original invoice month.
Eligibility honors the existing stored whole-rupee settlement rounding.
Payables are available after month-end. The plain PDF lists the customer, date
range, product quantities, rates, amounts and comma-separated MP invoice
references. It ends with a blank stamp box and a receiver signature line, and
uses the filename `monthly-incentive-<customer>-<yyyy-mm>.pdf`.

Use **Record historical payout** for a payment already made: it records its
actual date, amount and reference without moving cash again. **Post payout**
records a new payment against the selected Cash & Bank account. The customer
ledger shows a separate incentive summary without changing trade receivables.
Returns or reversals can change the preview; prior payouts are retained and any
excess is flagged for review, not automatically recovered.

## Reports

Reports are registered in `ReportService::catalog()` and rendered by the generic
reports page/export pipeline. The reports centre groups report definitions by
business area, and report datasets can declare a `group_by` field for grouped
table presentation.

**Financial → Monthly Customer Incentives** defaults to the last completed
month and supports an exact invoice-date range and optional customer filter.
Quick ranges use the current Pakistan business date. Invalid dates show an
error without clearing the draft filters or replacing the applied report.
The report includes customer/month balances, product calculations with MP
references, and payout history. The balances cover the full incentive months;
only earned/waiting values and product detail are limited to the selected
invoice dates. The report supports charts and Excel/PDF exports.

`product-sales` is an invoice-cohort profitability report: the date range selects
sales invoices, then every posted return against those invoices is netted from
quantity, revenue, and COGS. `product-sales-daily` remains an activity-by-date
report and buckets returns on their actual return date.

`all-time-product-cogs` has no date range. It presents lifetime billed quantity,
bonus units, returned quantity, net quantity sold, gross COGS, return COGS, and
net COGS per product, with grand totals and an optional supplier filter.

**Supplier Purchase Value & Net Sales** lists all-time posted sales by supplier
through today's Pakistan business date. Products appear first, showing billed,
bonus, and returned units and **Purchase Value** (posted COGS net of return cost).
The second table shows one row per invoice/supplier with the sale date,
customer, invoice-level remarks, purchase value, the full invoice total, and the supplier’s
net sale value. Supplier revenue includes its proportional share of header
discount and tax, less posted return credits. Product and invoice purchase
totals reconcile; full invoice totals are not added across suppliers. Excel
and PDF include both sections. For a single supplier, neither table repeats
the supplier column, and the PDF highlights the supplier in its header.
The closing summary shows total purchase value, total net sale value, and
gross profit before operating expenses.
Archived products remain in sales history.

`all-time-purchases-stock` (Reports → Inventory → All-Time Purchases, Sales & Stock)
shows one row per product and a grand total. Its only filter is the product's
supplier, with no supplier column. Net Purchased and Net Sold include bonus units
and deduct effective purchase and posted sales returns respectively. On Hold
counts all draft sales invoice units, including drafts without reservations.
Stock on Hand adds available and reserved batch stock. Available Now reads the
live available quantity, which already accounts for reservations and stock
movements. Both stock columns exclude sample and borrowed-in stock. Excel and
PDF use the same figures.

`stock-on-loan` uses `stock_loans.loan_date` as the transaction date and returns
one row per loan item within the selected period. Posted, partially returned,
returned, and closed loans are included; pending drafts and cancelled loans are
excluded. Rows are grouped by product and ordered by date, then show direction,
loan number, partner, quantities, and the people involved. For loan-out rows,
`Received By` is the outside-party name while `Request Received By` and
`Handed Over By` are internal WHMIS users. For loan-in rows, `Received By` is the
internal WHMIS receiver. The returned quantity remains the aggregate stored on
the loan item. Return dates and quantities come from append-only stock movements,
grouped by product and calendar day. The register shows the latest physical
return date; the loan detail shows the complete dated return history, even after
the loan is fully returned and editing is disabled. A separate closure date is
shown when a loan is manually closed, since closure does not itself move stock.
The report also totals units received on loan, sent on loan, received back,
and returned to the partner separately, so opposite flows are not combined.
The report date range selects loans by loan date; their return dates and current
balances can be later than the selected range. Loan-in means stock received from
the partner and returned to them; loan-out means stock sent to the partner and
received back from them. Cancelled loans are excluded from the report because
their inventory reversals are not ordinary returns.

Current report keys:

- `sales-register`
- `product-sales`
- `all-time-product-cogs`
- `all-time-purchases-stock`
- `product-sales-daily`
- `customer-sales`
- `booker-sales`
- `incentives-given`
- `purchase-register`
- `supplier-purchases`
- `bonus-analysis`
- `stock-position`
- `stock-movement`
- `expiry`
- `sample-stock`
- `sample-movement`
- `sample-issue-product`
- `sample-issue-recipient`
- `slow-fast-moving`
- `stock-on-loan`
- `outstanding`
- `supplier-payables`
- `profit-by-month`

Adding a report should mean one catalog entry, one service method, and tests for
its aggregation/netting behavior.

The shared report screen adds four headline totals when totals are available,
report-specific ranked charts with metric/top-count/order controls, and a sticky
scrollable table with a frozen first column. Report filters live in a compact
collapsible panel: dates, entity selections, direction, expiry, and ordering are
all staged locally and only update the report when **Apply Filters** is clicked.
Cancel discards staged changes, while date quick presets only prepare the range
for the same explicit apply action. Excel and PDF continue to use the same
server-authoritative report rows and totals. PDF exports include server-rendered
SVG visualizations: a top-10 ranked chart for reports with ranked metrics and a
sales/profit trend graph when the report supplies time-series chart data.
Negative report values are highlighted and carry an information tooltip that
explains the likely row-level cause from revenue, returns, COGS, quantities, or
balances. PDFs render the same negative values in red with a printable guide.

## Human Resources

- `/hr/employees`: employee/Booker register and profiles; salary versions on profiles.
- Booker profiles include searchable bulk customer assignment through
  `/hr/employees/{employee}/customers`; active assignments populate new bookings.
- `/hr/attendance`: dated attendance, overtime, corrections before payroll lock.
- `/hr/leave`: leave requests, approvals, rejections, cancellations.
- `/hr/payroll`: monthly draft generation, review, approval, posting, reversal.
- `/hr/finance`: salary payments, recoverable advances/repayments, reversals.
- `/hr/settings`: departments, designations, annual leave policy.
- `/hr/my-profile`: linked employee self-service, own leave requests and payslips.
- `/hr/payslips/{item}/pdf`: posted/cancelled payslip PDF, owner or payroll viewer only.
- Eight `hr-*` reports are registered by `HrReportService` under Human Resources,
  with generic Excel/PDF export and selected ranked charts.
- Financial position includes employee advances/payables/cash; dashboards and
  monthly profit report show payroll expense and profit after payroll separately
  from sales contribution. See [HR_MODULE.md](HR_MODULE.md) for formulas and limits.

## Administration

- Users: create/update/password/toggle/delete.
- Roles: create/update/delete and sync permissions.
- Permission catalog: view grouped permissions and role membership.
- Audit log: view model/admin events.
- Booker assignments: append-only customer-to-Booker assignment history.
- License: Super-Admin/vendor-managed activation and current key history.

## Notifications and imports

- Notifications: bell API under `/notifications`, read/read-all actions, and `SystemAlert`.
- Scheduled alerts: `whmis:check-alerts` for low stock, expiry, and overdue signals.
- Imports: product and customer Excel imports with templates and per-row error handling.

## PDFs and documents

- Purchase invoice, sales invoice, statements, sales net position, financial position, executive dashboard, samples, and generic reports use Blade PDF views under `resources/views/pdf/`.
- Operational PDFs (invoices, statements, samples, dispatch, and payslips)
  share `pdf.partials.document-style` and the numbered PKT footer. Page
  orientation is chosen per document. Report and chart templates are separate.
- Daily Payment Reconciliation and Daily Collection Summary offer a tabular PDF
  for the applied Pakistan business date. Reconciliation respects the salesman
  filter; the personal summary only includes the signed-in Salesman's reports.
  These PDFs use saved counts and recorded payments, never unsaved screen inputs.
- The sales invoice summary and net-position PDF show original stock out as
  billed plus bonus units. A sales return can restore either or both. Bonus
  returns reverse COGS but issue no customer credit. An invoice is fully
  returned only once all billed and bonus units have been returned.
