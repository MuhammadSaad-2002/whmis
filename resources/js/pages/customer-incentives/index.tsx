import { MasterStatus, RegisterLayout, RegisterList } from '@/components/master-register';
import { Paginator, type PaginatedData } from '@/components/paginator';
import { SearchableSelect } from '@/components/searchable-select';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermissions } from '@/hooks/use-permissions';
import AppLayout from '@/layouts/app-layout';
import { amount, pakistanDate, qty, shortDate, totalPaisaMoney } from '@/lib/format';
import { Head, Link, useForm } from '@inertiajs/react';
import { Banknote, BarChart3, FileDown, History, ListChecks, Undo2 } from 'lucide-react';
import { useState } from 'react';
import { PayoutDialog, ReverseDialog, type Payout } from './payouts';
import { Errors, monthLabel, options, pkMoney, rateLabel, type Option, type Rate } from './shared';

type Line = { id: number; invoice: string; invoice_id: number; date: string; mp_ref: string | null; billed: number; returned: number; qty: number;
    value: number; incentive: number; settled: boolean; invoice_due: number; received: number };
type ProductRow = Rate & { product_id: number; product: string; rule: string | null; qty: number; pending_qty: number; earned: number;
    pending: number; value: number; mp_refs: string[]; missing_mp_refs: number; lines: Line[] };
type Month = { month: string; closed: boolean; payable: number; paid: number; due: number; excess: number; range_earned: number;
    range_pending: number; rows: ProductRow[]; payouts: Payout[] };
type CustomerActivity = { id: number; name: string; months: Month[] };
type Selection = { customer: number | null; name: string | null; from: string; to: string; archived: boolean };
type PayoutAction = { type: 'live' | 'history'; month: string; due: number } | { type: 'reverse'; payout: Payout };
interface Props {
    customers: Option[];
    selection: Selection;
    activity: PaginatedData<CustomerActivity>;
    accounts: Option[];
    treasuryLive: boolean;
    canPayout: boolean;
}

