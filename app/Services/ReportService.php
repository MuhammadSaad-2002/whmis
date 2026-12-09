<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\LedgerEntry;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceItem;
use App\Models\SalesInvoiceItemIncentive;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\SampleIssue;
use App\Models\SampleIssueItem;
use App\Models\StockLoan;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Registry-driven report engine. Every report returns the same shape:
 * ['columns' => [{key,label,align,format}], 'rows' => [...], 'totals' => [...], 'chart' => ?array]
 * The generic reports/show page, the xlsx export, and the PDF all render it.
 *
 * Calendar buckets are assigned in PHP; grouped SQL uses expressions shared
 * by SQLite tests and MySQL production.
 */
class ReportService
{
    public function __construct(private readonly LedgerService $ledger, private readonly CustomerReceiptReport $receipts) {}

    public static function catalogFor(User $user): array
    {
        return array_filter(self::catalog(), fn ($meta) => ! isset($meta['permission']) || $user->can($meta['permission']));
    }

    /** Report metadata for the hub and controller validation. */
    public static function catalog(): array
    {
        return [
            'sales-register' => ['title' => 'Sales Register', 'category' => 'Sales', 'description' => 'Posted invoices by invoice date, with actual receipts and current balances', 'filters' => ['date_range', 'customer']],
            'product-sales' => ['title' => 'Product Sales & Profitability', 'category' => 'Sales', 'description' => 'Sales invoices dated in the period, net of every valid return against those invoices, with return COGS shown separately', 'filters' => ['date_range', 'supplier']],
            'all-time-product-cogs' => ['title' => 'All-Time Product Sales & COGS', 'category' => 'Sales', 'description' => 'Lifetime quantities sold and cost of goods sold per product, net of posted returns', 'filters' => ['supplier']],
            SupplierPurchaseValueReport::KEY => ['title' => 'Supplier Purchase Value & Net Sales', 'category' => 'Sales', 'description' => 'All-time purchase value of sold and bonus units, followed by the sales invoices for each supplier.', 'filters' => ['supplier']],
            'product-sales-daily' => ['title' => 'Daily Product Sales', 'category' => 'Sales', 'description' => 'Per product, per day: qty, bonus given, revenue, cost and profit (net of returns). Cost includes the bonus units shipped free, so profit is true.', 'filters' => ['date_range', 'supplier', 'product']],
            'customer-sales' => ['title' => 'Customer Sales & Profitability', 'category' => 'Sales', 'description' => 'Posted sales, profit, actual receipts and current balances per pharmacy', 'filters' => ['date_range']],
            'booker-sales' => ['title' => 'Booker Sales', 'category' => 'Sales', 'description' => 'Posted sales and actual allocated receipts attributed to each Booker', 'filters' => ['date_range']],
            'incentives-given' => ['title' => 'Incentives Given', 'category' => 'Sales', 'description' => 'Incentive rules granted to customers: times applied, invoices, and Rs value', 'filters' => ['date_range', 'customer']],
            'purchase-register' => ['title' => 'Purchase Register', 'category' => 'Purchases', 'description' => 'Every posted purchase invoice in a period', 'filters' => ['date_range', 'supplier']],
            'supplier-purchases' => ['title' => 'Supplier Purchases', 'category' => 'Purchases', 'description' => 'Purchase volume and margin per supplier', 'filters' => ['date_range']],
            'bonus-analysis' => ['title' => 'Bonus Analysis', 'category' => 'Purchases', 'description' => 'Bonus received vs bonus given away per product', 'filters' => ['date_range']],
            'stock-position' => ['title' => 'Stock Position', 'category' => 'Inventory', 'description' => 'Current stock and value at cost', 'filters' => ['supplier']],
            'all-time-purchases-stock' => [
                'title' => 'All-Time Purchases, Sales & Stock',
                'category' => 'Inventory',
                'description' => 'Purchased and sold units include bonus units and reflect returns. On Hold includes all draft sales invoices. On Hand includes reserved stock, and Available is stock free of reservations.',
                'filters' => ['supplier'],
            ],
            'stock-movement' => ['title' => 'Stock Movement', 'category' => 'Inventory', 'description' => 'Per-product opening, purchases, billed vs bonus units sold, closing and value at cost', 'filters' => ['date_range', 'supplier', 'product']],
            'expiry' => ['title' => 'Expiry Report', 'category' => 'Inventory', 'description' => 'In-stock batches by expiry window', 'filters' => ['expiry_window']],
            'sample-stock' => ['title' => 'Sample Stock', 'category' => 'Samples', 'description' => 'Free-sample stock on hand per product and batch (segregated from actual stock)', 'filters' => ['supplier', 'product']],
            'sample-movement' => ['title' => 'Sample Stock Movement', 'category' => 'Samples', 'description' => 'Per product: opening, samples received, issued from sample stock, and closing sample balance', 'filters' => ['date_range', 'supplier', 'product']],
            'sample-issue-product' => ['title' => 'Sample Issues by Product', 'category' => 'Samples', 'description' => 'Samples given away per product: quantity and cost value (Rs 0 when drawn from sample stock)', 'filters' => ['date_range', 'supplier', 'product']],
            'sample-issue-recipient' => ['title' => 'Sample Issues by Recipient', 'category' => 'Samples', 'description' => 'Samples given away per customer / recipient: quantity and cost value', 'filters' => ['date_range', 'customer']],
            'slow-fast-moving' => ['title' => 'Slow / Fast Moving', 'category' => 'Inventory', 'description' => 'Products ranked by quantity sold in a period', 'filters' => ['date_range', 'order']],
            'stock-on-loan' => ['title' => 'Stock on Loan', 'category' => 'Loans', 'description' => 'Loans dated in the period, with received/sent quantities, dated returns and current balances', 'filters' => ['date_range', 'direction', 'supplier', 'product']],
            'outstanding' => ['title' => 'Outstanding & Aging', 'category' => 'Financial', 'description' => 'Receivables per customer with aging buckets', 'filters' => []],
            CustomerReceiptReport::KEY => ['title' => 'Actual Customer Receipts', 'category' => 'Financial', 'description' => 'Completed customer cash and bank receipts, excluding non-cash settlement and employee shortages', 'filters' => ['date_range', 'customer']],
            CustomerMonthlyIncentiveReport::KEY => ['title' => 'Monthly Customer Incentives', 'category' => 'Financial',
                'description' => 'Customer and product incentives, payments, and balances by incentive month', 'filters' => ['date_range', 'customer'],
                'permission' => 'view-customer-incentives'],
            'supplier-payables' => ['title' => 'Supplier Payables', 'category' => 'Financial', 'description' => 'What you owe each supplier', 'filters' => []],
            'profit-by-month' => ['title' => 'Monthly Sales & Profit', 'category' => 'Financial', 'description' => '12-month trend of posted sales, costs, operating expenses, profit and actual receipts', 'filters' => []],
        ] + HrReportService::catalog();
    }

    public function build(string $key, array $filters): array
    {
        if ($key === SupplierPurchaseValueReport::KEY) {
            return app(SupplierPurchaseValueReport::class)->build(isset($filters['company_id']) ? (int) $filters['company_id'] : null);
        }
        if ($key === CustomerMonthlyIncentiveReport::KEY) return app(CustomerMonthlyIncentiveReport::class)->build($filters);
        if (isset(HrReportService::catalog()[$key])) return app(HrReportService::class)->build($key, $filters);
        [$from, $to] = $this->range($filters);

        $data = match ($key) {
            'sales-register' => $this->salesRegister($from, $to, $filters),
            'product-sales' => $this->productSales($from, $to, $filters),
            'all-time-product-cogs' => $this->allTimeProductCogs($filters),
            'product-sales-daily' => $this->productSalesDaily($from, $to, $filters),
            'customer-sales' => $this->customerSales($from, $to),
            'booker-sales' => $this->bookerSales($from, $to),
            'incentives-given' => $this->incentivesGiven($from, $to, $filters),
            'purchase-register' => $this->purchaseRegister($from, $to, $filters),
            'supplier-purchases' => $this->supplierPurchases($from, $to),
            'bonus-analysis' => $this->bonusAnalysis($from, $to),
            'stock-position' => $this->stockPosition($filters),
            'all-time-purchases-stock' => $this->allTimePurchasesStock($filters),
            'stock-movement' => $this->stockMovement($from, $to, $filters),
            'expiry' => $this->expiry($filters),
            'sample-stock' => $this->sampleStock($filters),
            'sample-movement' => $this->sampleMovement($from, $to, $filters),
            'sample-issue-product' => $this->sampleIssueByProduct($from, $to, $filters),
            'sample-issue-recipient' => $this->sampleIssueByRecipient($from, $to, $filters),
            'slow-fast-moving' => $this->slowFastMoving($from, $to, $filters),
            'stock-on-loan' => $this->stockOnLoan($from, $to, $filters),
            'outstanding' => $this->outstanding(),
            CustomerReceiptReport::KEY => $this->receipts->build($from, $to, isset($filters['customer_id']) ? (int) $filters['customer_id'] : null),
            'supplier-payables' => $this->supplierPayables(),
            'profit-by-month' => $this->profitByMonth(),
        };

        if (in_array($key, ['product-sales', 'product-sales-daily', 'all-time-product-cogs', 'stock-position', 'stock-movement', 'all-time-purchases-stock'], true)) {
            $data['notes'][] = 'Sales quantities, stock and product costs follow posted transactions and returns. Customer receipts are recorded separately and are not allocated to individual products.';
        }

        return $data;
    }

    private function range(array $filters): array
    {
        $today = now('Asia/Karachi');

        return [
            ! empty($filters['from']) ? Carbon::parse($filters['from'], 'Asia/Karachi') : $today->copy()->startOfMonth(),
            ! empty($filters['to']) ? Carbon::parse($filters['to'], 'Asia/Karachi') : $today,
        ];
    }

    private function postedSales(Carbon $from, Carbon $to)
    {
        return SalesInvoice::where('status', 'posted')
            ->whereDate('invoice_date', '>=', $from)
            ->whereDate('invoice_date', '<=', $to);
    }

    /** Valid (non-cancelled) sales returns in a period, for netting reports. */
    private function postedReturns(Carbon $from, Carbon $to)
    {
        return SalesReturn::where('status', SalesReturn::STATUS_POSTED)
            ->whereDate('return_date', '>=', $from)
            ->whereDate('return_date', '<=', $to);
    }

