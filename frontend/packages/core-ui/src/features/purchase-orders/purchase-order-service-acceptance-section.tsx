import { useState } from 'react';
import {
  usePurchaseOrdersServiceAcceptanceDecide,
  usePurchaseOrdersServiceAcceptanceRecord,
  usePurchaseOrdersServiceAcceptanceShow,
  type ServiceAcceptanceResourceLinesItem,
  type ServiceAcceptanceResourceLinesItemRecordsItem,
} from '@erp/core-api';
import { ClipboardCheck } from 'lucide-react';
import { Badge } from '../../components/ui/badge';
import { Button } from '../../components/ui/button';
import { DateField } from '../../components/ui/date-field';
import { DecimalInput } from '../../components/ui/decimal-input';
import { Input } from '../../components/ui/input';
import { Label } from '../../components/ui/label';
import { Textarea } from '../../components/ui/textarea';
import { getApiErrorMessage, getApiReasonCode } from '../../lib/api-errors';
import { formatDateTime } from '../../lib/format-date';
import { usePermission } from '../../hooks/use-permission';

/** The three supplier service acceptance duties (ADR 0149). They ship STAGED, so today nobody holds them and this section never shows. */
const DUTIES = ['purchasing.service-acceptance.view', 'purchasing.service-acceptance.record', 'purchasing.service-acceptance.decide'] as const;

const QTY_RULE = { spec: 'stockLedger', sign: 'nonNegative' } as const;

