import { Button } from '@/components/ui/button';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { money, qty } from '@/lib/format';
import type { FormEvent, ReactNode, Ref } from 'react';

export type Option = { id: number; name: string; status?: string; deleted_at?: string | null };
export type RateMode = 'fixed' | 'percent' | 'off';
export type Rate = { mode: RateMode; rate: number; effective_month: string };

const monthFormatter = new Intl.DateTimeFormat('en-PK', { month: 'long', year: 'numeric', timeZone: 'UTC' });
export const monthLabel = (month: string) => monthFormatter.format(new Date(`${month.slice(0, 7)}-01T00:00:00Z`));
export const pkMoney = (paisa: number) => money(paisa / 100);
export const rateLabel = ({ mode, rate }: Pick<Rate, 'mode' | 'rate'>) => mode === 'off' ? 'No incentive' : mode === 'fixed' ? `${pkMoney(rate)} / unit` : `${qty(rate / 100)}%`;
export const options = (records: Option[]) => records.map(({ id, name, deleted_at }) => ({ value: String(id), label: deleted_at ? `${name} (archived)` : name }));

export function FormDialog({ title, description, children, close, label, submit, busy, contentRef }: {
    title: string; description: string; children: ReactNode; close: () => void; label: string; submit: (event: FormEvent) => void; busy: boolean;
    contentRef?: Ref<HTMLDivElement>;
}) {
    return <Dialog open onOpenChange={open => { if (!open && !busy) close(); }}>
        <DialogContent appearance="form" ref={contentRef}>
            <DialogHeader><DialogTitle>{title}</DialogTitle><DialogDescription>{description}</DialogDescription></DialogHeader>
            <form onSubmit={submit} aria-busy={busy}>
                <DialogBody className="grid grid-cols-1 gap-3">{children}</DialogBody>
                <DialogFooter><Button type="button" variant="outline" onClick={close} disabled={busy}>Cancel</Button>
                    <Button type="submit" disabled={busy}>{busy ? 'Saving…' : label}</Button></DialogFooter>
            </form>
        </DialogContent>
    </Dialog>;
}

export function Errors({ errors }: { errors: Record<string, string> }) {
    return Object.keys(errors).length > 0 ? <div role="alert" className="rounded-lg bg-destructive/10 p-3 text-sm text-destructive">
        {Object.entries(errors).map(([key, message]) => <p key={key}>{message}</p>)}
    </div> : null;
}