    /** Canonical period sales figures, net of posted customer credit notes. */
    public function salesPeriodTotals(Carbon $from, Carbon $to): array
    {
        $sales = SalesInvoice::where('status', 'posted')
            ->whereDate('invoice_date', '>=', $from)
            ->whereDate('invoice_date', '<=', $to)
            ->selectRaw('COUNT(*) as invoice_count, COALESCE(SUM(total_amount), 0) as amount, COALESCE(SUM(total_cost), 0) as cost, COALESCE(SUM(total_profit), 0) as profit')
            ->first();

        $returns = SalesReturn::where('status', SalesReturn::STATUS_POSTED)
            ->whereDate('return_date', '>=', $from)
            ->whereDate('return_date', '<=', $to)
            ->selectRaw('COALESCE(SUM(total_amount), 0) as amount, COALESCE(SUM(total_cost), 0) as cost')
            ->first();

        $gross = (float) $sales->amount;
        $creditNotes = (float) $returns->amount;
        $netCost = (float) $sales->cost - (float) $returns->cost;

        return [
            'invoice_count' => (int) $sales->invoice_count,
            'gross_sales' => round($gross, 2),
            'credit_notes' => round($creditNotes, 2),
            'net_sales' => round($gross - $creditNotes, 2),
            'net_cost' => round($netCost, 2),
            'net_profit' => round((float) $sales->profit - ($creditNotes - (float) $returns->cost), 2),
        ];
    }

    /** Canonical period purchases, net of posted supplier debit notes. */
    public function purchasePeriodTotals(Carbon $from, Carbon $to): array
    {
        $gross = (float) PurchaseInvoice::where('status', 'posted')
            ->whereDate('invoice_date', '>=', $from)
            ->whereDate('invoice_date', '<=', $to)
            ->sum('total_amount');
        $debitNotes = (float) PurchaseReturn::whereDate('return_date', '>=', $from)
            ->whereDate('return_date', '<=', $to)
            ->sum('total_amount');

        return [
            'gross_purchases' => round($gross, 2),
            'debit_notes' => round($debitNotes, 2),
            'net_purchases' => round($gross - $debitNotes, 2),
        ];
    }

    private function salesRegister(Carbon $from, Carbon $to, array $filters): array
    {
        $invoices = app(InvoiceBalanceService::class)->sales()
            ->where('sales_invoices.invoice_date', '>=', $from->toDateString())
            ->where('sales_invoices.invoice_date', '<', $to->copy()->addDay()->toDateString())
            ->when($filters['customer_id'] ?? null, fn ($q, $id) => $q->where('sales_invoices.customer_id', $id))
            ->with('customer:id,name,city')
            ->orderBy('sales_invoices.invoice_date')->orderBy('sales_invoices.id')
            ->get();
        $receipts = $this->receipts->byInvoice($invoices->modelKeys());

        // Net each listed invoice by all of its valid returns (regardless of the
        // return's own date) so the register shows the true final sale.
        $returns = SalesReturn::where('status', SalesReturn::STATUS_POSTED)
            ->whereIn('sales_invoice_id', $invoices->pluck('id'))
            ->get()
            ->groupBy('sales_invoice_id');

        $rows = $invoices->map(function ($invoice) use ($returns, $receipts) {
            $ret = $returns[$invoice->id] ?? collect();
            $retAmount = (float) $ret->sum('total_amount');
            $retCost = (float) $ret->sum('total_cost');
            $gross = (float) $invoice->total_amount;

            return [
                'invoice_number' => $invoice->invoice_number,
                'invoice_date' => $invoice->invoice_date->toDateString(),
                'customer' => $invoice->customer?->name,
                'sale_type' => ucwords(str_replace('_', ' ', $invoice->sale_type)),
                'total_amount' => $gross,
                'returns' => round($retAmount, 2),
                'net_amount' => round($gross - $retAmount, 2),
                'net_profit' => round((float) $invoice->total_profit - ($retAmount - $retCost), 2),
                'received' => (float) $receipts->get($invoice->id, 0),
                'outstanding' => max(0, (float) $invoice->outstanding),
            ];
        });

        return [
            'columns' => [
                ['key' => 'invoice_number', 'label' => 'Invoice #'],
                ['key' => 'invoice_date', 'label' => 'Date', 'format' => 'date'],
                ['key' => 'customer', 'label' => 'Customer'],
                ['key' => 'sale_type', 'label' => 'Type'],
                ['key' => 'total_amount', 'label' => 'Gross', 'align' => 'right', 'format' => 'money'],
                ['key' => 'returns', 'label' => 'Returns', 'align' => 'right', 'format' => 'money'],
                ['key' => 'net_amount', 'label' => 'Net', 'align' => 'right', 'format' => 'money'],
                ['key' => 'net_profit', 'label' => 'Net Profit', 'align' => 'right', 'format' => 'money'],
                ['key' => 'received', 'label' => 'Actual Received', 'align' => 'right', 'format' => 'money'],
                ['key' => 'outstanding', 'label' => 'Outstanding Now', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows->all(),
            'totals' => [
                'total_amount' => (float) $rows->sum('total_amount'),
                'returns' => (float) $rows->sum('returns'),
                'net_amount' => (float) $rows->sum('net_amount'),
                'net_profit' => (float) $rows->sum('net_profit'),
                'received' => round($rows->sum('received'), 2),
                'outstanding' => round($rows->sum('outstanding'), 2),
            ],
            'notes' => [
                'The date filter selects invoices. Actual Received is all completed money allocated to those invoices, even if received later. Outstanding Now reflects all posted settlements, returns, and applied credits.',
                CustomerReceiptReport::NOTE,
            ],
        ];
    }

    private function productSales(Carbon $from, Carbon $to, array $filters): array
    {
        $companyId = $filters['company_id'] ?? null;

        $sold = SalesInvoiceItem::query()
            ->whereHas('invoice', fn ($q) => $q->where('status', 'posted')
                ->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to))
            ->when($companyId, fn ($q, $id) => $q->whereHas('product', fn ($p) => $p->where('company_id', $id)))
            ->selectRaw('product_id, SUM(quantity) AS quantity, SUM(bonus_quantity) AS bonus_quantity, SUM(net_amount) AS net_amount, SUM(cost_amount) AS cost_amount')
            ->groupBy('product_id')->toBase()->get()->keyBy('product_id');

        // Invoice-cohort profitability: returns belong to the original sale's
        // period, not whichever period the credit note happened to be entered.
        $returned = SalesReturnItem::query()
            ->whereHas('salesReturn', fn ($q) => $q->where('status', SalesReturn::STATUS_POSTED))
            ->whereHas('invoiceItem.invoice', fn ($q) => $q->where('status', 'posted')
                ->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to))
            ->when($companyId, fn ($q, $id) => $q->whereHas('product', fn ($p) => $p->where('company_id', $id)))
            ->selectRaw('product_id, SUM(quantity - bonus_quantity) AS quantity, SUM(bonus_quantity) AS bonus_quantity, SUM(net_amount) AS net_amount, SUM(cost_amount) AS cost_amount')
            ->groupBy('product_id')->toBase()->get()->keyBy('product_id');

        $ids = $sold->keys()->merge($returned->keys())->unique();
        $products = Product::with('company:id,name')->whereIntegerInRaw('id', $ids->all())->get(['id', 'name', 'company_id'])->keyBy('id');
        $rows = $ids->map(function ($productId) use ($sold, $returned, $products) {
            $soldGroup = $sold[$productId] ?? null;
            $retGroup = $returned[$productId] ?? null;
            $product = $products[$productId] ?? null;

            $grossQty = (float) ($soldGroup->quantity ?? 0);
            $retQty = (float) ($retGroup->quantity ?? 0);
            $grossRev = (float) ($soldGroup->net_amount ?? 0);
            $retRev = (float) ($retGroup->net_amount ?? 0);
            $retCost = (float) ($retGroup->cost_amount ?? 0);
            $grossCost = (float) ($soldGroup->cost_amount ?? 0);
            $netCost = $grossCost - $retCost;

            return [
                'product' => $product?->name,
                'supplier' => $product?->company?->name,
                'qty' => $grossQty,
                'bonus' => (float) ($soldGroup->bonus_quantity ?? 0),
                'returned_qty' => $retQty,
                'bonus_returned' => (float) ($retGroup->bonus_quantity ?? 0),
                'net_qty' => round($grossQty - $retQty, 2),
                'revenue' => round($grossRev, 2),
                'returns' => round($retRev, 2),
                'net_revenue' => round($grossRev - $retRev, 2),
                'gross_cost' => round($grossCost, 2),
                'return_cost' => round($retCost, 2),
                'net_cost' => round($netCost, 2),
                'net_profit' => round(($grossRev - $retRev) - $netCost, 2),
            ];
        })->sortByDesc('net_revenue')->values();

        return [
            'columns' => [
                ['key' => 'product', 'label' => 'Product'],
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'qty', 'label' => 'Qty Sold', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'bonus', 'label' => 'Bonus Given', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'returned_qty', 'label' => 'Billed Qty Returned', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'bonus_returned', 'label' => 'Bonus Returned', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'net_qty', 'label' => 'Net Qty', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'revenue', 'label' => 'Gross Revenue', 'align' => 'right', 'format' => 'money'],
                ['key' => 'returns', 'label' => 'Returns', 'align' => 'right', 'format' => 'money'],
                ['key' => 'net_revenue', 'label' => 'Net Revenue', 'align' => 'right', 'format' => 'money'],
                ['key' => 'gross_cost', 'label' => 'Gross COGS', 'align' => 'right', 'format' => 'money'],
                ['key' => 'return_cost', 'label' => 'Return COGS', 'align' => 'right', 'format' => 'money'],
                ['key' => 'net_cost', 'label' => 'Net Cost', 'align' => 'right', 'format' => 'money'],
                ['key' => 'net_profit', 'label' => 'Net Profit', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows->all(),
            'totals' => [
                'qty' => (float) $rows->sum('qty'),
                'bonus' => (float) $rows->sum('bonus'),
                'returned_qty' => (float) $rows->sum('returned_qty'),
                'bonus_returned' => (float) $rows->sum('bonus_returned'),
                'net_qty' => (float) $rows->sum('net_qty'),
                'revenue' => (float) $rows->sum('revenue'),
                'returns' => (float) $rows->sum('returns'),
                'net_revenue' => (float) $rows->sum('net_revenue'),
                'gross_cost' => (float) $rows->sum('gross_cost'),
                'return_cost' => (float) $rows->sum('return_cost'),
                'net_cost' => (float) $rows->sum('net_cost'),
                'net_profit' => (float) $rows->sum('net_profit'),
            ],
        ];
    }

    /** Lifetime billed units and their FIFO COGS, net of every posted return. */
    private function allTimeProductCogs(array $filters): array
    {
        $companyId = $filters['company_id'] ?? null;
        $byCompany = fn ($q, $id) => $q->whereHas('product', fn ($p) => $p->where('company_id', $id));

        $sold = SalesInvoiceItem::query()
            ->whereHas('invoice', fn ($q) => $q->where('status', 'posted'))
            ->when($companyId, $byCompany)
            ->with('product:id,name,company_id', 'product.company:id,name')
            ->get()
            ->groupBy('product_id');

        $returned = SalesReturnItem::query()
            ->whereHas('salesReturn', fn ($q) => $q->where('status', SalesReturn::STATUS_POSTED))
            ->whereHas('invoiceItem.invoice', fn ($q) => $q->where('status', 'posted'))
            ->when($companyId, $byCompany)
            ->with('product:id,name,company_id', 'product.company:id,name')
            ->get()
            ->groupBy('product_id');

        $rows = $sold->keys()->merge($returned->keys())->unique()->map(function ($productId) use ($sold, $returned) {
            $soldGroup = $sold[$productId] ?? collect();
            $returnGroup = $returned[$productId] ?? collect();
            $product = ($soldGroup->first() ?? $returnGroup->first())->product;
            $grossQty = (float) $soldGroup->sum('quantity');
            $returnedBonus = (float) $returnGroup->sum('bonus_quantity');
            $returnedQty = (float) $returnGroup->sum('quantity') - $returnedBonus;
            $grossCogs = (float) $soldGroup->sum('cost_amount');
            $returnCogs = (float) $returnGroup->sum('cost_amount');

            return [
                'product' => $product?->name,
                'supplier' => $product?->company?->name,
                'qty_sold' => round($grossQty, 2),
                'bonus_given' => round((float) $soldGroup->sum('bonus_quantity'), 2),
                'qty_returned' => round($returnedQty, 2),
                'bonus_returned' => round($returnedBonus, 2),
                'net_qty_sold' => round($grossQty - $returnedQty, 2),
                'gross_cogs' => round($grossCogs, 2),
                'return_cogs' => round($returnCogs, 2),
                'net_cogs' => round($grossCogs - $returnCogs, 2),
            ];
        })->sortByDesc('net_qty_sold')->values();

        return [
            'columns' => [
                ['key' => 'product', 'label' => 'Product'],
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'qty_sold', 'label' => 'Qty Sold', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'bonus_given', 'label' => 'Bonus Given', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'qty_returned', 'label' => 'Billed Qty Returned', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'bonus_returned', 'label' => 'Bonus Returned', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'net_qty_sold', 'label' => 'Net Qty Sold', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'gross_cogs', 'label' => 'Gross COGS', 'align' => 'right', 'format' => 'money'],
                ['key' => 'return_cogs', 'label' => 'Return COGS', 'align' => 'right', 'format' => 'money'],
                ['key' => 'net_cogs', 'label' => 'Net COGS', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows->all(),
            'totals' => [
                'qty_sold' => (float) $rows->sum('qty_sold'),
                'bonus_given' => (float) $rows->sum('bonus_given'),
                'qty_returned' => (float) $rows->sum('qty_returned'),
                'bonus_returned' => (float) $rows->sum('bonus_returned'),
                'net_qty_sold' => (float) $rows->sum('net_qty_sold'),
                'gross_cogs' => (float) $rows->sum('gross_cogs'),
                'return_cogs' => (float) $rows->sum('return_cogs'),
                'net_cogs' => (float) $rows->sum('net_cogs'),
            ],
        ];
    }

    /**
     * Daily Product Sales — one row per product per day, net of returns.
     *
     * Cost/profit come straight from the posted sale items, where cost_amount is
     * the FIFO cost of quantity + bonus_quantity (bonus units ship free but are
     * still costed in InvoicePostingService::postSale). So profit = net revenue −
     * COGS of every unit shipped, and the free bonus units correctly pull profit
     * down — they are never treated as zero-cost. Returns are netted by their own
     * return_date bucket, with billed and bonus quantities netted separately.
     */
    private function productSalesDaily(Carbon $from, Carbon $to, array $filters): array
    {
        $companyId = $filters['company_id'] ?? null;
        $productId = $filters['product_id'] ?? null;

        $byCompany = fn ($q, $id) => $q->whereHas('product', fn ($p) => $p->where('company_id', $id));
        $byProduct = fn ($q, $id) => $q->where('product_id', $id);

        // Sales, bucketed by product × invoice date.
        $sold = SalesInvoiceItem::query()
            ->whereHas('invoice', fn ($q) => $q->where('status', 'posted')
                ->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to))
            ->when($companyId, $byCompany)
            ->when($productId, $byProduct)
            ->with('invoice:id,invoice_date', 'product:id,name,company_id', 'product.company:id,name')
            ->get()
            ->groupBy(fn ($item) => $item->product_id.'|'.$item->invoice->invoice_date->toDateString());

        // Returns, bucketed by product × return date.
        $returned = SalesReturnItem::query()
            ->whereHas('salesReturn', fn ($q) => $q->where('status', SalesReturn::STATUS_POSTED)
                ->whereDate('return_date', '>=', $from)->whereDate('return_date', '<=', $to))
            ->when($companyId, $byCompany)
            ->when($productId, $byProduct)
            ->with('salesReturn:id,return_date', 'product:id,name,company_id', 'product.company:id,name')
            ->get()
            ->groupBy(fn ($item) => $item->product_id.'|'.$item->salesReturn->return_date->toDateString());

        $rows = $sold->keys()->merge($returned->keys())->unique()
            ->map(function ($key) use ($sold, $returned) {
                [$productId, $date] = explode('|', $key);
                $soldGroup = $sold[$key] ?? collect();
                $retGroup = $returned[$key] ?? collect();
                $product = ($soldGroup->first() ?? $retGroup->first())->product;

                $soldRev = (float) $soldGroup->sum('net_amount');
                $retRev = (float) $retGroup->sum('net_amount');
                $soldCost = (float) $soldGroup->sum('cost_amount');
                $retCost = (float) $retGroup->sum('cost_amount');

                $revenue = round($soldRev - $retRev, 2);
                $cost = round($soldCost - $retCost, 2);
                // Same netting the other profit reports use: return profit is
                // (retRev − retCost), removed from the day's sale profit.
                $profit = round((float) $soldGroup->sum('profit') - ($retRev - $retCost), 2);
                $returnedBonus = (float) $retGroup->sum('bonus_quantity');

                return [
                    'date' => $date,
                    'product' => $product?->name,
                    'supplier' => $product?->company?->name,
                    'qty' => round((float) $soldGroup->sum('quantity') - ((float) $retGroup->sum('quantity') - $returnedBonus), 2),
                    'bonus' => round((float) $soldGroup->sum('bonus_quantity') - $returnedBonus, 2),
                    'revenue' => $revenue,
                    'cost' => $cost,
                    'profit' => $profit,
                    'margin_pct' => $revenue > 0 ? round($profit / $revenue * 100, 2) : 0.0,
                ];
            })
            ->sortBy(fn ($row) => [$row['product'], $row['date']])->values();

        $totalRevenue = round((float) $rows->sum('revenue'), 2);
        $totalProfit = round((float) $rows->sum('profit'), 2);

        return [
            'columns' => [
                ['key' => 'date', 'label' => 'Date', 'format' => 'date'],
                ['key' => 'product', 'label' => 'Product'],
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'qty', 'label' => 'Qty', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'bonus', 'label' => 'Net Bonus', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'revenue', 'label' => 'Revenue', 'align' => 'right', 'format' => 'money'],
                ['key' => 'cost', 'label' => 'Cost', 'align' => 'right', 'format' => 'money'],
                ['key' => 'profit', 'label' => 'Profit', 'align' => 'right', 'format' => 'money'],
                ['key' => 'margin_pct', 'label' => 'Margin %', 'align' => 'right', 'format' => 'pct'],
            ],
            'rows' => $rows->all(),
            'totals' => [
                'qty' => round((float) $rows->sum('qty'), 2),
                'bonus' => (float) $rows->sum('bonus'),
                'revenue' => $totalRevenue,
                'cost' => round((float) $rows->sum('cost'), 2),
                'profit' => $totalProfit,
                'margin_pct' => $totalRevenue > 0 ? round($totalProfit / $totalRevenue * 100, 2) : 0.0,
            ],
        ];
    }

