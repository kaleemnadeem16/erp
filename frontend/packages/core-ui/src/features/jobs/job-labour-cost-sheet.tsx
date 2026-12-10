import { useState, type FormEvent } from "react";
import {
  Sheet,
  SheetContent,
  SheetDescription,
  SheetFooter,
  SheetHeader,
  SheetTitle,
} from "../../components/ui/sheet";
import { Button } from "../../components/ui/button";
import { Checkbox } from "../../components/ui/checkbox";
import { DateField } from "../../components/ui/date-field";
import { DecimalInput } from "../../components/ui/decimal-input";
import { Input } from "../../components/ui/input";
import { Label } from "../../components/ui/label";
import { Textarea } from "../../components/ui/textarea";
import { checkDecimal } from "../../lib/decimal/check";
import { decimalForEdit } from "../../lib/decimal/format";
import { isApiError } from "../../lib/api-errors";
import { usePermission } from "../../hooks/use-permission";
import {
  labourRefusal,
  latestRevision,
  useLabourCommand,
  type LabourCommand,
  type LabourEntry,
} from "./use-job-labour-costs";

type Draft = {
  voiding: boolean;
  amount: string;
  from: string;
  to: string;
  basis: string;
  reference: string;
  reason: string;
  recognise: boolean;
};

/** Add a labour cost (no `entry`), or correct or void an existing one. Nothing is edited: a correction adds a new version. */
export function JobLabourCostSheet({
  jobId,
  currency,
  entry,
  held,
  onClose,
  onSaved,
}: {
  jobId: number;
  currency: string;
  entry?: LabourEntry;
  held: boolean;
  onClose: () => void;
  onSaved: (message: string) => void;
}) {
  const { run, pending, uncertain, original } = useLabourCommand(
    jobId,
    entry ? `correct:${entry.id}` : "record",
  );
  const mayDeclare = usePermission("job.labour.amount.declare");
  const mayRecognise = usePermission("job.labour.recognise");
  const latest = entry ? latestRevision(entry) : undefined;
  const [initial] = useState<Draft>(() => {
    const sent =
      original && original.kind !== "recognise" ? original.fields : undefined;
    // A pending void has no figures of its own: start from the last version that has them.
    const base = entry
      ? [...entry.revisions].reverse().find((r) => r.amount !== null)
      : undefined;
    return {
      voiding: sent ? "kind" in sent && sent.kind === "VOID" : !mayDeclare,
      amount: sent?.amount ?? (base?.amount ? decimalForEdit(base.amount) : ""),
      from: sent?.occurred_from ?? base?.occurred_from ?? "",
      to: sent?.occurred_to ?? base?.occurred_to ?? "",
      basis: sent?.basis ?? base?.basis ?? "",
      reference:
        (sent?.source_reference as string | null | undefined) ??
        base?.source_reference ??
        "",
      reason: sent && "reason" in sent ? sent.reason : "",
      recognise: sent?.recognise ?? false,
    };
  });
  const [draft, setDraft] = useState(initial);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [failure, setFailure] = useState<string | null>(null);
  const [discard, setDiscard] = useState(false);
  const dirty = JSON.stringify(draft) !== JSON.stringify(initial);
  const locked = pending || uncertain;
  const set = (patch: Partial<Draft>) => {
    setDraft((value) => ({ ...value, ...patch }));
    setDiscard(false);
  };
  const title = entry ? "Correct labour cost" : "Add labour cost";

  function close() {
    if (locked) return;
    if (dirty) setDiscard(true);
    else onClose();
  }

  function problems(): Record<string, string> {
    const found: Record<string, string> = {};
    if (entry && !draft.reason.trim()) found.reason = "Reason is required";
    if (draft.voiding) return found;
    const amount = checkDecimal(draft.amount, {
      spec: "money",
      sign: "positive",
      label: "Amount",
    });
    if (!amount.ok) found.amount = amount.message!;
    if (!draft.from) found.occurred_from = "First day of work is required";
    if (!draft.to) found.occurred_to = "Last day of work is required";
    else if (draft.from && draft.to < draft.from)
      found.occurred_to = "The work cannot end before it starts";
    if (!draft.basis.trim()) found.basis = "Basis is required";
    return found;
  }

  function command(): LabourCommand {
    if (uncertain && original) return original;
    const money = {
      amount: draft.amount.trim(),
      currency,
      occurred_from: draft.from,
      occurred_to: draft.to,
      basis: draft.basis.trim(),
      source_reference: draft.reference.trim() || null,
    };
    const recognise = draft.recognise && mayRecognise && !held;
    if (!entry) return { kind: "record", fields: { ...money, recognise } };
    const expected = {
      expected_revision_no: latest!.revision_no,
      revision_fingerprint: latest!.fingerprint,
      reason: draft.reason.trim(),
      recognise,
    };
    return {
      kind: "correct",
      sourceId: entry.id,
      fields: draft.voiding
        ? { ...expected, kind: "VOID" }
        : { ...expected, ...money, kind: "CORRECT" },
    };
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    const found = uncertain ? {} : problems();
    setErrors(found);
    setFailure(null);
    if (Object.keys(found).length) return;
    try {
      await run(command());
      onSaved("Labour cost saved.");
      onClose();
    } catch (error) {
      setFailure(labourRefusal(error));
      if (isApiError(error))
        setErrors(
          Object.fromEntries(
            Object.entries(error.body?.errors ?? {}).map(([field, list]) => [
              field,
              list[0] ?? "",
            ]),
          ),
        );
    }
  }

  const field = (name: string) => ({
    "aria-invalid": errors[name] ? true : undefined,
    "aria-describedby": errors[name] ? `labour-${name}-error` : undefined,
  });
  const message = (name: string) =>
    errors[name] ? (
      <p id={`labour-${name}-error`} className="text-sm text-destructive">
        {errors[name]}
      </p>
    ) : null;

  return (
    <Sheet open onOpenChange={(open) => !open && close()}>
      <SheetContent
        className="w-full overflow-y-auto sm:max-w-lg"
        onEscapeKeyDown={(event) => {
          event.preventDefault();
          close();
        }}
        onPointerDownOutside={(event) => event.preventDefault()}
      >
        <SheetHeader>
          <SheetTitle>{title}</SheetTitle>
          <SheetDescription>
            {entry
              ? "Adds a new version. The recognised amount stays until the new version is recognised."
              : "What our own staff work on this Job cost the company. No worker names, hours or rates."}
          </SheetDescription>
        </SheetHeader>
        <form className="space-y-4" noValidate onSubmit={submit}>
          <fieldset disabled={locked} className="min-w-0 space-y-4">
            {entry && !mayDeclare && (
              <p className="text-sm">
                You can void this entry, but not change its amount.
              </p>
            )}
            {entry && mayDeclare && (
              <div className="flex items-start gap-3">
                <Checkbox
                  id="labour-void"
                  checked={draft.voiding}
                  onCheckedChange={(value) => set({ voiding: value === true })}
                />
                <Label htmlFor="labour-void">
                  Void this entry (it should not count at all)
                </Label>
              </div>
            )}
            {!draft.voiding && (
              <>
                <div className="space-y-2">
                  <Label htmlFor="labour-amount">Amount ({currency})</Label>
                  <DecimalInput
                    id="labour-amount"
                    rule={{ spec: "money", sign: "positive" }}
                    value={draft.amount}
                    onChange={(amount) => set({ amount })}
                    {...field("amount")}
                  />
                  {message("amount")}
                </div>
                <div className="space-y-2">
                  <Label id="labour-from-label">Work from</Label>
                  <DateField
                    aria-labelledby="labour-from-label"
                    value={draft.from}
                    onChange={(from) => set({ from })}
                    {...field("occurred_from")}
                  />
                  {message("occurred_from")}
                </div>
                <div className="space-y-2">
                  <Label id="labour-to-label">Work to</Label>
                  <DateField
                    aria-labelledby="labour-to-label"
                    value={draft.to}
                    onChange={(to) => set({ to })}
                    {...field("occurred_to")}
                  />
                  {message("occurred_to")}
                </div>
                <div className="space-y-2">
                  <Label htmlFor="labour-basis">Basis</Label>
                  <Textarea
                    id="labour-basis"
                    maxLength={500}
                    placeholder="Where this figure comes from"
                    value={draft.basis}
                    onChange={(event) => set({ basis: event.target.value })}
                    {...field("basis")}
                  />
                  {message("basis")}
                </div>
                <div className="space-y-2">
                  <Label htmlFor="labour-reference">Reference (optional)</Label>
                  <Input
                    id="labour-reference"
                    maxLength={120}
                    value={draft.reference}
                    onChange={(event) => set({ reference: event.target.value })}
                    {...field("source_reference")}
                  />
                  {message("source_reference")}
                </div>
              </>
            )}
            {entry && (
              <div className="space-y-2">
                <Label htmlFor="labour-reason">Reason for the change</Label>
                <Textarea
                  id="labour-reason"
                  maxLength={1000}
                  value={draft.reason}
                  onChange={(event) => set({ reason: event.target.value })}
                  {...field("reason")}
                />
                {message("reason")}
              </div>
            )}
            {mayRecognise && !held && (
              <div className="flex items-start gap-3">
                <Checkbox
                  id="labour-recognise"
                  checked={draft.recognise}
                  onCheckedChange={(value) =>
                    set({ recognise: value === true })
                  }
                />
                <Label htmlFor="labour-recognise">
                  Recognise now as a real Job cost
                </Label>
              </div>
            )}
          </fieldset>
          {failure && (
            <p role="alert" className="break-words text-sm text-destructive">
              {failure}
            </p>
          )}
          {uncertain && (
            <p role="alert" className="text-sm">
              The result is unconfirmed. Retry the original request before
              changing anything.
            </p>
          )}
          {discard && (
            <div className="space-y-2 rounded-md border border-border p-3">
              <p>Discard these unsaved changes?</p>
              <div className="flex flex-wrap gap-2">
                <Button
                  type="button"
                  variant="outline"
                  onClick={() => setDiscard(false)}
                >
                  Keep editing
                </Button>
                <Button type="button" variant="destructive" onClick={onClose}>
                  Discard changes
                </Button>
              </div>
            </div>
          )}
          <SheetFooter>
            <Button
              type="button"
              variant="outline"
              className="h-11 md:h-9"
              disabled={locked}
              onClick={close}
            >
              Cancel
            </Button>
            <Button type="submit" className="h-11 md:h-9" disabled={pending}>
              {pending
                ? "Saving…"
                : uncertain
                  ? "Retry original request"
                  : "Save labour cost"}
            </Button>
          </SheetFooter>
        </form>
      </SheetContent>
    </Sheet>
  );
}