function newKey(): string {
  return typeof crypto !== 'undefined' && 'randomUUID' in crypto ? crypto.randomUUID() : `sa-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

function qty(value: string, unit: string | null | undefined): string {
  const trimmed = value.replace(/\.?0+$/, '') || '0';
  return unit ? `${trimmed} ${unit}` : trimmed;
}

interface Props {
  orderId: number;
  isDraft: boolean;
  onChanged: () => void;
}

/**
 * Supplier service acceptance on a purchase order (docs/domain/supplier-service-acceptance.md): per service line, how much was performed and accepted,
 * disputed or rejected, with every record's full decision history. Quantities only — no price or amount. The server's `can` flags decide the actions.
 */
export function PurchaseOrderServiceAcceptanceSection({ orderId, isDraft, onChanged }: Props) {
  const held = [usePermission(DUTIES[0]), usePermission(DUTIES[1]), usePermission(DUTIES[2])].some(Boolean);
  const query = usePurchaseOrdersServiceAcceptanceShow(orderId, { query: { enabled: held && !isDraft, retry: false } });
  const data = query.data?.status === 200 ? query.data.data.data : undefined;
  if (!held || isDraft || !data || data.lines.length === 0) return null;

  const refresh = () => {
    void query.refetch();
    onChanged();
  };

  return (
    <section className="space-y-4 rounded-md border p-4" aria-label="Service acceptance" data-testid="service-acceptance">
      <h2 className="flex items-center gap-2 font-semibold">
        <ClipboardCheck className="size-4" aria-hidden="true" />
        Service acceptance
      </h2>
      {data.lines.map((line) => (
        <ServiceLine key={line.id} orderId={orderId} line={line} mayRecord={data.can.record} mayDecide={data.can.decide} onChanged={refresh} />
      ))}
    </section>
  );
}

function ServiceLine({ orderId, line, mayRecord, mayDecide, onChanged }: {
  orderId: number;
  line: ServiceAcceptanceResourceLinesItem;
  mayRecord: boolean;
  mayDecide: boolean;
  onChanged: () => void;
}) {
  const [recording, setRecording] = useState(false);
  const unit = line.unit;
  const facts: [string, string][] = [
    ['Ordered', line.ordered_qty],
    ['Awaiting decision', line.pending_qty],
    ['Accepted', line.accepted_qty],
    ['Disputed', line.disputed_qty],
    ['Rejected', line.rejected_qty],
    ['Short-closed', line.short_closed_qty],
    ['Still open', line.open_qty],
  ];
  const open = Number(line.open_qty) > 0;

  return (
    <div className="space-y-3 rounded-md border p-3" data-testid={`service-line-${line.id}`}>
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div className="min-w-0">
          <p className="font-medium break-words">
            Line {line.line_number} · {line.description}
          </p>
          {line.item_code && <p className="text-sm text-muted-foreground">{line.item_code}</p>}
        </div>
        {mayRecord && open && !recording && (
          <Button type="button" size="sm" onClick={() => setRecording(true)}>
            Record performed
          </Button>
        )}
      </div>
      <dl className="grid grid-cols-2 gap-x-4 gap-y-1 text-sm sm:grid-cols-4">
        {facts.map(([label, value]) => (
          <div key={label} className="flex justify-between gap-2 sm:block">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="tabular-nums">{qty(value, unit)}</dd>
          </div>
        ))}
      </dl>
      {recording && (
        <RecordForm orderId={orderId} line={line} onDone={(changed) => { setRecording(false); if (changed) onChanged(); }} />
      )}
      {line.records.length === 0 ? (
        <p className="text-sm text-muted-foreground">No performed work recorded yet.</p>
      ) : (
        <ul className="space-y-2">
          {line.records.map((record) => (
            <RecordItem key={record.id} orderId={orderId} record={record} unit={unit} mayDecide={mayDecide} onChanged={onChanged} />
          ))}
        </ul>
      )}
    </div>
  );
}

function RecordItem({ orderId, record, unit, mayDecide, onChanged }: {
  orderId: number;
  record: ServiceAcceptanceResourceLinesItemRecordsItem;
  unit: string | null | undefined;
  mayDecide: boolean;
  onChanged: () => void;
}) {
  const [deciding, setDeciding] = useState(false);
  const head = record.decisions.find((decision) => decision.is_effective);
  const period = record.performed_to && record.performed_to !== record.performed_from
    ? `${record.performed_from} to ${record.performed_to}`
    : record.performed_from;

  return (
    <li className="space-y-2 rounded border p-3 text-sm" data-testid={`service-record-${record.id}`}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <span className="font-medium">
          {qty(record.performed_qty, unit)} performed · {period}
        </span>
        <Badge variant={head ? 'secondary' : 'outline'}>{head ? 'Decided' : 'Awaiting decision'}</Badge>
      </div>
      <p className="text-muted-foreground break-words">
        Recorded by {record.recorded_by.name}, {formatDateTime(record.recorded_at)}
        {record.supplier_reference ? ` · Supplier ref. ${record.supplier_reference}` : ''}
      </p>
      {record.note && <p className="break-words">{record.note}</p>}
      {record.decisions.length > 0 && (
        <ol className="space-y-1 border-l pl-3">
          {record.decisions.map((decision) => (
            <li key={decision.id} className={decision.is_effective ? '' : 'text-muted-foreground line-through decoration-1'}>
              <span className="no-underline">
                Accepted {qty(decision.accepted_qty, unit)}, disputed {qty(decision.disputed_qty, unit)}, rejected {qty(decision.rejected_qty, unit)}
              </span>
              <span className="block text-xs text-muted-foreground no-underline">
                {decision.supersedes_decision_id ? 'Correction' : 'Decision'} by {decision.decided_by.name}, {formatDateTime(decision.decided_at)}
                {decision.is_effective ? ' · current' : ' · superseded'}
                {decision.reason ? ` — ${decision.reason}` : ''}
              </span>
            </li>
          ))}
        </ol>
      )}
      {mayDecide && !deciding && (
        <Button type="button" size="sm" variant="outline" onClick={() => setDeciding(true)}>
          {head ? 'Correct decision' : 'Decide'}
        </Button>
      )}
      {deciding && (
        <DecideForm orderId={orderId} record={record} headId={head?.id ?? null} unit={unit}
          initial={head ? [head.accepted_qty, head.disputed_qty, head.rejected_qty] : [record.performed_qty, '0', '0']}
          onDone={(changed) => { setDeciding(false); if (changed) onChanged(); }} onStale={onChanged} />
      )}
    </li>
  );
}

function RecordForm({ orderId, line, onDone }: { orderId: number; line: ServiceAcceptanceResourceLinesItem; onDone: (changed: boolean) => void }) {
  const record = usePurchaseOrdersServiceAcceptanceRecord();
  // One key per intent: a resubmit after a dropped connection replays instead of recording twice.
  const [key, setKey] = useState(newKey);
  const [performed, setPerformed] = useState('');
  const [from, setFrom] = useState(new Date().toISOString().slice(0, 10));
  const [to, setTo] = useState('');
  const [reference, setReference] = useState('');
  const [note, setNote] = useState('');
  const [error, setError] = useState<string | null>(null);
  const edit = <T,>(set: (value: T) => void) => (value: T) => { set(value); setKey(newKey()); };

  function submit(event: React.FormEvent) {
    event.preventDefault();
    setError(null);
    record.mutate(
      { purchaseOrder: orderId, line: line.id, data: { performed_qty: performed.trim(), performed_from: from, performed_to: to || null, supplier_reference: reference.trim() || null, note: note.trim() || null, request_key: key } },
      { onSuccess: () => onDone(true), onError: (e) => setError(getApiErrorMessage(e) ?? 'Could not record the performed work.') },
    );
  }

  return (
    <form onSubmit={submit} className="space-y-3 rounded-md bg-muted/40 p-3" aria-label="Record performed work">
      <div className="grid gap-3 sm:grid-cols-3">
        <div className="space-y-1">
          <Label htmlFor={`sa-qty-${line.id}`}>Performed ({line.unit ?? 'qty'})</Label>
          <DecimalInput id={`sa-qty-${line.id}`} rule={{ ...QTY_RULE, sign: 'positive' }} value={performed} onChange={edit(setPerformed)} required />
          <p className="text-xs text-muted-foreground">Up to {qty(line.open_qty, line.unit)} still open.</p>
        </div>
        <div className="space-y-1">
          <Label id={`sa-from-${line.id}`}>From</Label>
          <DateField aria-labelledby={`sa-from-${line.id}`} value={from} onChange={edit(setFrom)} />
        </div>
        <div className="space-y-1">
          <Label id={`sa-to-${line.id}`}>To (optional)</Label>
          <DateField aria-labelledby={`sa-to-${line.id}`} value={to} onChange={edit(setTo)} />
        </div>
      </div>
      <div className="space-y-1">
        <Label htmlFor={`sa-ref-${line.id}`}>Supplier reference (optional)</Label>
        <Input id={`sa-ref-${line.id}`} maxLength={120} value={reference} onChange={(e) => edit(setReference)(e.target.value)} />
      </div>
      <div className="space-y-1">
        <Label htmlFor={`sa-note-${line.id}`}>Note (optional)</Label>
        <Textarea id={`sa-note-${line.id}`} maxLength={2000} value={note} onChange={(e) => edit(setNote)(e.target.value)} />
      </div>
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
      <div className="flex flex-wrap gap-2">
        <Button type="submit" disabled={record.isPending || performed.trim() === '' || from === ''}>
          {record.isPending ? 'Recording…' : 'Record'}
        </Button>
        <Button type="button" variant="ghost" onClick={() => onDone(false)} disabled={record.isPending}>
          Cancel
        </Button>
      </div>
    </form>
  );
}

function DecideForm({ orderId, record, headId, unit, initial, onDone, onStale }: {
  orderId: number;
  record: ServiceAcceptanceResourceLinesItemRecordsItem;
  headId: number | null;
  unit: string | null | undefined;
  initial: [string, string, string];
  onDone: (changed: boolean) => void;
  onStale: () => void;
}) {
  const decide = usePurchaseOrdersServiceAcceptanceDecide();
  const [key, setKey] = useState(newKey);
  const [split, setSplit] = useState<[string, string, string]>(initial);
  const [reason, setReason] = useState('');
  const [error, setError] = useState<string | null>(null);
  const labels = ['Accepted', 'Disputed', 'Rejected'] as const;
  const needsReason = headId !== null || Number(split[1]) > 0 || Number(split[2]) > 0;

  function set(index: number, value: string) {
    const next = [...split] as [string, string, string];
    next[index] = value;
    setSplit(next);
    setKey(newKey());
  }

  function submit(event: React.FormEvent) {
    event.preventDefault();
    setError(null);
    decide.mutate(
      { purchaseOrder: orderId, record: record.id, data: { accepted_qty: split[0].trim(), disputed_qty: split[1].trim(), rejected_qty: split[2].trim(), reason: reason.trim() || null, expected_head_decision_id: headId, request_key: key } },
      {
        onSuccess: () => onDone(true),
        onError: (e) => {
          if (getApiReasonCode(e) === 'STALE_DECISION') {
            setError('Someone decided or corrected this record since you opened it. The latest decision is now shown above; review it and save again.');
            onStale();
            return;
          }
          setError(getApiErrorMessage(e) ?? 'Could not save the decision.');
        },
      },
    );
  }

  return (
    <form onSubmit={submit} className="space-y-3 rounded-md bg-muted/40 p-3" aria-label={headId ? 'Correct decision' : 'Decide'}>
      <p className="text-muted-foreground">
        Split all {qty(record.performed_qty, unit)} performed. {headId ? 'A correction is added to the history; the earlier decision stays visible.' : ''}
      </p>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        {labels.map((label, index) => (
          <div key={label} className="space-y-1">
            <Label htmlFor={`sa-${label}-${record.id}`}>{label}</Label>
            <DecimalInput id={`sa-${label}-${record.id}`} rule={QTY_RULE} value={split[index]} onChange={(value) => set(index, value)} required />
          </div>
        ))}
      </div>
      <div className="space-y-1">
        <Label htmlFor={`sa-reason-${record.id}`}>Reason{needsReason ? '' : ' (optional)'}</Label>
        <Textarea id={`sa-reason-${record.id}`} maxLength={2000} value={reason} required={needsReason}
          onChange={(e) => { setReason(e.target.value); setKey(newKey()); }} />
      </div>
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
      <div className="flex flex-wrap gap-2">
        <Button type="submit" disabled={decide.isPending || (needsReason && reason.trim() === '')}>
          {decide.isPending ? 'Saving…' : headId ? 'Save correction' : 'Save decision'}
        </Button>
        <Button type="button" variant="ghost" onClick={() => onDone(false)} disabled={decide.isPending}>
          Cancel
        </Button>
      </div>
    </form>
  );
}
