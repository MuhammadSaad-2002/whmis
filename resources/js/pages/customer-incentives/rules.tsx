import { MasterRegister, MasterStatus, useMasterFilters } from '@/components/master-register';
import type { PaginatedData } from '@/components/paginator';
import { SearchableSelect } from '@/components/searchable-select';
import { Button } from '@/components/ui/button';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { shortDate } from '@/lib/format';
import { Head, Link, useForm } from '@inertiajs/react';
import { History, ListChecks, Pencil, Plus } from 'lucide-react';
import { useEffect, useState } from 'react';
import { CustomerPicker } from './customer-picker';
import { Errors, FormDialog, monthLabel, options, rateLabel, type Option, type Rate, type RateMode } from './shared';

type Rule = Rate & { id: number; name: string | null; customer_id: number; customer: string; archived: string | null;
    product_id: number | null; product: string | null; recorded_by: string | null; created_at: string; current?: Rate | null };
type Props = { rules: PaginatedData<Rule>; filters: { search?: string; customer?: string }; customers: Option[]; products: Option[];
    canConfigure: boolean; currentMonth: string };

const rulesUrl = '/customer-incentives/rules';
const ruleName = (rule: Rule) => rule.name || (rule.product ? `${rule.product} incentive` : 'All-products incentive');
const nextMonth = (month: string) => {
    const date = new Date(`${month.slice(0, 7)}-01T00:00:00Z`);
    date.setUTCMonth(date.getUTCMonth() + 1);
    return date.toISOString().slice(0, 7);
};

export default function CustomerMonthlyRules({ rules, filters, customers, products, canConfigure, currentMonth }: Props) {
    const state = useMasterFilters(rulesUrl, filters);
    const [edit, setEdit] = useState<'new' | Rule | null>(null);
    const [history, setHistory] = useState<Rule | null>(null);

    return <AppLayout>
        <Head title="Monthly Incentive Rules" />
        <MasterRegister title="Monthly Incentive Rules" description="Set reusable customer and product rules. They apply automatically to monthly sales."
            label="rule" page={rules} state={state} placeholder="Search rules, customers, or products"
            actions={<div className="register-hero-actions">
                <Link href={route('customer-incentives.index', { customer: filters.customer, month: currentMonth })} className="hbtn"><ListChecks className="i" /> View Activity</Link>
                {canConfigure && <button type="button" className="hbtn pri" onClick={() => setEdit('new')}><Plus className="i" /> New Rule</button>}
            </div>}
            filters={<div className="w-full sm:w-64"><Label htmlFor="rules-filter-customer" className="sr-only">Filter by customer</Label>
                <SearchableSelect id="rules-filter-customer" value={filters.customer ?? ''} onValueChange={value => state.change({ customer: value || undefined })}
                    options={[{ value: '', label: 'All customers' }, ...options(customers)]} searchPlaceholder="Search customers…" touch className="h-[42px]" /></div>}
        >
            {dense => <table className={`incentive-table${dense ? ' dense' : ''}`}>
                <thead><tr><th>Rule</th><th>Customer</th><th>Product scope</th><th>Current rate</th><th>Latest version</th><th className="r">Actions</th></tr></thead>
                <tbody>
                    {!rules.data.length && <tr><td colSpan={6} className="empty">No monthly incentive rules match these filters.</td></tr>}
                    {rules.data.map(rule => {
                        const scheduled = rule.effective_month.slice(0, 7) > currentMonth;
                        const current = scheduled ? rule.current : rule;
                        return <tr key={rule.id}>
                            <td className="entity-name"><strong>{ruleName(rule)}</strong></td>
                            <td>{rule.customer}{rule.archived && <small className="row-secondary">Archived</small>}</td><td>{rule.product ?? 'All products'}</td>
                            <td>{current ? rateLabel(current) : 'Not started'}</td>
                            <td>{monthLabel(rule.effective_month)} {scheduled && <MasterStatus status="Scheduled" tone="attention" />}
                                {scheduled && <small className="row-secondary">{rateLabel(rule)}</small>}</td>
                            <td className="r"><div className="flex justify-end gap-1">
                                <Button variant="ghost" size="sm" onClick={() => setHistory(rule)}><History /> History</Button>
                                {canConfigure && !rule.archived && <Button variant="ghost" size="sm" onClick={() => setEdit(rule)}><Pencil /> New version</Button>}
                            </div></td>
                        </tr>;
                    })}
                </tbody>
            </table>}
        </MasterRegister>
        {edit && <RuleDialog rule={edit === 'new' ? null : edit} selectedCustomer={filters.customer} customers={customers} products={products} currentMonth={currentMonth} close={() => setEdit(null)} />}
        {history && <HistoryDialog rule={history} close={() => setHistory(null)} />}
    </AppLayout>;
}

