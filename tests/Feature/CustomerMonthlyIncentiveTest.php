<?php

namespace Tests\Feature;

use App\Exports\ReportExport;
use App\Models\Company;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Payment;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Models\User;
use App\Services\CustomerMonthlyIncentiveReport;
use App\Services\CustomerMonthlyIncentives;
use App\Services\TreasuryService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SystemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class CustomerMonthlyIncentiveTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;
    private Product $first;
    private Product $second;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-09 13:00', 'Asia/Karachi'));
        $this->seed([RolePermissionSeeder::class, SystemSeeder::class]);
        $this->admin = User::role('Super Admin')->firstOrFail();
        $this->actingAs($this->admin);
        $this->customer = Customer::create(['name' => 'Incentive Pharmacy']);
        $supplier = Company::create(['name' => 'Supplier']);
        $this->first = Product::create(['company_id' => $supplier->id, 'name' => 'Product A']);
        $this->second = Product::create(['company_id' => $supplier->id, 'name' => 'Product B']);
    }

    public function test_mixed_rates_discounted_values_and_whole_invoice_payment_unlock(): void
    {
        $this->rate(null, 'fixed', 70);
        $this->rate($this->first, 'percent', 5);
        $invoice = $this->sale(1125, 'MP-12');
        $invoice->items()->create(['product_id' => $this->first->id, 'quantity' => 5, 'bonus_quantity' => 1, 'trade_price' => 100, 'net_amount' => 425]);
        $invoice->items()->create(['product_id' => $this->second->id, 'quantity' => 10, 'net_amount' => 700]);
        $this->receipt($invoice, 425);
        $this->assertSame(0, $this->period()['due']);
        $this->assertSame(72125, $this->period()['pending']);
        $this->receipt($invoice, 700);
        $period = $this->period();
        $this->assertSame(72125, $period['earned']);
        $this->assertSame(72100, $period['due']);
        $this->assertSame([500, 1000], array_column($period['rows'], 'qty'));
        $this->assertSame([2125, 70000], array_column($period['rows'], 'earned'));
        $this->assertSame(['MP-12'], $period['rows'][0]['mp_refs']);

        $this->get(route('customer-incentives.index', ['customer' => $this->customer->id, 'month' => '2026-11']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('activity.data.0.months.0.due', 72100)->where('auth.permissions', fn ($list) => in_array('view-customer-incentives', $list->all(), true)));
        $this->get(route('ledger.customer', $this->customer))
            ->assertInertia(fn (Assert $page) => $page->where('incentives.0.due', 72100)->where('outstanding', 0));
        $this->get(route('customer-incentives.pdf', ['customer' => $this->customer->id, 'month' => '2026-11']))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename=monthly-incentive-incentive-pharmacy-2026-11.pdf');
        $html = view('pdf.customer-incentive', ['customer' => $this->customer->name, 'period' => $period])->render();
        $this->assertStringContainsString('MP-12', $html);
        $this->assertStringContainsString('Qty&nbsp;Ordered', $html);
        $this->assertStringContainsString('Invoice #', $html);
        $this->assertStringContainsString('<div class="stamp"></div>', $html);
        $this->assertStringNotContainsString('Payment Status', $html);
        $this->assertStringNotContainsString(' / unit', $html);
        $this->assertStringContainsString('Receiver Signature', $html);
        $this->assertStringContainsString('Rs 721</td>', $html);
        $this->assertStringNotContainsString('<footer', $html);
        $period['rows'][0]['mp_refs'][] = 'MP-15';
        $this->assertStringContainsString('MP-12, MP-15', view('pdf.customer-incentive', ['customer' => $this->customer->name, 'period' => $period])->render());
    }

    public function test_rule_versions_are_automatic_and_preserve_past_months(): void
    {
        $url = route('customer-incentives.rates', $this->customer);
        $this->post($url, ['name' => 'Original per-unit rate', 'month' => '2026-10', 'mode' => 'fixed', 'rate' => 25])
            ->assertRedirect()->assertSessionHasNoErrors();
        $previous = DB::table(CustomerMonthlyIncentives::RATES)->sole();
        $revision = ['name' => 'January update', 'month' => '2027-01', 'mode' => 'fixed', 'rate' => 40, 'version_id' => $previous->id];
        $this->postJson($url, array_replace($revision, ['month' => '2026-11']))->assertUnprocessable()->assertJsonValidationErrors('month');
        $this->post($url, $revision)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($url, array_replace($revision, ['month' => '2027-02']))->assertUnprocessable()->assertJsonValidationErrors('version_id');
        $this->get(route('customer-incentives.rules', ['search' => 'January']))->assertInertia(fn (Assert $page) => $page
            ->component('customer-incentives/rules')->has('rules.data', 1)->where('rules.data.0.current.rate', 2500)
            ->where('rules.data.0.name', 'January update'));
        $this->getJson(route('customer-incentives.rules.history', $previous->id))->assertOk()->assertJsonCount(2)
            ->assertJsonPath('0.name', 'January update')->assertJsonPath('1.name', 'Original per-unit rate');

        $this->travelTo(Carbon::parse('2027-02-03 13:00', 'Asia/Karachi'));
        foreach (['2026-11-20', '2027-01-20'] as $date) {
            $invoice = $this->sale(100, 'MP-'.$date, $date);
            $invoice->items()->create(['product_id' => $this->first->id, 'quantity' => 1, 'net_amount' => 100]);
            $this->receipt($invoice, 100)->update(['payment_date' => '2027-02-02']);
        }
        $this->assertSame(2500, $this->period('2026-11')['due']);
        $this->assertSame(4000, $this->period('2027-01')['due']);
    }

    public function test_bulk_rule_setup_supports_selected_and_all_active_customers_without_overwriting(): void
    {
        $second = Customer::create(['name' => 'Second pharmacy']);
        $third = Customer::create(['name' => 'Third pharmacy']);
        $inactive = Customer::create(['name' => 'Inactive pharmacy', 'status' => 'inactive']);
        $archived = Customer::create(['name' => 'Archived pharmacy']);
        $archived->delete();
        $url = route('customer-incentives.rules.store');
        $rule = ['name' => 'Group rate', 'month' => '2026-11', 'product_id' => $this->first->id, 'mode' => 'fixed', 'rate' => 25];

        $this->postJson($url, $rule + ['all_customers' => false, 'customer_ids' => [$this->customer->id, $inactive->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('customer_ids');
        $this->assertDatabaseCount(CustomerMonthlyIncentives::RATES, 0);
        $this->post($url, $rule + ['all_customers' => false, 'customer_ids' => [$this->customer->id, $second->id]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount(CustomerMonthlyIncentives::RATES, 2);

        $this->post($url, array_replace($rule, ['name' => 'All-customer rate', 'rate' => 40]) + ['all_customers' => true, 'customer_ids' => []])
            ->assertRedirect()->assertSessionHas('success', '1 customer rule(s) created. 2 existing rule(s) left unchanged.');
        $this->assertSame([$this->customer->id => 2500, $second->id => 2500, $third->id => 4000],
            DB::table(CustomerMonthlyIncentives::RATES)->orderBy('customer_id')->pluck('rate', 'customer_id')->all());
        $this->assertDatabaseCount('treasury_entries', 0);
    }

    public function test_activity_filters_invoice_dates_without_prorating_monthly_payouts(): void
    {
        $this->rate(null, 'fixed', 70);
        foreach (['2026-11-10', '2026-11-21', '2026-12-02'] as $date) {
            $invoice = $this->sale(100, 'MP-'.$date, $date);
            $invoice->items()->create(['product_id' => $this->first->id, 'quantity' => 1, 'bonus_quantity' => 1, 'net_amount' => 100]);
            $this->receipt($invoice, 100);
        }
        $this->post(route('customer-incentives.historical', $this->customer), ['month' => '2026-11', 'amount' => '30', 'paid_on' => '2026-12-05',
            'reference' => 'VOUCHER-M1', 'request_key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $filters = ['from' => '2026-11-20', 'to' => '2026-12-02'];
        $this->get(route('customer-incentives.index', $filters))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('activity.data', 1)->has('activity.data.0.months', 2)->where('activity.data.0.months.0.due', 0)
            ->where('activity.data.0.months.0.range_pending', 0)->where('activity.data.0.months.1.range_earned', 7000)
            ->where('activity.data.0.months.1.due', 11000)->where('activity.data.0.months.1.rows', []));
        $this->get(route('customer-incentives.index', $filters + ['customer' => $this->customer->id]))->assertInertia(fn (Assert $page) => $page
            ->where('activity.data.0.months.1.rows.0.qty', 100)->where('activity.data.0.months.1.rows.0.lines.0.mp_ref', 'MP-2026-11-21')
            ->where('activity.data.0.months.1.rows.0.lines.0.incentive', 7000)->where('activity.data.0.months.1.payouts.0.reference', 'VOUCHER-M1'));

        $this->customer = Customer::create(['name' => 'Second Pharmacy']);
        $this->rate($this->first, 'percent', 5);
        $sale = $this->sale(100, 'SECOND-MP', '2026-11-21');
        $sale->items()->create(['product_id' => $this->first->id, 'quantity' => 1, 'net_amount' => 100]);
        $this->receipt($sale, 100);
        $this->get(route('customer-incentives.index', $filters))->assertInertia(fn (Assert $page) => $page
            ->has('activity.data', 2)->where('activity.data.0.months.1.range_earned', 7000)
            ->where('activity.data.1.months.0.range_earned', 500)->where('activity.data.1.months.0.paid', 0));
        $this->assertDatabaseCount('treasury_entries', 0);
    }

    public function test_returns_header_allocation_and_reversed_or_unbacked_payments(): void
    {
        $this->rate($this->first, 'percent', 10);
        $invoice = $this->sale(855, 'MP-24');
        // Final document amount apportions the header discount across both lines.
        $line = $invoice->items()->create(['product_id' => $this->first->id, 'quantity' => 5, 'bonus_quantity' => 1, 'net_amount' => 450]);
        $invoice->items()->create(['product_id' => $this->second->id, 'quantity' => 5, 'net_amount' => 500]);
        $return = SalesReturn::create(['return_number' => 'SR-INC', 'sales_invoice_id' => $invoice->id, 'customer_id' => $this->customer->id,
            'warehouse_id' => 1, 'return_date' => '2026-12-02', 'total_amount' => 90, 'status' => 'posted']);
        $return->items()->create(['sales_invoice_item_id' => $line->id, 'product_id' => $this->first->id, 'quantity' => 2, 'bonus_quantity' => 1]);
        $adjustment = $this->receipt($invoice, 765, method: 'adjustment');
        $this->assertSame(0, $this->period()['due']);
        $adjustment->update(['status' => 'cancelled']);
        $unfunded = $this->receipt($invoice, 765, tender: 70000);
        $this->assertSame(0, $this->period()['due']);
        $unfunded->update(['status' => 'cancelled']);
        $paid = $this->receipt($invoice, 765);
        $period = $this->period();
        $this->assertSame(400, $period['rows'][0]['qty']);
        $this->assertSame(32400, $period['rows'][0]['value']);
        $this->assertSame(3240, $period['earned']);
        $paid->update(['status' => 'cancelled']);
        $this->assertSame(0, $this->period()['due']);
    }

    public function test_a_fully_allocated_payment_can_unlock_using_stored_whole_rupee_rounding(): void
    {
        $this->rate(null, 'fixed', 70);
        $invoice = $this->sale(101, 'MP-101');
        $invoice->items()->create(['product_id' => $this->first->id, 'quantity' => 1, 'net_amount' => 101]);
        $payment = $this->receipt($invoice, 101, tender: 10050);
        $this->assertSame(0, $this->period()['due']);
        $payment->update(['received_paisa' => 10100]);

        $this->assertSame(7000, $this->period()['due']);
        $report = app(\App\Services\CustomerReceiptReport::class);
        $this->assertEquals(100.50, $report->byInvoice([$invoice->id])[$invoice->id]);
    }

    public function test_report_filters_sales_without_prorating_balances_and_exports_the_same_data(): void
    {
        $this->rate(null, 'fixed', 70);
        foreach (['2026-11-10' => 'MP-10', '2026-11-21' => 'MP-21', '2026-11-22' => 'MP-22'] as $date => $ref) {
            $invoice = $this->sale(100, $ref, $date);
            $invoice->items()->create(['product_id' => $this->first->id, 'quantity' => 1, 'bonus_quantity' => 1, 'net_amount' => 100]);
            $this->receipt($invoice, $ref === 'MP-22' ? 50 : 100);
        }
        $this->post(route('customer-incentives.historical', $this->customer), [
            'month' => '2026-11', 'amount' => '30', 'paid_on' => '2026-12-05', 'reference' => 'OLD-PAYOUT', 'request_key' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        $key = CustomerMonthlyIncentiveReport::KEY;
        $this->get(route('reports.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('catalog.Financial', fn ($reports) => collect($reports)->contains('key', $key)));
        $this->get(route('reports.show', ['key' => $key]))->assertInertia(fn (Assert $page) => $page
            ->where('filterValues.from', '2026-11-01')->where('filterValues.to', '2026-11-30')
            ->where('businessDate', '2026-12-09')->where('dateRangeMax', '2026-12-09')->where('rows.0.range_earned', 140));
        $query = ['key' => $key, 'customer_id' => $this->customer->id, 'from' => '2026-11-20', 'to' => '2026-11-30'];
        $this->get(route('reports.show', $query))->assertInertia(fn (Assert $page) => $page
            ->component('reports/show')->where('report.key', $key)->has('rows', 1)
            ->where('notes', [])
            ->where('filterValues.from', '2026-11-20')->where('filterValues.to', '2026-11-30')
            ->where('columns.1.format', 'month')->where('rows.0.month', '2026-11')
            ->where('rows.0.range_earned', 70)->where('rows.0.range_pending', 70)->where('rows.0.month_paid', 30)->where('totals.month_due', 110)
            ->where('sections.0.rows.0.qty', 2)->where('sections.0.rows.0.mp_refs', 'MP-21')
            ->where('sections.1.rows.0.reference', 'OLD-PAYOUT')->where('chartViews.0.id', 'monthly-incentive-trend')
            ->where('chartViews.0.points.0.label', 'November 2026'));

        $filename = $key.'-2026-11-20-to-2026-11-30';
        $this->get(route('reports.show', $query + ['format' => 'pdf']))->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename='.$filename.'.pdf');
        $report = app(CustomerMonthlyIncentiveReport::class)->build($query);
        foreach ([$report, ...$report['sections']] as $table) {
            $html = view('pdf.partials.report-table', $table)->render();
            $this->assertStringContainsString('November 2026', $html);
            $this->assertStringContainsString('sized-report-columns', $html);
            $this->assertSame(100, array_sum(array_column($table['columns'], 'pdf_width')));
        }
        $productTable = view('pdf.partials.report-table', $report['sections'][0])->render();
        $this->assertStringContainsString('Paid MP Refs', $productTable);
        $this->assertStringNotContainsString('width: 24%;', $productTable);
        Excel::fake();
        $this->get(route('reports.show', $query + ['format' => 'xlsx']))->assertOk();
        Excel::assertDownloaded($filename.'.xlsx', function (ReportExport $export) {
            $sheet = (new Spreadsheet)->getActiveSheet();
            $headerRows = count($export->headings());
            $rows = $export->array();
            $sheet->fromArray($export->headings());
            $sheet->fromArray($rows, null, 'A'.($headerRows + 1));
            $export->styles($sheet);
            $serial = ExcelDate::PHPToExcel(Carbon::parse('2026-11-01', 'UTC'));
            $monthRows = array_keys(array_filter($rows, fn (array $row) => ($row[1] ?? null) === $serial));
            $this->assertCount(3, $monthRows);
            foreach ($monthRows as $index) {
                $this->assertSame('November 2026', $sheet->getCell('B'.($index + $headerRows + 1))->getFormattedValue());
            }

            return collect($rows)->contains(fn (array $row) => in_array('OLD-PAYOUT', array_map('strval', $row), true));
        });
        $this->getJson(route('reports.show', ['key' => $key, 'from' => '2026-12-02', 'to' => '2026-12-31']))
            ->assertUnprocessable()->assertJsonValidationErrors('from');
    }

    public function test_incentive_report_requires_incentive_access_even_with_general_report_permissions(): void
    {
        $actor = User::factory()->create();
        $actor->givePermissionTo(['reports.view', 'customers.view', 'ledger.view']);
        $this->assertTrue($actor->can('reports.view') && $actor->canViewSupplierDetails());
        $this->assertFalse($actor->can('view-customer-incentives'));
        $key = CustomerMonthlyIncentiveReport::KEY;
        $this->actingAs($actor)->get(route('reports.index'))->assertInertia(fn (Assert $page) => $page
            ->where('catalog.Financial', fn ($reports) => ! collect($reports)->contains('key', $key)));
        foreach ([[], ['format' => 'pdf'], ['format' => 'xlsx']] as $query) {
            $this->get(route('reports.show', ['key' => $key] + $query))->assertForbidden();
        }
    }

    public function test_historical_payouts_do_not_change_cash_or_trade_history_and_cannot_be_duplicated(): void
    {
        $payload = ['month' => '2026-10', 'amount' => '93.25', 'paid_on' => '2026-11-01', 'reference' => 'CASH-OLD-01', 'request_key' => (string) Str::uuid()];
        $url = route('customer-incentives.historical', $this->customer);
        $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($url, array_replace($payload, ['request_key' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonValidationErrors('reference');
        $this->assertDatabaseCount(CustomerMonthlyIncentives::PAYOUTS, 1);
        $this->assertSame(9325, $this->period('2026-10')['paid']);
        $this->assertSame(0, $this->period()['paid']);
        $this->assertDatabaseCount('treasury_entries', 0);
        $this->assertDatabaseCount('ledger_entries', 0);
        $this->assertDatabaseCount('payments', 0);

        $id = DB::table(CustomerMonthlyIncentives::PAYOUTS)->value('id');
        $this->post(route('customer-incentives.reverse', ['customer' => $this->customer->id, 'payout' => $id]), ['reason' => 'Duplicate historical recording'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, $this->period('2026-10')['paid']);
        $this->assertDatabaseCount('treasury_entries', 0);
    }

    public function test_live_payout_requires_closed_paid_month_available_cash_and_preserves_receivables(): void
    {
        $this->rate(null, 'fixed', 10);
        $invoice = $this->sale(200, null);
        $invoice->items()->create(['product_id' => $this->first->id, 'quantity' => 5, 'net_amount' => 200]);
        $this->receipt($invoice, 200);
        $open = $this->sale(200, null, '2026-12-01');
        $open->items()->create(['product_id' => $this->first->id, 'quantity' => 5, 'net_amount' => 200]);
        $this->receipt($open, 200);
        $this->assertSame(0, $this->period('2026-12')['due']);
        $this->assertSame(5000, $this->period('2026-12')['pending']);
        $account = FinancialAccount::create(['name' => 'Cash account', 'kind' => 'cash', 'active' => true]);
        DB::table('treasury_control')->where('id', 1)->update(['locked_at' => now(), 'go_live_date' => '2026-12-01']);
        $treasury = app(TreasuryService::class);
        $treasury->entry($account, 'opening', 'test', 1, 3500, '2026-12-01', $this->admin);
        $payload = ['month' => '2026-11', 'amount' => '50', 'account_id' => $account->id, 'reference' => 'VOUCHER-1', 'request_key' => (string) Str::uuid()];
        $url = route('customer-incentives.payouts', $this->customer);
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('finance');
        $this->assertDatabaseCount(CustomerMonthlyIncentives::PAYOUTS, 0);
        $this->post($url, array_replace($payload, ['amount' => '30']))->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, array_replace($payload, ['amount' => '30']))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2000, $this->period()['due']);
        $html = fn () => view('pdf.customer-incentive', ['customer' => $this->customer->name, 'period' => $this->period()])->render();
        $this->assertStringNotContainsString($invoice->invoice_number, $html());
        $this->assertStringContainsString('<td>—</td>', $html());
        $this->assertSame(500, $treasury->balance($account));
        $this->assertDatabaseCount('ledger_entries', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseCount(CustomerMonthlyIncentives::PAYOUTS, 1);
        $payout = DB::table(CustomerMonthlyIncentives::PAYOUTS)->sole();
        $this->assertSame(5000, json_decode($payout->basis, true)['due']);
        $this->post(route('customer-incentives.reverse', ['customer' => $this->customer->id, 'payout' => $payout->id]), ['reason' => 'Funds returned'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(5000, $this->period()['due']);
        $this->assertSame(3500, $treasury->balance($account));
    }

    public function test_field_staff_cannot_open_or_post_even_with_direct_finance_permissions(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Booker');
        $user->givePermissionTo(['customers.manage', 'payments.manage', 'finance.post', 'ledger.view', 'dashboard.view_all']);
        $this->actingAs($user)->get(route('customer-incentives.index'))->assertForbidden();
        $this->get(route('customer-incentives.rules'))->assertForbidden();
        $this->get(route('customer-incentives.rules.history', 1))->assertForbidden();
        $this->post(route('customer-incentives.rules.store'))->assertForbidden();
        $this->post(route('customer-incentives.historical', $this->customer))->assertForbidden();
        $this->post(route('customer-incentives.rates', $this->customer))->assertForbidden();
    }

    private function rate(?Product $product, string $mode, int $rate): void
    {
        $this->post(route('customer-incentives.rates', $this->customer), [
            'name' => 'Monthly test rate', 'month' => '2026-11', 'mode' => $mode, 'rate' => $rate, 'product_id' => $product?->id,
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function sale(int $total, ?string $ref, string $date = '2026-11-10'): SalesInvoice
    {
        return SalesInvoice::create(['invoice_number' => 'SI-'.Str::random(8), 'customer_id' => $this->customer->id, 'warehouse_id' => 1,
            'invoice_date' => $date, 'status' => 'posted', 'total_amount' => $total, 'mp_inv_ref' => $ref]);
    }

    private function receipt(SalesInvoice $invoice, int $amount, string $method = 'cash', ?int $tender = null): Payment
    {
        $payment = Payment::create(['payment_number' => 'RCV-'.Str::random(8), 'party_type' => 'customer', 'party_id' => $this->customer->id,
            'direction' => 'in', 'method' => $method, 'status' => 'completed', 'amount' => $amount, 'payment_date' => '2026-12-08', 'tendered_paisa' => $tender]);
        $payment->allocations()->create(['invoice_type' => 'sales_invoice', 'invoice_id' => $invoice->id, 'amount' => $amount]);

        return $payment;
    }

    private function period(string $month = '2026-11'): array
    {
        return app(CustomerMonthlyIncentives::class)->period($this->customer, $month);
    }
}