export default function CustomerIncentives({ customers, selection, activity, accounts, treasuryLive, canPayout }: Props) {
    const [dialog, setDialog] = useState<PayoutAction | null>(null);
    const { can, canViewSupplierDetails } = usePermissions();
    const customer = selection.customer;
    const rows = activity.data.flatMap(record => record.months.map(month => ({ record, month })));
    const activityUrl = (id: number) => route('customer-incentives.index', { customer: id, from: selection.from, to: selection.to });
    const canPost = canPayout && treasuryLive && accounts.length > 0;

    return <AppLayout>
        <Head title="Customer Incentives" />
        <RegisterLayout title="Customer Incentives" description="Review monthly incentives automatically calculated from customer sales." actions={
            <div className="register-hero-actions">
                <Link className="hbtn" href={route('customer-incentives.rules', { customer: customer ?? undefined })}><ListChecks className="i" /> Monthly Rules</Link>
                {can('reports.view') && canViewSupplierDetails && <Link className="hbtn" href={route('reports.show', {
                    key: 'monthly-customer-incentives', from: selection.from, to: selection.to, customer_id: customer ?? undefined,
                })}><BarChart3 className="i" /> View Report</Link>}
                {customer && canPayout && <button type="button" className="hbtn" onClick={() => setDialog({ type: 'history', month: selection.to.slice(0, 7), due: 0 })}>
                    <History className="i" /> Record historical payout
                </button>}
            </div>
        }>
            <div className="mt-3 space-y-3">
                <RangeFilters key={`${customer}:${selection.from}:${selection.to}`} selection={selection} customers={customers} />
                <RegisterList title="Monthly activity" controls={<div>
                    <h2 className="font-semibold">{selection.name ?? 'All customers'} · Monthly activity</h2>
                    <p className="muted">Earned and waiting reflect invoice dates in the filter. Paid and payable reflect the whole incentive month.</p>
                </div>}>
                    {dense => <table className={dense ? 'dense' : undefined}>
                        <thead><tr>{!customer && <th>Customer</th>}<th>Incentive month</th><th className="r">Earned in range</th><th className="r">Waiting in range</th>
                            <th className="r">Paid for month</th><th className="r">Payable for month</th><th>Details</th></tr></thead>
                        <tbody>
                            {!rows.length && <tr><td className="empty" colSpan={customer ? 6 : 7}>No matching invoice activity or payout records in this range.</td></tr>}
                            {rows.map(({ record, month }) => <tr key={`${record.id}:${month.month}`}>
                                {!customer && <td className="entity-name"><strong>{record.name}</strong></td>}
                                <td>{monthLabel(month.month)}{!month.closed && <small className="row-secondary">Open month</small>}</td>
                                <td className="r num">{totalPaisaMoney(month.range_earned)}</td><td className="r num">{totalPaisaMoney(month.range_pending)}</td>
                                <td className="r num">{totalPaisaMoney(month.paid)}</td><td className="r num font-semibold">{totalPaisaMoney(month.due)}</td>
                                <td>{customer ? <a href={`#month-${month.month}`} className="inv">View calculation</a> : <Link href={activityUrl(record.id)} className="inv">View customer</Link>}</td>
                            </tr>)}
                        </tbody>
                    </table>}
                </RegisterList>
                {!customer && activity.last_page > 1 && <Paginator meta={activity} />}
                {customer && rows.map(({ month }) => <section id={`month-${month.month}`} key={month.month} className="scroll-mt-4 space-y-2">
                    <div className="card flex flex-wrap items-center justify-between gap-2">
                        <div><h2 className="font-semibold">{monthLabel(month.month)}</h2><p className="muted">{month.closed ? 'Closed month' : 'Payable after month-end'}</p></div>
                        <div className="flex flex-wrap gap-2">
                            {month.payable > 0 && <Button asChild variant="outline" size="sm"><a target="_blank" rel="noreferrer"
                                href={route('customer-incentives.pdf', { customer, month: month.month })}><FileDown /> Monthly PDF</a></Button>}
                            {canPost && month.due > 0 && <Button size="sm" onClick={() => setDialog({ type: 'live', month: month.month, due: month.due })}><Banknote /> Post payout</Button>}
                        </div>
                    </div>
                    {month.excess > 0 && <p className="card" role="status">Payouts exceed the current monthly calculation by <strong>{pkMoney(month.excess)}</strong>. Review the month before making another payout.</p>}
                    {canPayout && !canPost && month.due > 0 && <p className="card">An available Cash &amp; Bank account is required to post a new payout. Historical payouts can still be recorded.</p>}
                    <RegisterList title={`${monthLabel(month.month)} products`} controls={<div>
                        <h3 className="font-semibold">Calculation by product</h3>
                        <p className="muted">Expand a product for billed units, returns, payment status, and invoice references. Bonus units are excluded.</p>
                    </div>}>
                        {dense => <table className={dense ? 'dense' : undefined}>
                            <thead><tr><th>Product / invoice lines</th><th>Applied rule</th><th className="r">Paid qty</th><th className="r">Unpaid qty</th>
                                <th className="r">Paid net charges</th><th className="r">Earned</th><th className="r">Unpaid estimate</th></tr></thead>
                            <tbody>
                                {!month.rows.length && <tr><td colSpan={7} className="empty">No qualifying product lines in this date range.</td></tr>}
                                {month.rows.map(row => <ProductDetail key={row.product_id} row={row} canViewInvoice={can('sales.view') && canViewSupplierDetails} />)}
                            </tbody>
                        </table>}
                    </RegisterList>
                    {month.payouts.length > 0 && <RegisterList title={`${monthLabel(month.month)} payouts`} controls={<h3 className="font-semibold">Monthly payout history</h3>}>
                        {dense => <table className={dense ? 'dense' : undefined}>
                            <thead><tr><th>Paid on</th><th>Source</th><th>Reference</th><th>Recorded by</th><th className="r">Amount</th>{canPayout && <th className="r">Action</th>}</tr></thead>
                            <tbody>{month.payouts.map(payout => <tr key={payout.id}>
                                <td>{shortDate(payout.paid_on)}</td><td><MasterStatus status={payout.reversed_at ? 'Reversed' : payout.historical ? 'Historical' : 'Posted'}
                                    tone={payout.reversed_at ? 'attention' : payout.historical ? 'neutral' : 'positive'} />
                                    {payout.account_name && <small className="row-secondary">{payout.account_name}</small>}</td>
                                <td className="wrap-cell max-w-64">{payout.reference}{(payout.reversal_reason || payout.notes) && <small className="row-secondary">{payout.reversal_reason || payout.notes}</small>}</td>
                                <td>{payout.recorded_by ?? '—'}</td><td className="r num">{pkMoney(payout.amount_paisa)}</td>
                                {canPayout && <td className="r">{!payout.reversed_at && <Button variant="ghost" size="sm" onClick={() => setDialog({ type: 'reverse', payout })}><Undo2 /> Reverse</Button>}</td>}
                            </tr>)}</tbody>
                        </table>}
                    </RegisterList>}
                </section>)}
            </div>
        </RegisterLayout>
        {customer && dialog && (dialog.type === 'reverse'
            ? <ReverseDialog customer={customer} payout={dialog.payout} close={() => setDialog(null)} />
            : <PayoutDialog customer={customer} month={dialog.month} due={dialog.due} historical={dialog.type === 'history'} accounts={accounts} close={() => setDialog(null)} />)}
    </AppLayout>;
}