function RuleDialog({ rule, selectedCustomer, customers, products, currentMonth, close }: {
    rule: Rule | null; selectedCustomer?: string; customers: Option[]; products: Option[]; currentMonth: string; close: () => void;
}) {
    const [container, setContainer] = useState<HTMLDivElement | null>(null);
    const minimum = rule ? [nextMonth(rule.effective_month), currentMonth].sort()[1] : '2000-01';
    const activeCustomers = customers.filter(c => c.status === 'active' && !c.deleted_at);
    const form = useForm({ name: rule ? ruleName(rule) : '', month: rule ? minimum : currentMonth,
        product_id: rule?.product_id ? String(rule.product_id) : '', mode: rule?.mode ?? 'fixed' as RateMode,
        rate: rule?.rate ? String(rule.rate / 100) : '', version_id: rule?.id ?? null,
        all_customers: false as boolean, customer_ids: !rule && activeCustomers.some(c => String(c.id) === selectedCustomer) ? [Number(selectedCustomer)] : [] as number[] });
    return <FormDialog title={rule ? 'New monthly rule version' : 'New monthly incentive rule'}
        description={rule ? 'The new version starts in the selected month. Earlier months keep their original rate.' : 'Set the same rate for the selected customers. A product-specific rule takes priority over an all-products rule.'}
        close={close} contentRef={setContainer} label={rule ? 'Save version' : 'Create rule'} busy={form.processing} submit={event => {
            event.preventDefault();
            if (!rule && !form.data.all_customers && !form.data.customer_ids.length) { form.setError('customer_ids', 'Select one or more customers.'); return; }
            form.post(rule ? route('customer-incentives.rates', rule.customer_id) : route('customer-incentives.rules.store'), { preserveScroll: true, onSuccess: close });
        }}>
        <div><Label htmlFor="rule-name">Rule name</Label><Input id="rule-name" value={form.data.name} required maxLength={120}
            onChange={e => form.setData('name', e.target.value)} placeholder="e.g. Monthly incentive – Product A" /></div>
        <div><Label htmlFor={rule ? undefined : 'rule-customer'}>{rule ? 'Customer' : 'Customers'}</Label>{rule ? <p className="text-sm">{rule.customer}</p> :
            <CustomerPicker customers={activeCustomers} container={container} all={form.data.all_customers} selected={form.data.customer_ids}
                invalid={!!form.errors.customer_ids} onChange={selection => { form.setData(data => ({ ...data, ...selection })); form.clearErrors('customer_ids'); }} />}</div>
        <div><Label htmlFor="rule-product">Product</Label>{rule ? <p className="text-sm">{rule.product ?? 'All products'}</p> :
            <SearchableSelect id="rule-product" value={form.data.product_id} options={[{ value: '', label: 'All products' }, ...options(products)]}
                searchPlaceholder="Search products…" onValueChange={value => form.setData('product_id', value)} portalContainer={container} touch />}</div>
        <div><Label htmlFor="rule-mode">Calculation</Label><select id="rule-mode" value={form.data.mode} onChange={e => form.setData('mode', e.target.value as RateMode)}>
            <option value="fixed">Fixed amount per billed unit</option><option value="percent">Percentage of final amount charged</option><option value="off">No incentive</option>
        </select></div>
        {form.data.mode !== 'off' && <div><Label htmlFor="rule-rate">{form.data.mode === 'fixed' ? 'Amount per billed unit (Rs)' : 'Percentage'}</Label>
            <Input id="rule-rate" type="number" min="0.01" max={form.data.mode === 'percent' ? 100 : 100000000} step="0.01" value={form.data.rate}
                required onChange={e => form.setData('rate', e.target.value)} /></div>}
        <div><Label htmlFor="rule-month">Effective month</Label><Input id="rule-month" type="month" min={minimum} value={form.data.month} required
            onChange={e => form.setData('month', e.target.value)} /></div>
        <Errors errors={form.errors} />
    </FormDialog>;
}

function HistoryDialog({ rule, close }: { rule: Rule; close: () => void }) {
    const [history, setHistory] = useState<Rule[] | null>(null);
    const [error, setError] = useState(false);
    useEffect(() => {
        const controller = new AbortController();
        fetch(route('customer-incentives.rules.history', rule.id), { signal: controller.signal, headers: { Accept: 'application/json' } })
            .then(response => { if (!response.ok) throw new Error(); return response.json(); })
            .then(data => setHistory(data)).catch(() => { if (!controller.signal.aborted) setError(true); });
        return () => controller.abort();
    }, [rule.id]);
    return <Dialog open onOpenChange={open => { if (!open) close(); }}>
        <DialogContent appearance="form">
            <DialogHeader><DialogTitle>Rule version history</DialogTitle><DialogDescription>{rule.customer} · {rule.product ?? 'All products'}</DialogDescription></DialogHeader>
            <DialogBody>
                {error ? <p role="alert">Could not load rule history.</p> : !history ? <p role="status">Loading rule history…</p> :
                    <ul className="divide-y">{history.map((version, index) => <li className="flex flex-wrap justify-between gap-2 py-3" key={version.id}>
                        <div><p className="font-semibold">{ruleName(version)}</p><p className="text-sm text-muted-foreground">Effective {monthLabel(version.effective_month)}{index === 0 && ' · Latest version'}</p>
                            <p className="text-sm text-muted-foreground">Saved {shortDate(version.created_at)} · {version.recorded_by ?? 'Unknown user'}</p></div>
                        <strong>{rateLabel(version)}</strong>
                    </li>)}</ul>}
            </DialogBody>
        </DialogContent>
    </Dialog>;
}
