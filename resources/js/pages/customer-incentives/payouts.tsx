import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { pakistanDate } from '@/lib/format';
import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Errors, FormDialog, monthLabel, pkMoney, type Option } from './shared';

export type Payout = { id: number; paid_on: string; amount_paisa: number; historical: boolean; reference: string; notes: string | null;
    recorded_by: string | null; account_name: string | null; reversed_at: string | null; reversal_reason: string | null };

export function PayoutDialog({ customer, month, due, historical, accounts, close }: { customer: number; month: string; due: number; historical: boolean; accounts: Option[]; close: () => void }) {
    const [key] = useState(() => crypto.randomUUID());
    const form = useForm({ month, amount: historical ? '' : (due / 100).toFixed(2), reference: '', notes: '', paid_on: pakistanDate(), account_id: '', request_key: key });
    return <FormDialog title={historical ? 'Record historical payout' : 'Post incentive payout'}
        description={historical ? 'Use the original payment date and a unique reference. This does not move cash again.' : `Available to pay for ${monthLabel(month)}: ${pkMoney(due)}. Posting records an outflow from the chosen account.`}
        close={close} label={historical ? 'Record payout' : 'Post payout'} busy={form.processing} submit={event => {
            event.preventDefault();
            form.transform(({ paid_on, account_id, ...data }) => ({ ...data, ...(historical ? { paid_on } : { account_id }) }));
            form.post(route(historical ? 'customer-incentives.historical' : 'customer-incentives.payouts', customer), { preserveScroll: true, onSuccess: close });
        }}>
        {historical ? <>
            <div><Label htmlFor="payout-month">Incentive month</Label><Input id="payout-month" type="month" value={form.data.month}
                min="2000-01" max={pakistanDate().slice(0, 7)} required onChange={event => form.setData('month', event.target.value)} /></div>
            <div><Label htmlFor="historical-date">Original payment date</Label><Input id="historical-date" type="date" value={form.data.paid_on}
                min={`${form.data.month}-01`} max={pakistanDate()} required onChange={event => form.setData('paid_on', event.target.value)} /></div>
        </> : <div><Label htmlFor="payout-account">Pay from</Label><select id="payout-account" required value={form.data.account_id}
            onChange={event => form.setData('account_id', event.target.value)}>
            <option value="">Choose a cash or bank account</option>{accounts.map(account => <option key={account.id} value={account.id}>{account.name}</option>)}
        </select></div>}
        <div><Label htmlFor="payout-amount">Amount (Rs)</Label><Input id="payout-amount" type="number" required min="0.01" step="0.01"
            max={historical ? undefined : due / 100} value={form.data.amount} onChange={event => form.setData('amount', event.target.value)} /></div>
        <div><Label htmlFor="payout-reference">Payment reference</Label><Input id="payout-reference" required maxLength={120}
            placeholder="Bank reference or cash voucher" value={form.data.reference} onChange={event => form.setData('reference', event.target.value)} /></div>
        <div><Label htmlFor="payout-notes">Notes (optional)</Label><Textarea id="payout-notes" maxLength={500} value={form.data.notes}
            onChange={event => form.setData('notes', event.target.value)} /></div>
        <Errors errors={form.errors} />
    </FormDialog>;
}

export function ReverseDialog({ customer, payout, close }: { customer: number; payout: Payout; close: () => void }) {
    const form = useForm({ reason: '' });
    return <FormDialog title="Reverse incentive payout" description={payout.historical
        ? `Remove ${pkMoney(payout.amount_paisa)} from the paid balance without moving cash. The original record stays in history.`
        : `Reverse the ${pkMoney(payout.amount_paisa)} payout and restore the cash or bank entry. Only do this if the payout was recorded in error or the funds were returned.`}
        close={close} label="Reverse payout" busy={form.processing} submit={event => {
            event.preventDefault();
            form.post(route('customer-incentives.reverse', { customer, payout: payout.id }), { preserveScroll: true, onSuccess: close });
        }}>
        <div><Label htmlFor="reverse-reason">Reason</Label><Textarea id="reverse-reason" required maxLength={500} value={form.data.reason}
            onChange={event => form.setData('reason', event.target.value)} /></div>
        <Errors errors={form.errors} />
    </FormDialog>;
}