function RangeFilters({ selection, customers }: { selection: Selection; customers: Option[] }) {
    const form = useForm({ customer: selection.customer ? String(selection.customer) : '', from: selection.from, to: selection.to });
    return <form className="card" aria-label="Filter customer activity" onSubmit={event => {
        event.preventDefault();
        form.get(route('customer-incentives.index'), { preserveScroll: true });
    }}>
        <div className="flex flex-wrap items-end gap-3">
            <div className="w-full max-w-sm sm:min-w-64">
                <Label htmlFor="activity-customer" className="mb-1 block">Customer</Label>
                <SearchableSelect id="activity-customer" value={form.data.customer} onValueChange={value => form.setData('customer', value)}
                    options={[{ value: '', label: 'All customers' }, ...options(customers)]} searchPlaceholder="Search customers…" touch className="min-h-11" />
            </div>
            <div><Label htmlFor="activity-from" className="mb-1 block">From invoice date</Label><Input id="activity-from" type="date" required className="min-h-11"
                value={form.data.from} max={form.data.to || pakistanDate()} onChange={e => form.setData('from', e.target.value)} /></div>
            <div><Label htmlFor="activity-to" className="mb-1 block">To invoice date</Label><Input id="activity-to" type="date" required className="min-h-11"
                value={form.data.to} min={form.data.from} max={pakistanDate()} onChange={e => form.setData('to', e.target.value)} /></div>
            <Button type="submit" className="min-h-11" disabled={form.processing}>Apply filters</Button>
            {selection.customer && !selection.archived && <Link className="register-filter-action" href={route('ledger.customer', selection.customer)}>Customer ledger</Link>}
        </div>
        <Errors errors={form.errors} />
    </form>;
}

function ProductDetail({ row, canViewInvoice }: { row: ProductRow; canViewInvoice: boolean }) {
    const [expanded, setExpanded] = useState(false);
    return <>
        <tr>
            <td><button type="button" className="inv text-left font-semibold" aria-expanded={expanded} onClick={() => setExpanded(!expanded)}>{expanded ? '▾' : '▸'} {row.product}</button></td>
            <td>{row.rule || 'Monthly incentive'}<small className="row-secondary">{rateLabel(row)} · from {monthLabel(row.effective_month)}</small></td>
            <td className="r num">{qty(row.qty / 100)}</td><td className="r num">{qty(row.pending_qty / 100)}</td>
            <td className="r num">{pkMoney(row.value)}{row.mode === 'percent' && row.qty > 0 && <small className="row-secondary">Avg. Rs {amount(row.value / row.qty)}</small>}</td>
            <td className="r num font-semibold">{pkMoney(row.earned)}</td><td className="r num">{pkMoney(row.pending)}</td>
        </tr>
        {expanded && <tr><td colSpan={7}>
            <div className="max-w-full overflow-x-auto" aria-label={`${row.product} invoice details`}>
                <table><thead><tr><th>Invoice / date</th><th>MP reference</th><th className="r">Billed</th><th className="r">Returned</th><th className="r">Net qty</th>
                    <th className="r">Net charges</th><th className="r">Incentive</th><th>Payment eligibility</th></tr></thead>
                    <tbody>{row.lines.map(line => <tr key={line.id}>
                        <td>{canViewInvoice ? <Link href={route('sales.edit', line.invoice_id)} className="inv">{line.invoice}</Link> : line.invoice}
                            <small className="row-secondary">{shortDate(line.date)}</small></td>
                        <td>{line.mp_ref || '—'}</td><td className="r num">{qty(line.billed / 100)}</td><td className="r num">{qty(line.returned / 100)}</td>
                        <td className="r num">{qty(line.qty / 100)}</td><td className="r num">{pkMoney(line.value)}</td><td className="r num">{pkMoney(line.incentive)}</td>
                        <td><MasterStatus status={line.settled ? 'Fully paid' : 'Waiting for full payment'} tone={line.settled ? 'positive' : 'attention'} />
                            <small className="row-secondary">{pkMoney(line.received)} received / {pkMoney(line.invoice_due)} net invoice</small></td>
                    </tr>)}</tbody>
                </table>
            </div>
        </td></tr>}
    </>;
}
