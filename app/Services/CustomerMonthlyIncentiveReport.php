<?php

namespace App\Services;

use App\Support\Paisa;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class CustomerMonthlyIncentiveReport
{
    public const KEY = 'monthly-customer-incentives';

    public function __construct(private readonly CustomerMonthlyIncentives $incentives) {}

    public static function defaultDates(): array
    {
        $month = Carbon::today('Asia/Karachi')->subMonthNoOverflow();

        return ['from' => $month->copy()->startOfMonth()->toDateString(), 'to' => $month->endOfMonth()->toDateString()];
    }

    public function build(array $filters): array
    {
        $dates = self::defaultDates();
        $today = Carbon::today('Asia/Karachi');
        $from = ! empty($filters['from']) ? Carbon::parse($filters['from'], 'Asia/Karachi') : null;
        $to = ! empty($filters['to']) ? Carbon::parse($filters['to'], 'Asia/Karachi') : null;
        $from ??= $to?->copy()->startOfMonth() ?? Carbon::parse($dates['from'], 'Asia/Karachi');
        $to ??= ! empty($filters['from']) ? min($from->copy()->endOfMonth()->startOfDay(), $today) : Carbon::parse($dates['to'], 'Asia/Karachi');
        if ($from->year < 2000 || $from->gt($to) || $to->gt($today) || $to->gt($from->copy()->addYearsNoOverflow(2))) {
            throw ValidationException::withMessages(['from' => 'Choose an invoice date range up to two years, ending no later than today.']);
        }

        $rows = $products = $payouts = [];
        foreach ($this->incentives->reportActivity(isset($filters['customer_id']) ? (int) $filters['customer_id'] : null, $from, $to) as $record) {
            foreach ($record['months'] as $month) {
                $scope = ['customer' => $record['name'], 'month' => $month['month']];
                $rows[] = $scope + [
                    'month_start' => $month['month'].'-01',
                    'range_earned' => $month['range_earned'] / 100,
                    'range_pending' => $month['range_pending'] / 100,
                    'month_payable' => $month['payable'] / 100,
                    'month_paid' => $month['paid'] / 100,
                    'month_due' => $month['due'] / 100,
                    'month_excess' => $month['excess'] / 100,
                ];
                foreach ($month['rows'] as $product) {
                    $products[] = $scope + [
                        'product' => $product['product'], 'rule' => $product['rule'] ?: 'Monthly incentive',
                        'rate' => $product['mode'] === 'fixed' ? 'Rs '.Paisa::rupees($product['rate']) : rtrim(rtrim(Paisa::rupees($product['rate']), '0'), '.').'%',
                        'qty' => ($product['qty'] + $product['pending_qty']) / 100,
                        'mp_refs' => implode(', ', $product['mp_refs']),
                        'earned' => $product['earned'] / 100, 'pending' => $product['pending'] / 100,
                    ];
                }
                foreach ($month['payouts'] as $payout) {
                    $payouts[] = $scope + [
                        'paid_on' => $payout->paid_on, 'reference' => $payout->reference,
                        'source' => $payout->historical ? 'Historical' : 'Posted', 'status' => $payout->reversed_at ? 'Reversed' : 'Recorded',
                        'amount' => $payout->amount_paisa / 100,
                    ];
                }
            }
        }

        $scopeColumns = [$this->column('customer', 'Customer', wrap: true), $this->column('month', 'Incentive Month', 'month')];
        $summaryMoney = [
            'range_earned' => 'Earned in Range', 'range_pending' => 'Waiting in Range', 'month_payable' => 'Month Incentive',
            'month_paid' => 'Month Paid', 'month_due' => 'Month Due', 'month_excess' => 'Month Excess',
        ];
        $columns = $scopeColumns;
        foreach ($summaryMoney as $key => $label) $columns[] = $this->column($key, $label, 'money');

        return [
            'columns' => $this->printColumns($columns, [20, 14, 11, 11, 12, 10, 10, 12]),
            'rows' => $rows, 'totals' => $this->totals($rows, array_keys($summaryMoney)),
            'section_title' => 'Customer and Month Summary',
            'sections' => [
                [
                    'title' => 'Product Calculation in Date Range',
                    'columns' => $this->printColumns([...$scopeColumns, $this->column('product', 'Product', wrap: true), $this->column('rule', 'Applied Rule', wrap: true),
                        $this->column('rate', 'Rate'), $this->column('qty', 'Net Qty Ordered', 'qty'), $this->column('mp_refs', 'MP Refs (Paid Invoices)', wrap: true),
                        $this->column('earned', 'Earned', 'money'), $this->column('pending', 'Waiting', 'money')],
                        [15, 13, 17, 13, 8, 11, 11, 6, 6], ['mp_refs' => 'Paid MP Refs']),
                    'rows' => $products, 'totals' => $this->totals($products, ['qty', 'earned', 'pending']),
                ],
                [
                    'title' => 'Payout History for Listed Months',
                    'columns' => $this->printColumns([...$scopeColumns, $this->column('paid_on', 'Paid On', 'date'), $this->column('reference', 'Reference', wrap: true),
                        $this->column('source', 'Source'), $this->column('status', 'Record Status'), $this->column('amount', 'Amount', 'money')],
                        [21, 15, 12, 20, 11, 11, 10]),
                    'rows' => $payouts, 'totals' => [],
                ],
            ],
            'dates' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'context' => 'Invoice dates: '.$from->format('d M Y').' to '.$to->format('d M Y'),
        ];
    }

    private function column(string $key, string $label, ?string $format = null, bool $wrap = false): array
    {
        return ['key' => $key, 'label' => $label, 'align' => in_array($format, ['money', 'qty'], true) ? 'right' : 'left', 'format' => $format, 'wrap' => $wrap];
    }

    private function printColumns(array $columns, array $widths, array $labels = []): array
    {
        return array_map(fn (array $column, int $width) => $column + [
            'pdf_width' => $width, 'pdf_label' => $labels[$column['key']] ?? $column['label'],
        ], $columns, $widths);
    }

    private function totals(array $rows, array $keys): array
    {
        return array_combine($keys, array_map(fn ($key) => round(array_sum(array_column($rows, $key)), 2), $keys));
    }
}
