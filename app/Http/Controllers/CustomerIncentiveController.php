<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Product;
use App\Services\CustomerMonthlyIncentives;
use App\Services\TreasuryService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class CustomerIncentiveController extends Controller
{
    public function __construct(private readonly CustomerMonthlyIncentives $incentives) {}

    public function index(Request $request, TreasuryService $treasury)
    {
        $filters = $request->validate([
            'customer' => ['nullable', 'integer', 'min:1'], 'month' => ['nullable', 'date_format:Y-m'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $today = Carbon::today('Asia/Karachi');
        $month = $filters['month'] ?? $today->copy()->subMonthNoOverflow()->format('Y-m');
        $this->checkMonth($month);
        $start = Carbon::parse($month.'-01', 'Asia/Karachi');
        $from = isset($filters['from']) ? Carbon::parse($filters['from'], 'Asia/Karachi') : $start;
        $to = isset($filters['to']) ? Carbon::parse($filters['to'], 'Asia/Karachi') : min($start->copy()->endOfMonth()->startOfDay(), $today);
        if ($from->lt(Carbon::parse('2000-01-01', 'Asia/Karachi')) || $from->gt($to) || $to->gt($today) || $to->gt($from->copy()->addYearsNoOverflow(2))) {
            throw ValidationException::withMessages(['from' => 'Choose a date range of up to two years, ending no later than today.']);
        }
        $customer = isset($filters['customer']) ? Customer::withTrashed()->findOrFail($filters['customer']) : null;
        $user = $request->user();
        $canPayout = $user->can('pay-customer-incentives');
        $live = $canPayout && $treasury->live();

        return Inertia::render('customer-incentives/index', [
            'customers' => fn () => Customer::withTrashed()->orderBy('name')->get(['id', 'name']),
            'selection' => ['customer' => $customer?->id, 'name' => $customer?->name, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'archived' => $customer?->trashed() ?? false],
            'activity' => fn () => $this->incentives->activity($customer, $from, $to),
            'canPayout' => $canPayout,
            'treasuryLive' => $live,
            'accounts' => fn () => $live ? $treasury->options($user) : [],
        ]);
    }

    public function rules(Request $request)
    {
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:120'], 'customer' => ['nullable', 'integer', 'min:1']]);
        $today = now('Asia/Karachi')->format('Y-m-01');
        $latest = $this->ruleQuery()->whereNotExists(fn ($query) => $query->selectRaw('1')->from(CustomerMonthlyIncentives::RATES.' as newer')
            ->whereColumn('newer.customer_id', 'rate.customer_id')
            ->whereRaw('(newer.product_id = rate.product_id OR (newer.product_id IS NULL AND rate.product_id IS NULL))')
            ->whereRaw('(newer.effective_month > rate.effective_month OR (newer.effective_month = rate.effective_month AND newer.id > rate.id))'))
            ->when($filters['customer'] ?? null, fn ($query, $id) => $query->where('rate.customer_id', $id))
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->where(fn ($q) => $q->whereLike('rate.name', "%{$search}%")
                ->orWhereLike('customer.name', "%{$search}%")->orWhereLike('product.name', "%{$search}%")))
            ->addSelect(['current_id' => DB::table(CustomerMonthlyIncentives::RATES.' as live')->select('live.id')
                ->whereColumn('live.customer_id', 'rate.customer_id')
                ->whereRaw('(live.product_id = rate.product_id OR (live.product_id IS NULL AND rate.product_id IS NULL))')
                ->where('live.effective_month', '<=', $today)->orderByDesc('live.effective_month')->orderByDesc('live.id')->limit(1)])
            ->orderBy('customer.name')->orderBy('product.name')->orderBy('rate.id')->paginate(20)->withQueryString();
        $currentIds = $latest->getCollection()->filter(fn ($rate) => $rate->effective_month > $today)->pluck('current_id')->filter()->unique()->all();
        $current = DB::table(CustomerMonthlyIncentives::RATES)->whereIntegerInRaw('id', $currentIds)->get(['id', 'mode', 'rate', 'effective_month'])->keyBy('id');
        $latest->getCollection()->each(fn ($rate) => $rate->current = $current->get($rate->current_id));
        if (isset($filters['customer'])) $filters['customer'] = (string) $filters['customer'];

        return Inertia::render('customer-incentives/rules', [
            'rules' => $latest, 'filters' => $filters,
            'customers' => fn () => Customer::withTrashed()->orderBy('name')->get(['id', 'name', 'status', 'deleted_at']),
            'products' => fn () => Product::orderBy('name')->get(['id', 'name']),
            'canConfigure' => $request->user()->can('configure-customer-incentives'),
            'currentMonth' => substr($today, 0, 7),
        ]);
    }

    public function rateHistory(int $rule)
    {
        $scope = DB::table(CustomerMonthlyIncentives::RATES)->find($rule);
        abort_unless($scope, 404);

        return response()->json($this->ruleQuery()->where('rate.customer_id', $scope->customer_id)->where('rate.product_id', $scope->product_id)
            ->orderByDesc('rate.effective_month')->orderByDesc('rate.id')->get());
    }

    private function ruleQuery()
    {
        return DB::table(CustomerMonthlyIncentives::RATES.' as rate')
            ->join('customers as customer', 'customer.id', '=', 'rate.customer_id')
            ->leftJoin('products as product', 'product.id', '=', 'rate.product_id')
            ->leftJoin('users as maker', 'maker.id', '=', 'rate.created_by')
            ->select('rate.id', 'rate.name', 'rate.customer_id', 'rate.product_id', 'rate.effective_month', 'rate.mode', 'rate.rate', 'rate.created_at',
                'customer.name as customer', 'customer.deleted_at as archived', 'product.name as product', 'maker.name as recorded_by');
    }

    public function rate(Request $request, int $customer)
    {
        $record = Customer::findOrFail($customer);
        $data = $this->rateData($request, ['version_id' => ['nullable', 'integer', 'min:1']]);
        $this->incentives->saveRate($record, $request->user(), $data);

        return back()->with('success', empty($data['version_id']) ? 'Monthly incentive rule created.' : 'New monthly rule version saved.');
    }

    public function createRates(Request $request)
    {
        $data = $this->rateData($request, [
            'all_customers' => ['required', 'boolean'],
            'customer_ids' => ['array', 'list', 'max:10000'],
            'customer_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $result = $this->incentives->createRates($request->user(), $data);
        $message = $result['created'].' customer rule(s) created.';
        if ($result['skipped']) $message .= ' '.$result['skipped'].' existing rule(s) left unchanged.';

        return back()->with('success', $message);
    }

    private function rateData(Request $request, array $extra): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'month' => ['required', 'date_format:Y-m'],
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'mode' => ['required', 'in:fixed,percent,off'],
            'rate' => ['exclude_if:mode,off', 'required', 'numeric', 'decimal:0,2', 'min:0.01',
                $request->input('mode') === 'percent' ? 'max:100' : 'max:100000000'],
        ] + $extra);
        $this->checkMonth($data['month'], allowFuture: true);

        return $data;
    }

    public function payout(Request $request, int $customer)
    {
        return $this->savePayout($request, $customer, false);
    }

    public function historical(Request $request, int $customer)
    {
        return $this->savePayout($request, $customer, true);
    }

    private function savePayout(Request $request, int $customer, bool $historical)
    {
        $record = Customer::withTrashed()->findOrFail($customer);
        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999999'],
            'reference' => ['required', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
            'request_key' => ['required', 'uuid'],
            'paid_on' => $historical ? ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Karachi')->toDateString()] : ['prohibited'],
            'account_id' => $historical ? ['prohibited'] : ['required', 'integer', 'min:1'],
        ]);
        $this->checkMonth($data['month']);
        $this->incentives->recordPayout($record, $request->user(), $data, $historical);

        return back()->with('success', $historical ? 'Historical payout recorded without moving cash.' : 'Customer incentive payout posted.');
    }

    public function reverse(Request $request, int $customer, int $payout)
    {
        $record = Customer::withTrashed()->findOrFail($customer);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->incentives->reverse($record, $request->user(), $payout, $data['reason']);

        return back()->with('success', 'Incentive payout reversed.');
    }

    public function pdf(Request $request, int $customer)
    {
        $record = Customer::withTrashed()->findOrFail($customer);
        $month = $request->validate(['month' => ['required', 'date_format:Y-m']])['month'];
        $this->checkMonth($month);
        $period = $this->incentives->period($record, $month);
        abort_unless($period['closed'] && $period['payable'] > 0, 404);
        $customerName = rtrim(substr(Str::slug($record->name), 0, 100), '-') ?: "customer-{$record->id}";

        return Pdf::loadView('pdf.customer-incentive', ['customer' => $record->name, 'period' => $period])
            ->setPaper('a4', 'portrait')->stream("monthly-incentive-{$customerName}-{$month}.pdf");
    }

    private function checkMonth(string $month, bool $allowFuture = false): void
    {
        $today = now('Asia/Karachi');
        if ($month < '2000-01' || $month > ($allowFuture ? $today->copy()->addYears(5) : $today)->format('Y-m')) {
            throw ValidationException::withMessages(['month' => 'Choose a valid incentive month.']);
        }
    }
}
