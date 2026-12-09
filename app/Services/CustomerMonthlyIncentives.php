<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\SalesInvoice;
use App\Models\SalesReturnItem;
use App\Models\User;
use App\Support\Paisa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerMonthlyIncentives
{
    public const RATES = 'customer_monthly_incentive_rates';
    public const PAYOUTS = 'customer_monthly_incentive_payouts';
    public const TREASURY_KIND = 'customer_incentive_payout';

    public function __construct(
        private readonly CustomerReceiptReport $receipts,
        private readonly TreasuryService $treasury,
    ) {}

    public static function canView(User $user): bool
    {
        return (! $user->hasAnyRole(['Booker', 'Salesman']) || $user->hasAnyRole(['Admin', 'Super Admin']))
            && $user->can('customers.view') && $user->can('ledger.view') && $user->can('dashboard.view_all');
    }

    public function saveRate(Customer $customer, User $actor, array $data): void
    {
        DB::transaction(function () use ($customer, $actor, $data) {
            Customer::whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $month = $data['month'].'-01';
            $product = $data['product_id'] ?? null;
            $previous = DB::table(self::RATES)->where('customer_id', $customer->id)->where('product_id', $product)
                ->orderByDesc('effective_month')->orderByDesc('id')->first();
            if (! empty($data['version_id']) && (int) $previous?->id !== (int) $data['version_id']) {
                $this->fail('This rule has a newer version. Refresh and open the latest version.', 'version_id');
            }
            if ($previous && empty($data['version_id'])) {
                $this->fail('A rule already exists for this customer and product. Open it to add a new version.', 'product_id');
            }
            $current = now('Asia/Karachi')->startOfMonth()->toDateString();
            if ($previous && ($month <= $previous->effective_month || $month < $current)) {
                $this->fail('Choose an open or future month after the latest version.', 'month');
            }
            if ($this->lockedPayouts([$customer->id], $month)->exists()) {
                $this->fail('Choose a month after this customer’s last posted incentive payout.', 'month');
            }
            DB::table(self::RATES)->insert($this->rateRow($customer->id, $actor, $data));
        }, 3);
    }

    /** Bulk setup writes independent rules and never replaces a customer's existing version. */
    public function createRates(User $actor, array $data): array
    {
        return DB::transaction(function () use ($actor, $data) {
            $all = (bool) $data['all_customers'];
            $selected = $data['customer_ids'] ?? [];
            if ((! $all && ! $selected) || ($all && $selected)) {
                $this->fail('Select one or more customers, or choose all active customers.', 'customer_ids');
            }
            $customers = Customer::active()->when(! $all, fn ($query) => $query->whereIntegerInRaw('id', $selected))
                ->orderBy('id')->lockForUpdate()->get(['id', 'name'])->keyBy('id');
            if ($customers->isEmpty() || (! $all && $customers->count() !== count($selected))) {
                $this->fail('Only active customers can be selected. Refresh the list and try again.', 'customer_ids');
            }

            $existing = DB::table(self::RATES)->whereIntegerInRaw('customer_id', $customers->keys()->all())
                ->where('product_id', $data['product_id'] ?? null)->distinct()->pluck('customer_id');
            $newIds = $customers->keys()->diff($existing)->values();
            if ($newIds->isEmpty()) {
                $this->fail('Every selected customer already has a rule for this product scope. Use New version to change an existing rule.', 'customer_ids');
            }
            $protectedCustomer = $this->lockedPayouts($newIds->all(), $data['month'].'-01')->orderBy('customer_id')->value('customer_id');
            if ($protectedCustomer) {
                $this->fail('The selected start month would affect a posted payout for '.$customers->get($protectedCustomer)->name.'. Choose a later month or remove that customer.', 'month');
            }
            foreach ($newIds->chunk(250) as $chunk) {
                DB::table(self::RATES)->insert($chunk->map(fn ($id) => $this->rateRow($id, $actor, $data))->all());
            }

            return ['created' => $newIds->count(), 'skipped' => $existing->count()];
        }, 3);
    }

    private function lockedPayouts(array $ids, string $month)
    {
        return DB::table(self::PAYOUTS)->whereIntegerInRaw('customer_id', $ids)->where('incentive_month', '>=', $month)
            ->where('historical', false)->whereNull('reversed_at');
    }

    private function rateRow(int $customer, User $actor, array $data): array
    {
        return [
            'customer_id' => $customer,
            'product_id' => $data['product_id'] ?? null,
            'name' => $data['name'],
            'effective_month' => $data['month'].'-01',
            'mode' => $data['mode'],
            'rate' => $data['mode'] === 'off' ? 0 : Paisa::from($data['rate']),
            'created_by' => $actor->id,
        ];
    }

    /** Read-only projection. Invoice, inventory, trade ledger and prior payout rows are never rewritten. */
    public function period(Customer $customer, string $month): array
    {
        $today = Carbon::today('Asia/Karachi');
        $start = Carbon::parse($month.'-01', 'Asia/Karachi');
        $end = $start->copy()->endOfMonth();
        $payouts = $this->payouts($customer)->where('incentive_month', $start->toDateString())->get();
        $rows = $this->calculate([$customer->id], $start, $end, $today)[$customer->id][$month] ?? [];

        return $this->totals($rows, $payouts, $end->lt($today)) + [
            'rows' => $rows,
            'payouts' => $payouts->map(fn ($row) => collect((array) $row)->except(['request_key', 'reference_key', 'basis'])->all())->values(),
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
        ];
    }

    /** Filter sales by exact invoice date, without prorating a month's payouts or liability. */
    public function activity(?Customer $customer, Carbon $from, Carbon $to): LengthAwarePaginator
    {
        $customers = $this->activityCustomers($customer?->id, $from, $to)->paginate(20)->withQueryString();
        $detail = $customer !== null;

        return $customers->setCollection($this->projectActivity($customers->getCollection(), $from, $to, $detail, $detail));
    }

    /** Include every matching customer in reports without loading every invoice in one query. */
    public function reportActivity(?int $customer, Carbon $from, Carbon $to): iterable
    {
        foreach ($this->activityCustomers($customer, $from, $to)->lazy(100)->chunk(100) as $batch) {
            yield from $this->projectActivity($batch->collect(), $from, $to, includeProducts: true, includeLines: false);
        }
    }

    private function activityCustomers(?int $customer, Carbon $from, Carbon $to): Builder
    {
        return Customer::withTrashed()->select(['id', 'name'])->orderBy('name')->orderBy('id')
            ->when($customer, fn ($query) => $query->whereKey($customer), fn ($query) => $query
                ->where(fn ($q) => $q->where(fn ($sales) => $sales
                    ->whereIn('customers.id', DB::table(self::RATES)->select('customer_id')->where('effective_month', '<=', $to->toDateString()))
                    ->whereIn('customers.id', SalesInvoice::query()->select('customer_id')->where('status', SalesInvoice::STATUS_POSTED)
                        ->whereBetween('invoice_date', [$from->toDateString(), $to->toDateString()])))
                    ->orWhereIn('customers.id', $this->payoutWindow(DB::table(self::PAYOUTS)->select('customer_id'), $from, $to))));
    }

    private function payoutWindow(QueryBuilder $query, Carbon $from, Carbon $to): QueryBuilder
    {
        return $query->whereBetween('incentive_month', [$from->format('Y-m-01'), $to->format('Y-m-01')]);
    }

    private function projectActivity(Collection $customers, Carbon $from, Carbon $to, bool $includeProducts, bool $includeLines): Collection
    {
        $today = Carbon::today('Asia/Karachi');
        $first = $from->copy()->startOfMonth();
        $last = $to->copy()->endOfMonth();
        $ids = $customers->pluck('id')->all();
        if (! $ids) return collect();

        $matched = $this->calculate($ids, $from, $to, $today, $includeLines);
        $full = $first->isSameDay($from) && ($last->isSameDay($to) || $to->isSameDay($today))
            ? $matched : $this->calculate($ids, $first, $last, $today);
        $payments = $this->payoutWindow(DB::table(self::PAYOUTS.' as payout')->whereIntegerInRaw('payout.customer_id', $ids), $from, $to)
            ->leftJoin('users as maker', 'maker.id', '=', 'payout.created_by')
            ->leftJoin('financial_accounts as account', 'account.id', '=', 'payout.account_id')
            ->select('payout.id', 'payout.customer_id', 'incentive_month', 'paid_on', 'amount_paisa', 'historical', 'payout.reference',
                'notes', 'reversed_at', 'reversal_reason', 'maker.name as recorded_by', 'account.name as account_name')
            ->orderByDesc('paid_on')->orderByDesc('payout.id')->get()
            ->groupBy(['customer_id', fn ($row) => substr($row->incentive_month, 0, 7)]);

        return $customers->map(function (Customer $record) use ($matched, $full, $payments, $today, $includeProducts) {
            $rows = $matched[$record->id] ?? [];
            $payouts = $payments->get($record->id, collect());
            $months = collect(array_unique([...array_keys($rows), ...$payouts->keys()->all()]))->sortDesc();

            return ['id' => $record->id, 'name' => $record->name, 'months' => $months->map(function ($month) use ($rows, $full, $payouts, $record, $today, $includeProducts) {
                $lines = $rows[$month] ?? [];
                $paid = $payouts->get($month, collect());
                $closed = $month < $today->format('Y-m');
                return $this->totals($full[$record->id][$month] ?? [], $paid, $closed) + [
                    'month' => $month, 'range_earned' => array_sum(array_column($lines, 'earned')), 'range_pending' => array_sum(array_column($lines, 'pending')),
                    'rows' => $includeProducts ? $lines : [], 'payouts' => $includeProducts ? $paid->values() : [],
                ];
            })->values()->all()];
        });
    }

    public function ledger(Customer $customer): array
    {
        $payouts = $this->payouts($customer)->whereNull('reversed_at')->get()->groupBy(fn ($row) => substr($row->incentive_month, 0, 7));
        $first = DB::table(self::RATES)->where('customer_id', $customer->id)->min('effective_month');
        $today = Carbon::today('Asia/Karachi');
        $rows = $first && $first <= $today->toDateString()
            ? ($this->calculate([$customer->id], Carbon::parse($first, 'Asia/Karachi'), $today, $today)[$customer->id] ?? [])
            : [];

        return collect(array_unique([...array_keys($rows), ...$payouts->keys()->all()]))->sortDesc()
            ->map(fn (string $month) => ['month' => $month] + collect($this->totals(
                $rows[$month] ?? [], $payouts->get($month, collect()), $month < $today->format('Y-m'),
            ))->only(['due', 'paid', 'pending', 'excess'])->all())
            ->values()->all();
    }

    private function payouts(Customer $customer)
    {
        return DB::table(self::PAYOUTS.' as payout')
            ->leftJoin('users as maker', 'maker.id', '=', 'payout.created_by')
            ->leftJoin('financial_accounts as account', 'account.id', '=', 'payout.account_id')
            ->where('payout.customer_id', $customer->id)
            ->select('payout.*', 'maker.name as recorded_by', 'account.name as account_name')
            ->orderByDesc('payout.paid_on')->orderByDesc('payout.id');
    }

    private function totals(array $rows, Collection $payouts, bool $closed): array
    {
        $earned = array_sum(array_column($rows, 'earned'));
        $pending = array_sum(array_column($rows, 'pending'));
        $payable = $closed ? Paisa::roundToRupee($earned) : 0;
        $paid = (int) $payouts->whereNull('reversed_at')->sum('amount_paisa');

        return [
            'closed' => $closed, 'earned' => $earned, 'payable' => $payable, 'paid' => $paid,
            'pending' => $pending + ($closed ? 0 : $earned),
            'due' => max(0, $payable - $paid),
            'excess' => $closed ? max(0, $paid - $payable) : 0,
        ];
    }

    private function calculate(array $customerIds, Carbon $from, Carbon $to, Carbon $today, bool $detail = false): array
    {
        $rates = DB::table(self::RATES)->whereIntegerInRaw('customer_id', $customerIds)
            ->where('effective_month', '<=', $to->toDateString())
            ->orderByDesc('effective_month')->orderByDesc('id')->get()->groupBy(['customer_id', fn ($rate) => (int) $rate->product_id]);
        if ($rates->isEmpty()) {
            return [];
        }

        $groups = [];
        SalesInvoice::query()->where('status', SalesInvoice::STATUS_POSTED)->whereIntegerInRaw('customer_id', $rates->keys()->all())
            ->whereBetween('invoice_date', [$from->toDateString(), min($to->toDateString(), $today->toDateString())])
            ->withSum(['postedReturns as eligible_return_credit' => fn ($query) => $query->where('return_date', '<=', $today->toDateString())], 'total_amount')
            ->with(['items.product' => fn ($query) => $query->withTrashed()->select('id', 'name')])
            ->chunkById(150, function (Collection $invoices) use ($rates, $today, $detail, &$groups) {
                $ids = $invoices->modelKeys();
                $tender = $this->receipts->byInvoice($ids, $today, allowPostedRounding: true);
                $returns = SalesReturnItem::query()
                    ->join('sales_returns as receipt_return', 'receipt_return.id', '=', 'sales_return_items.sales_return_id')
                    ->whereIntegerInRaw('receipt_return.sales_invoice_id', $ids)->where('receipt_return.status', 'posted')
                    ->where('receipt_return.return_date', '<=', $today->toDateString())
                    ->selectRaw('sales_invoice_item_id, SUM(quantity - bonus_quantity) AS billed_return')
                    ->groupBy('sales_invoice_item_id')->pluck('billed_return', 'sales_invoice_item_id');

                foreach ($invoices as $invoice) {
                    $month = $invoice->invoice_date->format('Y-m');
                    $monthStart = $month.'-01';
                    $netDue = max(0, Paisa::from($invoice->total_amount) - Paisa::from($invoice->eligible_return_credit));
                    $received = Paisa::from($tender[$invoice->id] ?? 0);
                    $settled = $received > 0 && $received >= $netDue;
                    $items = $invoice->items;
                    $subtotal = $items->sum(fn ($line) => max(0, Paisa::from($line->net_amount)));
                    // Allocate document-level discount and GST across all charged
                    // lines before filtering incentives. Final rounding is not a unit price.
                    $charged = max(0, Paisa::from($invoice->total_amount) - Paisa::from($invoice->rounding_amount));
                    $running = $allocated = 0;
                    foreach ($items as $item) {
                        $running += max(0, Paisa::from($item->net_amount));
                        $allocation = $subtotal > 0 ? (int) round($charged * ($running / $subtotal)) : 0;
                        $lineCharge = $allocation - $allocated;
                        $allocated = $allocation;
                        $originalQty = Paisa::from($item->quantity);
                        $qty = max(0, $originalQty - Paisa::from($returns[$item->id] ?? 0));
                        if ($qty === 0 || $lineCharge <= 0) continue;
                        $customerRates = $rates->get($invoice->customer_id);
                        $rate = ($customerRates->get($item->product_id)?->firstWhere('effective_month', '<=', $monthStart))
                            ?? $customerRates->get(0)?->firstWhere('effective_month', '<=', $monthStart);
                        if (! $rate || $rate->mode === 'off') continue;

                        $key = $item->product_id;
                        $groups[$invoice->customer_id][$month][$key] ??= [
                            'product' => $item->product?->name ?? "Product #{$key}", 'mode' => $rate->mode,
                            'rule' => $rate->name, 'effective_month' => $rate->effective_month, 'rate_id' => $rate->id,
                            'rate' => (int) $rate->rate, 'qty' => 0, 'pending_qty' => 0, 'value' => 0, 'pending_value' => 0,
                            'refs' => [], 'missing_refs' => [], 'invoice_ids' => [],
                        ];
                        $group = &$groups[$invoice->customer_id][$month][$key];
                        $value = (int) round($lineCharge * ($qty / $originalQty));
                        if ($detail) {
                            $beforeQty = $settled ? $group['qty'] : $group['pending_qty'];
                            $beforeValue = $settled ? $group['value'] : $group['pending_value'];
                            $group['lines'][] = [
                                'id' => $item->id, 'invoice' => $invoice->invoice_number, 'invoice_id' => $invoice->id,
                                'date' => $invoice->invoice_date->toDateString(), 'mp_ref' => $invoice->mp_inv_ref,
                                'billed' => $originalQty, 'returned' => $originalQty - $qty, 'qty' => $qty, 'value' => $value,
                                'settled' => $settled, 'invoice_due' => $netDue, 'received' => $received,
                                'incentive' => $this->award($group, $beforeQty + $qty, $beforeValue + $value) - $this->award($group, $beforeQty, $beforeValue),
                            ];
                        }
                        if ($settled) {
                            $group['qty'] += $qty;
                            $group['value'] += $value;
                            $group['invoice_ids'][$invoice->id] = $invoice->invoice_number;
                            $ref = trim((string) $invoice->mp_inv_ref);
                            if ($ref !== '') $group['refs'][$ref] = $ref;
                            else $group['missing_refs'][$invoice->id] = $invoice->invoice_number;
                        } else {
                            $group['pending_qty'] += $qty;
                            $group['pending_value'] += $value;
                        }
                        unset($group);
                    }
                }
            }, 'sales_invoices.id', 'id');

        return array_map(fn (array $months) => array_map(fn (array $products) => collect($products)->map(function (array $row, int $product): array {
            return $row + [
                'product_id' => $product,
                'mp_refs' => array_values($row['refs']),
                'missing_mp_refs' => count($row['missing_refs']),
                'earned' => $this->award($row, $row['qty'], $row['value']),
                'pending' => $this->award($row, $row['pending_qty'], $row['pending_value']),
            ];
        })->sortBy('product', SORT_NATURAL | SORT_FLAG_CASE)->values()->all(), $months), $groups);
    }

    private function award(array $rule, int $qty, int $charge): int
    {
        return (int) round($rule['rate'] * ($rule['mode'] === 'fixed' ? $qty / 100 : $charge / 10000));
    }

    public function recordPayout(Customer $customer, User $actor, array $data, bool $historical): void
    {
        DB::transaction(function () use ($customer, $actor, $data, $historical) {
            Customer::withTrashed()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $monthStart = $data['month'].'-01';
            $account = null;
            if (! $historical) {
                // Lock before reading the balances or opening a consistent read snapshot.
                SalesInvoice::where('customer_id', $customer->id)
                    ->whereBetween('invoice_date', [$monthStart, Carbon::parse($monthStart)->endOfMonth()->toDateString()])
                    ->orderBy('id')->lockForUpdate()->pluck('id');
                $account = $this->treasury->account((int) $data['account_id'], $actor);
            }
            $existing = DB::table(self::PAYOUTS)->where('request_key', $data['request_key'])->first();
            $reference = trim($data['reference']);
            $amount = Paisa::from($data['amount']);
            $date = $historical ? $data['paid_on'] : now('Asia/Karachi')->toDateString();
            if ($existing) {
                if ($existing->customer_id == $customer->id && $existing->created_by == $actor->id
                    && $existing->incentive_month === $monthStart && $existing->reference === $reference
                    && (int) $existing->amount_paisa === $amount && (bool) $existing->historical === $historical
                    && $existing->paid_on === $date && $existing->account_id == ($data['account_id'] ?? null)) {
                    return;
                }
                $this->fail('This payout request was already used. Reopen the form.');
            }

            $refKey = hash('sha256', $customer->id.'|'.mb_strtolower($reference));
            if (DB::table(self::PAYOUTS)->where('reference_key', $refKey)->exists()) {
                $this->fail('A payout with this reference already exists for this customer.', 'reference');
            }
            if ($date < $monthStart) $this->fail('The payment date cannot precede the incentive month.', 'paid_on');
            $basis = null;
            if (! $historical) {
                $this->treasury->assertDate($date);
                $basis = $this->period($customer, $data['month']);
                if ($amount > $basis['due']) $this->fail('The amount exceeds the current incentive payable.', 'amount');
                if ($amount % 100 !== 0 && $amount !== $basis['due']) $this->fail('Enter whole rupees or exactly the remaining balance.', 'amount');
            }

            $payout = DB::table(self::PAYOUTS)->insertGetId([
                'customer_id' => $customer->id, 'incentive_month' => $monthStart, 'paid_on' => $date,
                'amount_paisa' => $amount, 'historical' => $historical, 'account_id' => $account?->id,
                'reference' => $reference, 'notes' => $data['notes'] ?? null, 'request_key' => $data['request_key'],
                'reference_key' => $refKey, 'created_by' => $actor->id,
                'basis' => $basis === null ? null : json_encode(collect($basis)->except('payouts')->all(), JSON_THROW_ON_ERROR),
            ]);
            if ($account) $this->treasury->entry($account, self::TREASURY_KIND, 'customer_incentive', $payout, -$amount, $date, $actor, $reference);
        }, 3);
    }

    public function reverse(Customer $customer, User $actor, int $id, string $reason): void
    {
        DB::transaction(function () use ($customer, $actor, $id, $reason) {
            Customer::withTrashed()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $payout = DB::table(self::PAYOUTS)->where('customer_id', $customer->id)->where('id', $id)->lockForUpdate()->first();
            abort_unless($payout, 404);
            if ($payout->reversed_at) return;
            if (! $payout->historical) {
                $account = $this->treasury->account($payout->account_id, $actor);
                $entry = DB::table('treasury_entries')->where('source_type', 'customer_incentive')->where('source_id', $id)
                    ->where('kind', self::TREASURY_KIND)->first();
                if (! $entry) $this->fail('The original cash or bank entry is missing. No reversal was made.');
                $this->treasury->entry($account, 'customer_incentive_reversal', 'customer_incentive', $id, (int) $payout->amount_paisa,
                    now('Asia/Karachi')->toDateString(), $actor, $payout->reference, $entry->id);
            }
            DB::table(self::PAYOUTS)->where('id', $id)->update([
                'reversed_at' => now(), 'reversed_by' => $actor->id, 'reversal_reason' => $reason,
            ]);
        }, 3);
    }

    private function fail(string $message, string $field = 'payout'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