    /** Transaction-date customer profitability, with optional current ledger balances. */
    public function customerSalesRows(Carbon $from, Carbon $to, bool $includeOutstanding = false): Collection
    {
        $invoices = $this->postedSales($from, $to)
            ->selectRaw('customer_id, COUNT(*) AS invoice_count, SUM(total_amount) AS revenue, SUM(total_profit) AS profit')
            ->groupBy('customer_id')->toBase()->get()->keyBy('customer_id');
        $returns = $this->postedReturns($from, $to)
            ->selectRaw('customer_id, SUM(total_amount) AS revenue, SUM(total_cost) AS cost')
            ->groupBy('customer_id')->toBase()->get()->keyBy('customer_id');

        $receipts = $includeOutstanding ? $this->receipts->byCustomer($from, $to) : collect();
        $customerIds = $invoices->keys()->merge($returns->keys())->merge($receipts->keys())->filter()->unique();
        $customers = Customer::withTrashed()->whereIntegerInRaw('id', $customerIds->all())->get(['id', 'name', 'city'])->keyBy('id');
        $balances = $includeOutstanding
            ? $this->ledger->customerBalances($customerIds->all())
            : collect();

        return $customerIds->map(function ($customerId) use ($invoices, $returns, $customers, $balances, $receipts, $includeOutstanding) {
            $invGroup = $invoices[$customerId] ?? null;
            $retGroup = $returns[$customerId] ?? null;
            $customer = $customers[$customerId] ?? null;
            $grossRev = (float) ($invGroup->revenue ?? 0);
            $retRev = (float) ($retGroup->revenue ?? 0);
            $retCost = (float) ($retGroup->cost ?? 0);

            return [
                'customer_id' => (int) $customerId,
                'customer' => $customer?->name,
                'city' => $customer?->city,
                'invoices' => (int) ($invGroup->invoice_count ?? 0),
                'revenue' => round($grossRev, 2),
                'returns' => round($retRev, 2),
                'net_revenue' => round($grossRev - $retRev, 2),
                'net_profit' => round((float) ($invGroup->profit ?? 0) - ($retRev - $retCost), 2),
            ] + ($includeOutstanding ? [
                'received' => (float) $receipts->get($customerId, 0),
                'outstanding' => (float) ($balances[$customerId] ?? 0),
            ] : []);
        })->sortByDesc('net_revenue')->values();
    }

