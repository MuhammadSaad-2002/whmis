import { Button } from '@/components/ui/button';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { SearchField } from '@/components/ui/search-field';
import { ChevronsUpDown } from 'lucide-react';
import { useState } from 'react';
import type { Option } from './shared';

type Props = {
    customers: Option[];
    selected: number[];
    all: boolean;
    onChange: (selection: { all_customers: boolean; customer_ids: number[] }) => void;
    container: HTMLElement | null;
    invalid?: boolean;
};

export function CustomerPicker({ customers, selected, all, onChange, container, invalid }: Props) {
    const [open, setOpen] = useState(false);
    const [search, setSearch] = useState('');
    const selectedIds = new Set(selected);
    const filtered = customers.filter(customer => customer.name.toLowerCase().includes(search.trim().toLowerCase()));
    const label = all ? `All active customers (${customers.length})` : selected.length === 1
        ? customers.find(customer => customer.id === selected[0])?.name ?? '1 customer selected'
        : selected.length ? `${selected.length} customers selected` : 'Select customers';

    return <>
        <Popover open={open} onOpenChange={next => { setOpen(next); if (!next) setSearch(''); }}>
            <PopoverTrigger asChild>
                <Button id="rule-customer" type="button" variant="outline" role="combobox" aria-expanded={open} aria-invalid={invalid || undefined}
                    aria-describedby="rule-customer-help" className="w-full justify-between font-normal">
                    <span className="truncate">{label}</span><ChevronsUpDown className="size-4 shrink-0 opacity-50" />
                </Button>
            </PopoverTrigger>
            <PopoverContent portalContainer={container} collisionBoundary={container ?? undefined} align="start" aria-label="Choose customers"
                className="w-(--radix-popover-trigger-width) max-w-(--radix-popover-content-available-width) p-2">
                <SearchField aria-label="Search customers" placeholder="Search customers…" value={search} onChange={event => setSearch(event.target.value)} />
                <label className="mt-1 flex min-h-10 cursor-pointer items-center gap-2 rounded-md px-2 text-sm font-semibold hover:bg-muted">
                    <input type="checkbox" checked={all} disabled={!customers.length} className="size-4 shrink-0 accent-primary"
                        onChange={event => onChange({ all_customers: event.target.checked, customer_ids: [] })} />
                    All active customers ({customers.length})
                </label>
                {!all && <div className="max-h-[min(220px,30dvh)] overflow-y-auto overscroll-contain border-t" role="group" aria-label="Individual customers">
                    {!filtered.length && <p className="px-2 py-3 text-sm text-muted-foreground">No matching active customers.</p>}
                    {filtered.map(customer => <label key={customer.id} className="flex min-h-10 cursor-pointer items-center gap-2 rounded-md px-2 text-sm hover:bg-muted">
                        <input type="checkbox" checked={selectedIds.has(customer.id)} className="size-4 shrink-0 accent-primary"
                            onChange={event => onChange({ all_customers: false, customer_ids: event.target.checked ? [...selected, customer.id] : selected.filter(id => id !== customer.id) })} />
                        <span className="min-w-0 break-words">{customer.name}</span>
                    </label>)}
                </div>}
                <div className="mt-1 flex justify-between gap-2 border-t px-1 pt-2">
                    <Button type="button" size="sm" variant="ghost" disabled={!all && !selected.length}
                        onClick={() => onChange({ all_customers: false, customer_ids: [] })}>Clear selection</Button>
                    <Button type="button" size="sm" onClick={() => { setOpen(false); setSearch(''); }}>Done</Button>
                </div>
            </PopoverContent>
        </Popover>
        <p id="rule-customer-help" className="text-xs text-muted-foreground">{all ? 'Applies to customers active when you save. Future customers are not added automatically.' : 'Choose one or more customers. Existing rules will not be replaced.'}</p>
    </>;
}