    private function customerSales(Carbon $from, Carbon $to): array
    {
        $rows = $this->customerSalesRows($from, $to, includeOutstanding: true);

        return [
            'columns' => [
                ['key' => 'customer', 'label' => 'Customer'],
                ['key' => 'city', 'label' => 'City'],
                ['key' => 'invoices', 'label' => 'Invoices', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'revenue', 'label' => 'Gross Revenue', 'align' => 'right', 'format' => 'money'],
                ['key' => 'returns', 'label' => 'Returns', 'align' => 'right', 'format' => 'money'],
                ['key' => 'net_revenue', 'label' => 'Net Revenue', 'align' => 'right', 'format' => 'money'],
                ['key' => 'net_profit', 'label' => 'Net Profit', 'align' => 'right', 'format' => 'money'],
                ['key' => 'received', 'label' => 'Actual Received in Period', 'align' => 'right', 'format' => 'money'],
                ['key' => 'outstanding', 'label' => 'Current Ledger Balance', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows->all(),
            'totals' => [
                'invoices' => (int) $rows->sum('invoices'),
                'revenue' => (float) $rows->sum('revenue'),
                'returns' => (float) $rows->sum('returns'),
                'net_revenue' => (float) $rows->sum('net_revenue'),
                'net_profit' => (float) $rows->sum('net_profit'),
                'received' => round($rows->sum('received'), 2),
                'outstanding' => (float) $rows->sum('outstanding'),
            ],
            'notes' => [CustomerReceiptReport::NOTE, 'Receipts in the period can pay older invoices or remain on account. Outstanding is the current customer ledger balance, not only the unpaid portion of sales in this period.'],
        ];
    }

    private function bookerSales(Carbon $from, Carbon $to): array
    {
        $invoices = $this->postedSales($from, $to)->with('customer:id,name,booker_id')->get()->toBase();
        $returns = $this->postedReturns($from, $to)->with(['customer:id,booker_id', 'invoice:id,booker_id'])->get()->toBase();

        // Credit each invoice to its own booker when one was set (an admin may
        // enter an order on a booker's behalf), else fall back to the customer's
        // primary booker — the historical behaviour when nothing is set.
        $invKey = fn ($invoice) => $invoice->booker_id ?? $invoice->customer?->booker_id ?? 0;
        $retKey = fn ($return) => $return->invoice?->booker_id ?? $return->customer?->booker_id ?? 0;

        $receipts = $this->receipts->byBooker($from, $to, customerFallback: true);
        $bookerIds = $invoices->map($invKey)
            ->merge($returns->map($retKey))->merge($receipts->keys())->filter()->unique();
        $bookers = User::whereIn('id', $bookerIds)->pluck('name', 'id');

        $invByBooker = $invoices->groupBy($invKey);
        $retByBooker = $returns->groupBy($retKey);

        $rows = $invByBooker->keys()->merge($retByBooker->keys())->merge($receipts->keys())->unique()->map(function ($bookerId) use ($invByBooker, $retByBooker, $bookers, $receipts) {
            $invGroup = $invByBooker[$bookerId] ?? collect();
            $retGroup = $retByBooker[$bookerId] ?? collect();

            $grossRev = (float) $invGroup->sum('total_amount');
            $retRev = (float) $retGroup->sum('total_amount');
            $retCost = (float) $retGroup->sum('total_cost');

            return [
                'booker' => $bookerId ? ($bookers[$bookerId] ?? "User #{$bookerId}") : '— Unassigned —',
                'invoices' => $invGroup->count(),
                'revenue' => round($grossRev, 2),
                'returns' => round($retRev, 2),
                'net_revenue' => round($grossRev - $retRev, 2),
                'net_profit' => round((float) $invGroup->sum('total_profit') - ($retRev - $retCost), 2),
                'received' => (float) $receipts->get($bookerId, 0),
            ];
        })->sortByDesc('net_revenue')->values();

        return [
            'columns' => [
                ['key' => 'booker', 'label' => 'Booker'],
                ['key' => 'invoices', 'label' => 'Invoices', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'revenue', 'label' => 'Gross Revenue', 'align' => 'right', 'format' => 'money'],
                ['key' => 'returns', 'label' => 'Returns', 'align' => 'right', 'format' => 'money'],
                ['key' => 'net_revenue', 'label' => 'Net Revenue', 'align' => 'right', 'format' => 'money'],
                ['key' => 'net_profit', 'label' => 'Net Profit', 'align' => 'right', 'format' => 'money'],
                ['key' => 'received', 'label' => 'Actual Allocated Receipts', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows->all(),
            'totals' => [
                'invoices' => (int) $rows->sum('invoices'),
                'revenue' => (float) $rows->sum('revenue'),
                'returns' => (float) $rows->sum('returns'),
                'net_revenue' => (float) $rows->sum('net_revenue'),
                'net_profit' => (float) $rows->sum('net_profit'),
                'received' => round($rows->sum('received'), 2),
            ],
            'notes' => [CustomerReceiptReport::NOTE, 'Only amounts allocated to posted invoices are attributed to a Booker. Unallocated customer receipts are not assigned to a Booker.'],
        ];
    }

    /**
     * Incentives Given — the durable record of what each customer received.
     * Reads the per-line incentive rows attached to posted (non-cancelled)
     * sales invoices, grouped per customer × rule: how many times applied, in
     * how many distinct invoices, bonus units, Rs discount, and total value.
     */
    private function incentivesGiven(Carbon $from, Carbon $to, array $filters): array
    {
        $records = SalesInvoiceItemIncentive::query()
            ->whereHas('invoice', fn ($q) => $q->where('status', 'posted')
                ->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to))
            ->when($filters['customer_id'] ?? null, fn ($q, $id) => $q->where('customer_id', $id))
            ->with('customer:id,name,city')
            ->get();

        $rows = $records
            ->groupBy(fn ($r) => $r->customer_id.'|'.$r->rule_type.'|'.$r->rule_name)
            ->map(function ($group) {
                $first = $group->first();

                return [
                    'customer' => $first->customer?->name ?? '—',
                    'city' => $first->customer?->city,
                    'rule' => $first->rule_name,
                    'type' => ucwords(str_replace('_', ' ', $first->rule_type)),
                    'times' => $group->count(),
                    'invoices' => $group->pluck('sales_invoice_id')->unique()->count(),
                    'bonus_qty' => round((float) $group->sum('bonus_qty'), 2),
                    'discount' => round((float) $group->sum('discount_amount'), 2),
                    'value_given' => round((float) $group->sum('value_given'), 2),
                ];
            })
            ->sortByDesc('value_given')->values();

        return [
            'columns' => [
                ['key' => 'customer', 'label' => 'Customer'],
                ['key' => 'city', 'label' => 'City'],
                ['key' => 'rule', 'label' => 'Incentive Rule'],
                ['key' => 'type', 'label' => 'Type'],
                ['key' => 'times', 'label' => 'Times Applied', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'invoices', 'label' => 'Invoices', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'bonus_qty', 'label' => 'Bonus Units', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'discount', 'label' => 'Discount Rs', 'align' => 'right', 'format' => 'money'],
                ['key' => 'value_given', 'label' => 'Total Value', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows->all(),
            'totals' => [
                'times' => (int) $rows->sum('times'),
                'invoices' => (int) $rows->sum('invoices'),
                'bonus_qty' => (float) $rows->sum('bonus_qty'),
                'discount' => (float) $rows->sum('discount'),
                'value_given' => (float) $rows->sum('value_given'),
            ],
        ];
    }

    private function purchaseRegister(Carbon $from, Carbon $to, array $filters): array
    {
        $invoices = PurchaseInvoice::where('status', 'posted')
            ->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to)
            ->when($filters['company_id'] ?? null, fn ($q, $id) => $q->where('company_id', $id))
            ->with('company:id,name')
            ->orderBy('invoice_date')->orderBy('id')
            ->get();

        return [
            'columns' => [
                ['key' => 'invoice_number', 'label' => 'Invoice #'],
                ['key' => 'supplier_invoice_number', 'label' => 'Supplier Inv #'],
                ['key' => 'company', 'label' => 'Supplier'],
                ['key' => 'invoice_date', 'label' => 'Date', 'format' => 'date'],
                ['key' => 'total_amount', 'label' => 'Total', 'align' => 'right', 'format' => 'money'],
                ['key' => 'total_margin', 'label' => 'Margin', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $invoices->map(fn ($invoice) => [
                'invoice_number' => $invoice->invoice_number,
                'supplier_invoice_number' => $invoice->supplier_invoice_number,
                'company' => $invoice->company?->name,
                'invoice_date' => $invoice->invoice_date->toDateString(),
                'total_amount' => (float) $invoice->total_amount,
                'total_margin' => (float) $invoice->total_margin,
            ])->all(),
            'totals' => [
                'total_amount' => (float) $invoices->sum('total_amount'),
                'total_margin' => (float) $invoices->sum('total_margin'),
            ],
        ];
    }

    private function supplierPurchases(Carbon $from, Carbon $to): array
    {
        $invoices = PurchaseInvoice::where('status', 'posted')
            ->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to)
            ->with('company:id,name')
            ->get()
            ->groupBy('company_id');

        $rows = $invoices->map(fn ($group) => [
            'supplier' => $group->first()->company?->name,
            'invoices' => $group->count(),
            'total' => (float) $group->sum('total_amount'),
            'margin' => (float) $group->sum('total_margin'),
        ])->sortByDesc('total')->values();

        return [
            'columns' => [
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'invoices', 'label' => 'Invoices', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'total', 'label' => 'Purchases', 'align' => 'right', 'format' => 'money'],
                ['key' => 'margin', 'label' => 'Expected Margin', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows->all(),
            'totals' => [
                'invoices' => (int) $rows->sum('invoices'),
                'total' => (float) $rows->sum('total'),
                'margin' => (float) $rows->sum('margin'),
            ],
        ];
    }

    private function bonusAnalysis(Carbon $from, Carbon $to): array
    {
        $received = PurchaseInvoiceItem::query()
            ->whereHas('invoice', fn ($q) => $q->where('status', 'posted')
                ->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to))
            ->where('bonus_quantity', '>', 0)
            ->with('product:id,name')
            ->get()
            ->groupBy('product_id');

        $given = SalesInvoiceItem::query()
            ->whereHas('invoice', fn ($q) => $q->where('status', 'posted')
                ->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to))
            ->where('bonus_quantity', '>', 0)
            ->get()
            ->groupBy('product_id')
            ->map(fn ($group) => (float) $group->sum('bonus_quantity'));

        $productIds = $received->keys()->merge($given->keys())->unique();
        $products = Product::whereIn('id', $productIds)->pluck('name', 'id');

        $rows = $productIds->map(function ($productId) use ($received, $given, $products) {
            $receivedQty = (float) ($received[$productId] ?? collect())->sum('bonus_quantity');
            $givenQty = (float) ($given[$productId] ?? 0);

            return [
                'product' => $products[$productId] ?? "#{$productId}",
                'received' => $receivedQty,
                'given' => $givenQty,
                'net' => $receivedQty - $givenQty,
            ];
        })->sortByDesc('received')->values();

        return [
            'columns' => [
                ['key' => 'product', 'label' => 'Product'],
                ['key' => 'received', 'label' => 'Bonus Received', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'given', 'label' => 'Bonus Given', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'net', 'label' => 'Net Kept', 'align' => 'right', 'format' => 'qty'],
            ],
            'rows' => $rows->all(),
            'totals' => [
                'received' => (float) $rows->sum('received'),
                'given' => (float) $rows->sum('given'),
                'net' => (float) $rows->sum('net'),
            ],
        ];
    }

    private function allTimePurchasesStock(array $filters): array
    {
        $purchases = PurchaseInvoiceItem::query()
            ->whereHas('invoice', fn ($q) => $q->where('status', PurchaseInvoice::STATUS_POSTED))
            ->selectRaw('product_id, SUM(quantity + bonus_quantity) AS units')->groupBy('product_id');

        // Purchase returns take effect on creation, including historical unlinked returns.
        $purchaseReturns = PurchaseReturnItem::query()
            ->selectRaw('product_id, SUM(quantity) AS units')->groupBy('product_id');

        $sales = SalesInvoiceItem::query()
            ->join('sales_invoices', 'sales_invoices.id', '=', 'sales_invoice_items.sales_invoice_id')
            ->whereIn('sales_invoices.status', [SalesInvoice::STATUS_POSTED, SalesInvoice::STATUS_DRAFT])
            ->selectRaw('product_id, SUM(CASE WHEN sales_invoices.status = ? THEN quantity + bonus_quantity ELSE 0 END) AS sold', [SalesInvoice::STATUS_POSTED])
            ->selectRaw('SUM(CASE WHEN sales_invoices.status = ? THEN quantity + bonus_quantity ELSE 0 END) AS on_hold', [SalesInvoice::STATUS_DRAFT])
            ->groupBy('product_id');

        $salesReturns = SalesReturnItem::query()
            ->whereHas('salesReturn', fn ($q) => $q->where('status', SalesReturn::STATUS_POSTED))
            ->whereHas('invoiceItem.invoice', fn ($q) => $q->where('status', SalesInvoice::STATUS_POSTED))
            ->selectRaw('product_id, SUM(quantity) AS units')->groupBy('product_id');

        $stock = Batch::normal()
            ->selectRaw('product_id, SUM(qty_available) AS available, SUM(qty_reserved) AS reserved')
            ->groupBy('product_id');

        // Aggregate first so multiple invoices, returns and batches cannot multiply each other.
        $rows = Product::withTrashed()
            ->when($filters['company_id'] ?? null, fn ($q, $id) => $q->where('products.company_id', $id))
            ->leftJoinSub($purchases, 'purchases', 'purchases.product_id', '=', 'products.id')
            ->leftJoinSub($purchaseReturns, 'purchase_returns', 'purchase_returns.product_id', '=', 'products.id')
            ->leftJoinSub($sales, 'sales', 'sales.product_id', '=', 'products.id')
            ->leftJoinSub($salesReturns, 'sales_returns', 'sales_returns.product_id', '=', 'products.id')
            ->leftJoinSub($stock, 'stock', 'stock.product_id', '=', 'products.id')
            ->where(fn ($q) => $q->whereNotNull('purchases.product_id')
                ->orWhereNotNull('purchase_returns.product_id')
                ->orWhereNotNull('sales.product_id')
                ->orWhereRaw('COALESCE(stock.available, 0) <> 0 OR COALESCE(stock.reserved, 0) <> 0'))
            ->selectRaw('products.name AS product, COALESCE(purchases.units, 0) - COALESCE(purchase_returns.units, 0) AS purchased')
            ->selectRaw('COALESCE(sales.sold, 0) - COALESCE(sales_returns.units, 0) AS sold, COALESCE(sales.on_hold, 0) AS on_hold')
            ->selectRaw('COALESCE(stock.available, 0) + COALESCE(stock.reserved, 0) AS on_hand, COALESCE(stock.available, 0) AS available')
            ->orderBy('products.name')->orderBy('products.id')
            ->toBase()->get()->map(fn ($row) => [
                'product' => $row->product,
                'purchased' => round((float) $row->purchased, 2),
                'sold' => round((float) $row->sold, 2),
                'on_hold' => round((float) $row->on_hold, 2),
                'on_hand' => round((float) $row->on_hand, 2),
                'available' => round((float) $row->available, 2),
            ]);

        $columns = [['key' => 'product', 'label' => 'Product']];
        $totals = [];
        foreach ([
            'purchased' => 'Net Purchased', 'sold' => 'Net Sold', 'on_hold' => 'On Hold (Drafts)',
            'on_hand' => 'Stock on Hand', 'available' => 'Available Now',
        ] as $key => $label) {
            $columns[] = ['key' => $key, 'label' => $label, 'align' => 'right', 'format' => 'qty'];
            $totals[$key] = round((float) $rows->sum($key), 2);
        }

        return [
            'columns' => $columns,
            'rows' => $rows->all(),
            'totals' => $totals,
        ];
    }

    private function stockPosition(array $filters): array
    {
        $products = Product::query()
            ->with('company:id,name')
            // Free-sample stock is reported separately; keep actual stock clean.
            ->withSum(['batches as stock' => fn ($q) => $q->where('is_sample', false)], 'qty_available')
            ->when($filters['company_id'] ?? null, fn ($q, $id) => $q->where('company_id', $id))
            ->addSelect([
                'stock_value' => Batch::selectRaw('COALESCE(SUM(qty_available * effective_cost), 0)')
                    ->whereColumn('batches.product_id', 'products.id')
                    ->where('is_sample', false),
            ])
            ->orderBy('name')
            ->get()
            ->filter(fn ($product) => (float) ($product->stock ?? 0) > 0)
            ->values();

        return [
            'columns' => [
                ['key' => 'product', 'label' => 'Product'],
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'stock', 'label' => 'Available', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'value', 'label' => 'Value at Cost', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $products->map(fn ($product) => [
                'product' => $product->name,
                'supplier' => $product->company?->name,
                'stock' => (float) ($product->stock ?? 0),
                'value' => round((float) ($product->stock_value ?? 0), 2),
            ])->all(),
            'totals' => [
                'stock' => (float) $products->sum('stock'),
                'value' => round((float) $products->sum('stock_value'), 2),
            ],
        ];
    }

    private function expiry(array $filters): array
    {
        $window = $filters['expiry_window'] ?? '90';

        $batches = Batch::with(['product:id,name', 'warehouse:id,name'])
            ->inStock()
            ->normal() // free samples have their own stock report
            ->whereNotNull('expiry_date')
            ->when($window === 'expired',
                fn ($q) => $q->whereDate('expiry_date', '<', now()),
                fn ($q) => $q->whereDate('expiry_date', '<=', now()->addDays((int) $window)))
            ->orderBy('expiry_date')
            ->get();

        return [
            'columns' => [
                ['key' => 'product', 'label' => 'Product'],
                ['key' => 'batch_number', 'label' => 'Batch'],
                ['key' => 'expiry_date', 'label' => 'Expiry', 'format' => 'date'],
                ['key' => 'qty', 'label' => 'In Stock', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'value', 'label' => 'Value at Cost', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $batches->map(fn ($batch) => [
                'product' => $batch->product?->name,
                'batch_number' => $batch->batch_number,
                'expiry_date' => $batch->expiry_date->toDateString(),
                'qty' => (float) $batch->qty_available,
                'value' => round((float) $batch->qty_available * (float) $batch->effective_cost, 2),
            ])->all(),
            'totals' => [
                'qty' => (float) $batches->sum('qty_available'),
                'value' => round($batches->sum(fn ($b) => (float) $b->qty_available * (float) $b->effective_cost), 2),
            ],
        ];
    }

    /**
     * Posted stock-loan transactions, one row per loan item. The report is grouped
     * by product and ordered by the business loan date so a product's history is
     * readable while the quantities still show its current outstanding balance.
     * Grouping and sorting are done in PHP so SQLite tests behave like MySQL.
     */
    private function stockOnLoan(Carbon $from, Carbon $to, array $filters): array
    {
        $productId = $filters['product_id'] ?? null;
        $companyId = $filters['company_id'] ?? null;
        $direction = $filters['direction'] ?? null;

        $loans = StockLoan::query()
            ->with([
                'company:id,name',
                'requestedBy:id,name',
                'receivedBy:id,name',
                'requestReceivedBy:id,name',
                'handedOverBy:id,name',
                'items.product:id,name',
                'returnMovements',
            ])
            ->whereIn('status', [
                StockLoan::STATUS_LOANED,
                StockLoan::STATUS_PARTIALLY_RETURNED,
                StockLoan::STATUS_RETURNED,
                StockLoan::STATUS_CLOSED,
            ])
            ->whereDate('loan_date', '>=', $from)
            ->whereDate('loan_date', '<=', $to)
            ->when(in_array($direction, [StockLoan::DIRECTION_IN, StockLoan::DIRECTION_OUT], true), fn ($q) => $q->where('direction', $direction))
            ->when($companyId, fn ($q, $id) => $q->where('company_id', $id))
            ->get();

        $rows = [];
        foreach ($loans as $loan) {
            $returnHistory = collect($loan->returnHistory())->groupBy('product_id');
            foreach ($loan->items as $item) {
                if ($productId && (int) $item->product_id !== (int) $productId) {
                    continue;
                }

                $loaned = (float) $item->quantity;
                $returned = (float) $item->returned_quantity;
                $outstanding = max(0, (float) $item->quantity - (float) $item->returned_quantity);
                $itemReturns = $returnHistory->get($item->product_id, collect());

                $rows[] = [
                    'date' => $loan->loan_date?->toDateString(),
                    'loan_number' => $loan->loan_number,
                    'direction' => $loan->direction === StockLoan::DIRECTION_IN ? 'In' : 'Out',
                    'product' => $item->product?->name,
                    'supplier' => $loan->company?->name,
                    // For loan-out, this is the outside-party recipient. For
                    // loan-in, it is the internal WHMIS user who received stock.
                    'received_by' => $loan->direction === StockLoan::DIRECTION_OUT
                        ? $loan->external_received_by
                        : $loan->receivedBy?->name,
                    'request_received_by' => $loan->requestReceivedBy?->name,
                    'handed_over_by' => $loan->handedOverBy?->name,
                    'return_dates' => $itemReturns->map(fn ($event) => $event['date'].' ('.$event['quantity'].')')->implode(', '),
                    'closed_date' => $loan->closed_at?->toDateString(),
                    'loaned' => $loaned,
                    'returned' => $returned,
                    'outstanding' => $outstanding,
                ];
            }
        }

        $rows = collect($rows)
            ->sortBy(fn ($r) => [
                mb_strtolower((string) ($r['product'] ?? '')),
                (string) ($r['date'] ?? ''),
                $r['direction'] === 'Out' ? 0 : 1,
                (string) ($r['loan_number'] ?? ''),
            ])
            ->values();

        $outstandingOut = (float) $rows->where('direction', 'Out')->sum('outstanding');
        $outstandingIn = (float) $rows->where('direction', 'In')->sum('outstanding');

        return [
            'group_by' => 'product',
            'columns' => [
                ['key' => 'date', 'label' => 'Loan Date', 'format' => 'date'],
                ['key' => 'loan_number', 'label' => 'Loan #'],
                ['key' => 'direction', 'label' => 'Direction'],
                ['key' => 'product', 'label' => 'Product'],
                ['key' => 'supplier', 'label' => 'Supplier / Partner'],
                ['key' => 'received_by', 'label' => 'Received By'],
                ['key' => 'request_received_by', 'label' => 'Request Received By'],
                ['key' => 'handed_over_by', 'label' => 'Handed Over By'],
                ['key' => 'loaned', 'label' => 'Loaned', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'returned', 'label' => 'Returned', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'return_dates', 'label' => 'Return Dates (Qty)'],
                ['key' => 'closed_date', 'label' => 'Closed Date', 'format' => 'date'],
                ['key' => 'outstanding', 'label' => 'Outstanding', 'align' => 'right', 'format' => 'qty'],
            ],
            'rows' => $rows->all(),
            'totals' => [
                'loaned' => (float) $rows->sum('loaned'),
                'returned' => (float) $rows->sum('returned'),
                'received_on_loan' => (float) $rows->where('direction', 'In')->sum('loaned'),
                'sent_on_loan' => (float) $rows->where('direction', 'Out')->sum('loaned'),
                'received_back' => (float) $rows->where('direction', 'Out')->sum('returned'),
                'returned_to_partner' => (float) $rows->where('direction', 'In')->sum('returned'),
                'outstanding' => (float) $rows->sum('outstanding'),
                'outstanding_out' => $outstandingOut,
                'outstanding_in' => $outstandingIn,
                'net_out' => round($outstandingOut - $outstandingIn, 2),
            ],
        ];
    }

    private function sampleStock(array $filters): array
    {
        $productId = $filters['product_id'] ?? null;
        $companyId = $filters['company_id'] ?? null;

        $batches = Batch::with(['product:id,name,company_id', 'product.company:id,name'])
            ->samples()
            ->inStock()
            ->when($productId, fn ($q, $id) => $q->where('product_id', $id))
            ->when($companyId, fn ($q, $id) => $q->whereHas('product', fn ($p) => $p->where('company_id', $id)))
            ->orderBy('product_id')
            ->orderByRaw('expiry_date IS NULL, expiry_date ASC')
            ->get();

        $rows = $batches->map(fn ($b) => [
            'product' => $b->product?->name,
            'supplier' => $b->product?->company?->name,
            'batch_number' => $b->batch_number,
            'expiry_date' => $b->expiry_date?->toDateString(),
            'qty' => (float) $b->qty_available,
        ])->values();

        return [
            'columns' => [
                ['key' => 'product', 'label' => 'Product'],
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'batch_number', 'label' => 'Batch'],
                ['key' => 'expiry_date', 'label' => 'Expiry', 'format' => 'date'],
                ['key' => 'qty', 'label' => 'Sample Qty', 'align' => 'right', 'format' => 'qty'],
            ],
            'rows' => $rows->all(),
            'totals' => ['qty' => (float) $rows->sum('qty')],
        ];
    }

    /**
     * Sample-stock card: opening, received, issued (from sample stock) and closing
     * sample balance per product. Tracks movements on sample batches only, so it
     * foots to sample on-hand. A sample issue that fell back to normal stock is a
     * movement on a normal batch and belongs to the actual-stock reports instead.
     */
    private function sampleMovement(Carbon $from, Carbon $to, array $filters): array
    {
        $companyId = $filters['company_id'] ?? null;
        $productId = $filters['product_id'] ?? null;
        $start = $from->copy()->startOfDay();
        $end = $to->copy()->endOfDay();

        $byCompany = fn ($q, $id) => $q->whereHas('product', fn ($p) => $p->where('company_id', $id));
        $sampleBatch = fn ($q) => $q->whereHas('batch', fn ($b) => $b->where('is_sample', true));

        $opening = StockMovement::query()
            ->where('created_at', '<', $start)
            ->where($sampleBatch)
            ->when($productId, fn ($q, $id) => $q->where('product_id', $id))
            ->when($companyId, $byCompany)
            ->selectRaw('product_id, SUM(quantity) as qty')
            ->groupBy('product_id')
            ->pluck('qty', 'product_id');

        $inRange = StockMovement::query()
            ->whereBetween('created_at', [$start, $end])
            ->where($sampleBatch)
            ->when($productId, fn ($q, $id) => $q->where('product_id', $id))
            ->when($companyId, $byCompany)
            ->selectRaw('product_id, type, SUM(quantity) as qty')
            ->groupBy('product_id', 'type')
            ->get()
            ->groupBy('product_id');

        $products = Product::query()
            ->with('company:id,name')
            ->when($productId, fn ($q, $id) => $q->where('id', $id))
            ->when($companyId, fn ($q, $id) => $q->where('company_id', $id))
            ->get()
            ->keyBy('id');

        $rows = $opening->keys()->merge($inRange->keys())->unique()
            ->filter(fn ($id) => $products->has($id))
            ->map(function ($id) use ($opening, $inRange, $products) {
                $product = $products[$id];
                $open = (float) ($opening[$id] ?? 0);
                $byType = ($inRange[$id] ?? collect())->keyBy('type');

                $received = (float) ($byType->get('sample_in')?->qty ?? 0);
                $issued = -(float) ($byType->get('sample_out')?->qty ?? 0); // stored negative → show positive out
                $adjustments = (float) ($inRange[$id] ?? collect())
                    ->whereNotIn('type', ['sample_in', 'sample_out'])
                    ->sum('qty');

                return [
                    'product' => $product->name,
                    'supplier' => $product->company?->name,
                    'opening' => round($open, 2),
                    'received' => round($received, 2),
                    'issued' => round($issued, 2),
                    'adjustments' => round($adjustments, 2),
                    'closing' => round($open + $received - $issued + $adjustments, 2),
                ];
            })
            ->sortBy('product')->values();

        return [
            'columns' => [
                ['key' => 'product', 'label' => 'Product'],
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'opening', 'label' => 'Opening', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'received', 'label' => 'Received (In)', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'issued', 'label' => 'Issued (Out)', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'adjustments', 'label' => 'Adjustments', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'closing', 'label' => 'Closing Qty', 'align' => 'right', 'format' => 'qty'],
            ],
            'rows' => $rows->all(),
            'totals' => [
                'opening' => round((float) $rows->sum('opening'), 2),
                'received' => round((float) $rows->sum('received'), 2),
                'issued' => round((float) $rows->sum('issued'), 2),
                'adjustments' => round((float) $rows->sum('adjustments'), 2),
                'closing' => round((float) $rows->sum('closing'), 2),
            ],
        ];
    }

    /** Samples given away per product: quantity and cost value (Rs 0 when drawn from sample stock). */
    private function sampleIssueByProduct(Carbon $from, Carbon $to, array $filters): array
    {
        $companyId = $filters['company_id'] ?? null;
        $productId = $filters['product_id'] ?? null;

        $items = SampleIssueItem::query()
            ->whereHas('issue', fn ($q) => $q->where('status', SampleIssue::STATUS_POSTED)
                ->whereDate('issue_date', '>=', $from)->whereDate('issue_date', '<=', $to))
            ->when($productId, fn ($q, $id) => $q->where('product_id', $id))
            ->when($companyId, fn ($q, $id) => $q->whereHas('product', fn ($p) => $p->where('company_id', $id)))
            ->with('product:id,name,company_id', 'product.company:id,name')
            ->get()
            ->groupBy('product_id');

        $rows = $items->map(function ($group) {
            $product = $group->first()->product;

            return [
                'product' => $product?->name,
                'supplier' => $product?->company?->name,
                'qty' => (float) $group->sum('quantity'),
                'cost' => round((float) $group->sum('cost_amount'), 2),
            ];
        })->sortByDesc('qty')->values();

        return [
            'columns' => [
                ['key' => 'product', 'label' => 'Product'],
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'qty', 'label' => 'Qty Issued', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'cost', 'label' => 'Cost Value', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows->all(),
            'totals' => [
                'qty' => (float) $rows->sum('qty'),
                'cost' => round((float) $rows->sum('cost'), 2),
            ],
        ];
    }

    /** Samples given away per customer / recipient: number of issues, quantity and cost value. */
    private function sampleIssueByRecipient(Carbon $from, Carbon $to, array $filters): array
    {
        $customerId = $filters['customer_id'] ?? null;

        $issues = SampleIssue::query()
            ->where('status', SampleIssue::STATUS_POSTED)
            ->whereDate('issue_date', '>=', $from)->whereDate('issue_date', '<=', $to)
            ->when($customerId, fn ($q, $id) => $q->where('customer_id', $id))
            ->with('customer:id,name,city')
            ->get();

        $rows = $issues->groupBy(fn ($i) => $i->customer_id.'|'.($i->recipient_name ?? ''))
            ->map(function ($group) {
                $first = $group->first();

                return [
                    'customer' => $first->customer?->name,
                    'recipient' => $first->recipient_name,
                    'issues' => $group->count(),
                    'qty' => round((float) $group->sum('total_quantity'), 2),
                    'cost' => round((float) $group->sum('total_cost'), 2),
                ];
            })
            ->sortByDesc('qty')->values();

        return [
            'columns' => [
                ['key' => 'customer', 'label' => 'Customer'],
                ['key' => 'recipient', 'label' => 'Recipient / Doctor'],
                ['key' => 'issues', 'label' => 'Issues', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'qty', 'label' => 'Qty Issued', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'cost', 'label' => 'Cost Value', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows->all(),
            'totals' => [
                'issues' => (int) $rows->sum('issues'),
                'qty' => (float) $rows->sum('qty'),
                'cost' => round((float) $rows->sum('cost'), 2),
            ],
        ];
    }

    /**
     * Per-product stock movement ("stock card"). stock_movements is the append-only
     * truth and reconciles to qty_available, so opening/closing come from signed
     * movement sums. Bonus is folded into each sale/purchase movement quantity, so
     * the bonus columns are overlaid from the source invoice items to expose how
     * much of the in/out flow was free. Out is split into Billed (Out) + Bonus (Out)
     * so the two add up to the units that left stock: the bonus give-away is deducted
     * from stock (inside the sale movement) yet billed to no one.
     *
     * Note: `value` is the CURRENT on-hand value at cost (Σ qty_available ×
     * effective_cost, same as Stock Position) — exact when run to today; `closing`
     * qty is the movement-derived figure as of `to`.
     */
    private function stockMovement(Carbon $from, Carbon $to, array $filters): array
    {
        $companyId = $filters['company_id'] ?? null;
        $productId = $filters['product_id'] ?? null;
        $start = $from->copy()->startOfDay();
        $end = $to->copy()->endOfDay();

        $byCompany = fn ($q, $id) => $q->whereHas('product', fn ($p) => $p->where('company_id', $id));

        // Free-sample batches are reported by the Samples reports; exclude their
        // movements here so "actual stock" foots to normal on-hand. (A sample issue
        // that fell back to NORMAL stock is a movement on a normal batch, so it is
        // kept — that stock genuinely left.)
        $normalBatch = fn ($q) => $q->whereHas('batch', fn ($b) => $b->where('is_sample', false));

        // Opening on-hand per product = signed sum of every movement before the window.
        $opening = StockMovement::query()
            ->where('created_at', '<', $start)
            ->where($normalBatch)
            ->when($productId, fn ($q, $id) => $q->where('product_id', $id))
            ->when($companyId, $byCompany)
            ->selectRaw('product_id, SUM(quantity) as qty')
            ->groupBy('product_id')
            ->pluck('qty', 'product_id');

        // In-range movements bucketed by type per product.
        $inRange = StockMovement::query()
            ->whereBetween('created_at', [$start, $end])
            ->where($normalBatch)
            ->when($productId, fn ($q, $id) => $q->where('product_id', $id))
            ->when($companyId, $byCompany)
            ->selectRaw('product_id, type, SUM(quantity) as qty')
            ->groupBy('product_id', 'type')
            ->get()
            ->groupBy('product_id');

        // Bonus received (purchases) / given (sales) per product, from the source items.
        $bonusIn = PurchaseInvoiceItem::query()
            ->whereHas('invoice', fn ($q) => $q->where('status', 'posted')
                ->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to))
            ->when($productId, fn ($q, $id) => $q->where('product_id', $id))
            ->when($companyId, $byCompany)
            ->selectRaw('product_id, SUM(bonus_quantity) as qty')
            ->groupBy('product_id')
            ->pluck('qty', 'product_id');

        $bonusOut = SalesInvoiceItem::query()
            ->whereHas('invoice', fn ($q) => $q->where('status', 'posted')
                ->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to))
            ->when($productId, fn ($q, $id) => $q->where('product_id', $id))
            ->when($companyId, $byCompany)
            ->selectRaw('product_id, SUM(bonus_quantity) as qty')
            ->groupBy('product_id')
            ->pluck('qty', 'product_id');

        // Product meta + current value at cost (same subquery as stock-position).
        $products = Product::query()
            ->select('products.*')
            ->with('company:id,name')
            ->when($productId, fn ($q, $id) => $q->where('id', $id))
            ->when($companyId, fn ($q, $id) => $q->where('company_id', $id))
            ->addSelect([
                'stock_value' => Batch::selectRaw('COALESCE(SUM(qty_available * effective_cost), 0)')
                    ->whereColumn('batches.product_id', 'products.id')
                    ->where('is_sample', false),
            ])
            ->get()
            ->keyBy('id');

        // One row per product with any opening balance or in-range movement, kept
        // within the product/company filter set.
        $rows = $opening->keys()->merge($inRange->keys())->unique()
            ->filter(fn ($id) => $products->has($id))
            ->map(function ($id) use ($opening, $inRange, $bonusIn, $bonusOut, $products) {
                $product = $products[$id];
                $open = (float) ($opening[$id] ?? 0);
                $byType = ($inRange[$id] ?? collect())->keyBy('type');

                $purchased = (float) ($byType->get('purchase')?->qty ?? 0);
                $sold = -(float) ($byType->get('sale')?->qty ?? 0); // stored negative → show positive out
                // Sale returns, purchase returns, manual adjustments and reservations
                // all net here so closing foots to the movement truth.
                $adjustments = (float) ($inRange[$id] ?? collect())
                    ->whereNotIn('type', ['purchase', 'sale'])
                    ->sum('qty');

                // Bonus is folded into the sale movement, so `sold` = billed + bonus
                // that physically left stock. Split it: Billed (Out) is what the
                // customer paid for, Bonus (Out) is the free units given away.
                $bonusUnitsOut = (float) ($bonusOut[$id] ?? 0);
                $billed = $sold - $bonusUnitsOut;

                return [
                    'product' => $product->name,
                    'supplier' => $product->company?->name,
                    'opening' => round($open, 2),
                    'purchased' => round($purchased, 2),
                    'bonus_in' => (float) ($bonusIn[$id] ?? 0),
                    'billed' => round($billed, 2),
                    'bonus_out' => $bonusUnitsOut,
                    'adjustments' => round($adjustments, 2),
                    // Billed + Bonus = every unit that left via sales, so closing
                    // still foots to the movement truth (qty_available).
                    'closing' => round($open + $purchased - $sold + $adjustments, 2),
                    'value' => round((float) ($product->stock_value ?? 0), 2),
                ];
            })
            ->sortBy('product')->values();

        return [
            'columns' => [
                ['key' => 'product', 'label' => 'Product'],
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'opening', 'label' => 'Opening', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'purchased', 'label' => 'Purchased (In)', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'bonus_in', 'label' => 'Bonus In', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'billed', 'label' => 'Billed (Out)', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'bonus_out', 'label' => 'Bonus (Out)', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'adjustments', 'label' => 'Returns/Adj', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'closing', 'label' => 'Closing Qty', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'value', 'label' => 'Value at Cost', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows->all(),
            'totals' => [
                'opening' => round((float) $rows->sum('opening'), 2),
                'purchased' => round((float) $rows->sum('purchased'), 2),
                'bonus_in' => (float) $rows->sum('bonus_in'),
                'billed' => round((float) $rows->sum('billed'), 2),
                'bonus_out' => (float) $rows->sum('bonus_out'),
                'adjustments' => round((float) $rows->sum('adjustments'), 2),
                'closing' => round((float) $rows->sum('closing'), 2),
                'value' => round((float) $rows->sum('value'), 2),
            ],
        ];
    }

    private function slowFastMoving(Carbon $from, Carbon $to, array $filters): array
    {
        $sold = SalesInvoiceItem::query()
            ->whereHas('invoice', fn ($q) => $q->where('status', 'posted')
                ->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to))
            ->get()
            ->groupBy('product_id')
            ->map(fn ($group) => (float) $group->sum('quantity'));

        $products = Product::active()->withSum('batches as stock', 'qty_available')->get();

        $rows = $products->map(fn ($product) => [
            'product' => $product->name,
            'sold' => (float) ($sold[$product->id] ?? 0),
            'stock' => (float) ($product->stock ?? 0),
        ]);

        $rows = (($filters['order'] ?? 'slow') === 'fast')
            ? $rows->sortByDesc('sold')->values()
            : $rows->sortBy('sold')->values();

        return [
            'columns' => [
                ['key' => 'product', 'label' => 'Product'],
                ['key' => 'sold', 'label' => 'Qty Sold in Period', 'align' => 'right', 'format' => 'qty'],
                ['key' => 'stock', 'label' => 'Current Stock', 'align' => 'right', 'format' => 'qty'],
            ],
            'rows' => $rows->all(),
            'totals' => ['sold' => (float) $rows->sum('sold'), 'stock' => (float) $rows->sum('stock')],
        ];
    }

    private function outstanding(): array
    {
        $customers = Customer::active()
            ->withSum('ledgerEntries as debit_sum', 'debit')
            ->withSum('ledgerEntries as credit_sum', 'credit')
            ->orderBy('name')
            ->get();
        $balances = $customers->mapWithKeys(fn (Customer $customer) => [
            $customer->id => round((float) $customer->debit_sum - (float) $customer->credit_sum, 2),
        ]);
        $ages = $this->ledger->customerAging($balances->filter(fn ($balance) => $balance > 0)->keys()->all());

        $rows = $customers
            ->map(function (Customer $customer) use ($balances, $ages) {
                $aging = $ages[$customer->id] ?? null;

                return [
                    'customer' => $customer->name,
                    'city' => $customer->city,
                    'balance' => $balances[$customer->id],
                    'current' => $aging['current'] ?? 0,
                    'd31_60' => $aging['31_60'] ?? 0,
                    'd61_90' => $aging['61_90'] ?? 0,
                    'over_90' => $aging['over_90'] ?? 0,
                ];
            })
            ->filter(fn ($row) => $row['balance'] != 0.0)
            ->sortByDesc('balance')->values();

        return [
            'columns' => [
                ['key' => 'customer', 'label' => 'Customer'],
                ['key' => 'city', 'label' => 'City'],
                ['key' => 'balance', 'label' => 'Balance', 'align' => 'right', 'format' => 'money'],
                ['key' => 'current', 'label' => '0–30', 'align' => 'right', 'format' => 'money'],
                ['key' => 'd31_60', 'label' => '31–60', 'align' => 'right', 'format' => 'money'],
                ['key' => 'd61_90', 'label' => '61–90', 'align' => 'right', 'format' => 'money'],
                ['key' => 'over_90', 'label' => '90+', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows->all(),
            'totals' => [
                'balance' => (float) $rows->sum('balance'),
                'current' => (float) $rows->sum('current'),
                'd31_60' => (float) $rows->sum('d31_60'),
                'd61_90' => (float) $rows->sum('d61_90'),
                'over_90' => (float) $rows->sum('over_90'),
            ],
        ];
    }

    private function supplierPayables(): array
    {
        $rows = Company::active()
            ->withSum('ledgerEntries as debit_sum', 'debit')
            ->withSum('ledgerEntries as credit_sum', 'credit')
            ->orderBy('name')
            ->get()
            ->map(fn (Company $company) => [
                'supplier' => $company->name,
                'balance' => round((float) $company->credit_sum - (float) $company->debit_sum, 2),
            ])
            ->filter(fn ($row) => $row['balance'] != 0.0)
            ->sortByDesc('balance')->values();

        return [
            'columns' => [
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'balance', 'label' => 'Payable', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows->all(),
            'totals' => ['balance' => (float) $rows->sum('balance')],
        ];
    }

    public function profitByMonth(): array
    {
        $today = now('Asia/Karachi');
        $start = $today->copy()->startOfMonth()->subMonths(11);
        $receipts = $this->receipts->byDay($start, $today)
            ->groupBy(fn ($amount, $day) => substr($day, 0, 7))
            ->map(fn ($values) => round($values->sum(), 2));

        $invoices = SalesInvoice::where('status', 'posted')
            ->whereDate('invoice_date', '>=', $start)
            ->get(['invoice_date', 'total_amount', 'total_cost', 'total_profit'])
            ->groupBy(fn ($invoice) => $invoice->invoice_date->format('Y-m'));

        $returns = SalesReturn::where('status', SalesReturn::STATUS_POSTED)
            ->whereDate('return_date', '>=', $start)
            ->get(['return_date', 'total_amount', 'total_cost'])
            ->groupBy(fn ($return) => $return->return_date->format('Y-m'));

        $rows = collect(range(0, 11))->map(function ($offset) use ($start, $invoices, $returns, $receipts) {
            $month = $start->copy()->addMonths($offset);
            $key = $month->format('Y-m');
            $group = $invoices[$key] ?? collect();
            $ret = $returns[$key] ?? collect();

            $grossSales = (float) $group->sum('total_amount');
            $retSales = (float) $ret->sum('total_amount');
            $retCost = (float) $ret->sum('total_cost');

            $netSales = round($grossSales - $retSales, 2);
            $netProfit = round((float) $group->sum('total_profit') - ($retSales - $retCost), 2);
            $payrollExpense = app(HrReportService::class)->totals($month->copy()->startOfMonth(), $month->copy()->endOfMonth())['expense'];
            $commissionExpense = app(CommissionService::class)->totals($month->copy()->startOfMonth(), $month->copy()->endOfMonth())['expense'];
            $operating = app(TreasuryService::class)->operatingAdjustments($month->copy()->startOfMonth(), $month->copy()->endOfMonth());

            return [
                'month' => $month->format('M Y'),
                'payroll_expense' => $payrollExpense,
                'profit_after_payroll' => round($netProfit - $payrollExpense, 2),
                'commission_expense' => $commissionExpense,
                'profit_after_staff' => round($netProfit - $payrollExpense - $commissionExpense, 2),
                'operating_expenses' => $operating['expenses'],
                'other_income' => $operating['other_income'],
                'operating_profit' => round($netProfit - $payrollExpense - $commissionExpense - $operating['expenses'] + $operating['other_income'], 2),
                'sales' => round($grossSales, 2),
                'returns' => round($retSales, 2),
                'net_sales' => $netSales,
                'received' => (float) $receipts->get($key, 0),
                'cost' => round((float) $group->sum('total_cost') - $retCost, 2),
                'profit' => $netProfit,
                'margin_pct' => $netSales > 0 ? round($netProfit / $netSales * 100, 1) : 0,
            ];
        });

        return [
            'columns' => [
                ['key' => 'month', 'label' => 'Month'],
                ['key' => 'payroll_expense', 'label' => 'Payroll Expense', 'align' => 'right', 'format' => 'money'],
                ['key' => 'profit_after_payroll', 'label' => 'Profit after Payroll', 'align' => 'right', 'format' => 'money'],
                ['key' => 'commission_expense', 'label' => 'Commission Expense', 'align' => 'right', 'format' => 'money'],
                ['key' => 'profit_after_staff', 'label' => 'Profit after Payroll & Commission', 'align' => 'right', 'format' => 'money'],
                ['key' => 'operating_expenses', 'label' => 'Treasury Expenses', 'align' => 'right', 'format' => 'money'],
                ['key' => 'other_income', 'label' => 'Other Income', 'align' => 'right', 'format' => 'money'],
                ['key' => 'operating_profit', 'label' => 'Operating Profit', 'align' => 'right', 'format' => 'money'],
                ['key' => 'sales', 'label' => 'Gross Sales', 'align' => 'right', 'format' => 'money'],
                ['key' => 'returns', 'label' => 'Returns', 'align' => 'right', 'format' => 'money'],
                ['key' => 'net_sales', 'label' => 'Net Sales', 'align' => 'right', 'format' => 'money'],
                ['key' => 'received', 'label' => 'Actual Received', 'align' => 'right', 'format' => 'money'],
                ['key' => 'cost', 'label' => 'Net Cost', 'align' => 'right', 'format' => 'money'],
                ['key' => 'profit', 'label' => 'Net Profit', 'align' => 'right', 'format' => 'money'],
                ['key' => 'margin_pct', 'label' => 'Margin %', 'align' => 'right', 'format' => 'pct'],
            ],
            'rows' => $rows->all(),
            'totals' => [
                'sales' => (float) $rows->sum('sales'),
                'returns' => (float) $rows->sum('returns'),
                'net_sales' => (float) $rows->sum('net_sales'),
                'received' => round($rows->sum('received'), 2),
                'cost' => (float) $rows->sum('cost'),
                'profit' => (float) $rows->sum('profit'),
                'payroll_expense' => (float) $rows->sum('payroll_expense'),
                'profit_after_payroll' => (float) $rows->sum('profit_after_payroll'),
                'commission_expense' => (float) $rows->sum('commission_expense'),
                'operating_expenses' => (float) $rows->sum('operating_expenses'),
                'other_income' => (float) $rows->sum('other_income'),
                'operating_profit' => (float) $rows->sum('operating_profit'),
                'profit_after_staff' => (float) $rows->sum('profit_after_staff'),
            ],
            'chart' => $rows->map(fn ($row) => [
                'label' => $row['month'],
                'sales' => $row['net_sales'],
                'profit' => $row['profit'],
                'received' => $row['received'],
            ])->all(),
            'notes' => [CustomerReceiptReport::NOTE, 'Receipts are shown separately and do not change sales, cost of goods, or profit.'],
        ];
    }

    /**
     * Sales and profit chart points constrained to an explicit dashboard period.
     * Short ranges are shown daily; longer ranges are grouped by calendar month.
     */
    public function salesProfitTrend(Carbon $from, Carbon $to): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->endOfDay();
        $daily = $from->diffInDays($to) <= 45;
        $keyFormat = $daily ? 'Y-m-d' : 'Y-m';
        $labelFormat = $daily ? 'd M' : 'M Y';
        $startDate = $from->toDateString();
        $nextDate = $to->copy()->addDay()->toDateString();
        // Aggregate by date in SQL, then group into the selected chart buckets.
        // date() is common to SQLite and MySQL; the range predicates can use indexes.
        $bucket = fn ($row) => $daily ? $row->activity_day : substr($row->activity_day, 0, 7);
        $receipts = $this->receipts->byDay($from, $to)
            ->groupBy(fn ($amount, $day) => $daily ? $day : substr($day, 0, 7))
            ->map(fn ($values) => round($values->sum(), 2));

        $invoices = SalesInvoice::where('status', 'posted')
            ->where('invoice_date', '>=', $startDate)->where('invoice_date', '<', $nextDate)
            ->selectRaw('DATE(invoice_date) AS activity_day, COUNT(*) AS invoice_count, SUM(total_amount) AS amount, SUM(total_cost) AS cost, SUM(total_profit) AS profit')
            ->groupBy('activity_day')->toBase()->get()->groupBy($bucket);

        $returns = SalesReturn::where('status', SalesReturn::STATUS_POSTED)
            ->where('return_date', '>=', $startDate)->where('return_date', '<', $nextDate)
            ->selectRaw('DATE(return_date) AS activity_day, SUM(total_amount) AS amount, SUM(total_cost) AS cost')
            ->groupBy('activity_day')->toBase()->get()->groupBy($bucket);

        $purchases = PurchaseInvoice::where('status', 'posted')
            ->where('invoice_date', '>=', $startDate)->where('invoice_date', '<', $nextDate)
            ->selectRaw('DATE(invoice_date) AS activity_day, SUM(total_amount) AS amount')
            ->groupBy('activity_day')->toBase()->get()->groupBy($bucket);
        $purchaseReturns = PurchaseReturn::query()
            ->where('return_date', '>=', $startDate)->where('return_date', '<', $nextDate)
            ->selectRaw('DATE(return_date) AS activity_day, SUM(total_amount) AS amount')
            ->groupBy('activity_day')->toBase()->get()->groupBy($bucket);

        $cursor = $daily ? $from->copy() : $from->copy()->startOfMonth();
        $last = $daily ? $to->copy()->startOfDay() : $to->copy()->startOfMonth();
        $points = [];

        while ($cursor->lte($last)) {
            $key = $cursor->format($keyFormat);
            $sales = $invoices[$key] ?? collect();
            $creditNotes = $returns[$key] ?? collect();
            $returnedRevenue = (float) $creditNotes->sum('amount');
            $returnedCost = (float) $creditNotes->sum('cost');

            $points[] = [
                'label' => $cursor->format($labelFormat),
                'sales' => round((float) $sales->sum('amount') - $returnedRevenue, 2),
                'profit' => round((float) $sales->sum('profit') - ($returnedRevenue - $returnedCost), 2),
                'received' => (float) $receipts->get($key, 0),
                'cogs' => round((float) $sales->sum('cost') - $returnedCost, 2),
                'purchases' => round((float) ($purchases[$key] ?? collect())->sum('amount') - (float) ($purchaseReturns[$key] ?? collect())->sum('amount'), 2),
                'invoice_count' => (int) $sales->sum('invoice_count'),
            ];

            $daily ? $cursor->addDay() : $cursor->addMonth();
        }

        return $points;
    }
}
