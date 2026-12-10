import { useState } from "react";
import { Button } from "../../components/ui/button";
import { Skeleton } from "../../components/ui/skeleton";
import { StatusBadge, type StatusTone } from "../../components/ui/status-badge";
import { DecimalText } from "../../components/ui/decimal-text";
import { ListError } from "../../components/data-table/list-error";
import { ConfirmActionDialog } from "../../components/confirm-action-dialog";
import { formatDate, formatDateTime } from "../../lib/format-date";
import { usePermission } from "../../hooks/use-permission";
import { JobLabourCostSheet } from "./job-labour-cost-sheet";
import {
  labourRefusal,
  latestRevision,
  useJobLabourCosts,
  useLabourCommand,
  type LabourEntry,
} from "./use-job-labour-costs";

const statuses: Record<
  LabourEntry["status"],
  { label: string; tone: StatusTone }
> = {
  PENDING: { label: "Pending", tone: "pending" },
  RECOGNISED: { label: "Recognised", tone: "success" },
  CORRECTION_PENDING: { label: "Correction pending", tone: "pending" },
  VOID_PENDING: { label: "Void pending", tone: "pending" },
  VOIDED: { label: "Voided", tone: "draft" },
};
const kinds = { RECORD: "Recorded", CORRECT: "Corrected", VOID: "Voided" };

function Money({
  value,
  currency,
  signed,
}: {
  value: string;
  currency: string;
  signed?: boolean;
}) {
  return (
    <span className="whitespace-nowrap">
      {currency} {signed && !value.startsWith("-") ? "+" : ""}
      <DecimalText value={value} minFraction={2} maxFraction={4} />
    </span>
  );
}

function period(from: string | null, to: string | null) {
  if (!from) return "—";
  return from === to
    ? formatDate(from)
    : `${formatDate(from)} – ${formatDate(to)}`;
}

/** Internal direct labour cost of one Job. Mounted only for job.cost.view holders. */
export function JobLabourCostSection({
  jobId,
  state,
  held,
}: {
  jobId: number;
  state: string;
  held: boolean;
}) {
  const { query, costs } = useJobLabourCosts(jobId);
  const mayRecord = usePermission("job.labour.record");
  const mayDeclare = usePermission("job.labour.amount.declare");
  const mayRecognise = usePermission("job.labour.recognise");
  const mayCorrect = usePermission("job.labour.correct");
  const [form, setForm] = useState<{ entryId?: number } | null>(null);
  const [recognising, setRecognising] = useState<number | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const open = state === "ACTIVE" || state === "COMPLETED";
  const currency = costs?.currency ?? "";
  const entryById = (id?: number | null) =>
    costs?.entries.find((entry) => entry.id === id);
  const editing = entryById(form?.entryId);
  const confirming = entryById(recognising);

  return (
    <section
      aria-labelledby="job-labour-heading"
      className="@container min-w-0 space-y-4 rounded-lg border border-border bg-card p-4 text-card-foreground"
    >
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 id="job-labour-heading" className="text-sm font-semibold">
          Labour cost
        </h2>
        {open && mayRecord && mayDeclare && costs?.currency && (
          <Button
            type="button"
            variant="outline"
            className="h-11 md:h-9"
            onClick={() => setForm({})}
          >
            Add labour cost
          </Button>
        )}
      </div>
      {query.isLoading ? (
        <Skeleton className="h-24 w-full" />
      ) : query.isError || !costs ? (
        <ListError
          message="Couldn’t load labour cost."
          error={query.error}
          onRetry={() => void query.refetch()}
        />
      ) : (
        <>
          {!open && (
            <p className="text-sm text-muted-foreground">
              {state === "CLOSED"
                ? "This Job is closed, so labour cost is read-only."
                : "Labour cost can be recorded once the Job has started."}
            </p>
          )}
          {open && held && (
            <p className="text-sm text-muted-foreground">
              The Job is on hold: entries can be recorded and corrected, but not
              recognised.
            </p>
          )}
          {!costs.currency && (
            <p className="text-sm">
              Set the company base currency before recording labour cost.
            </p>
          )}
          <dl className="grid grid-cols-1 gap-3 @md:grid-cols-3">
            <div>
              <dt className="text-xs text-muted-foreground">
                Recognised cost so far
              </dt>
              <dd className="font-semibold" data-testid="labour-recognised">
                {costs.known_actual === null ? (
                  "Nothing recognised"
                ) : (
                  <Money value={costs.known_actual} currency={currency} />
                )}
              </dd>
            </div>
            <div>
              <dt className="text-xs text-muted-foreground">
                Recorded, not yet recognised
              </dt>
              <dd className="font-semibold" data-testid="labour-pending">
                {costs.pending_subtotal !== null ? (
                  <Money value={costs.pending_subtotal} currency={currency} />
                ) : costs.pending_count > 0 ? (
                  "A void is waiting"
                ) : (
                  "Nothing waiting"
                )}
              </dd>
            </div>
            <div>
              <dt className="text-xs text-muted-foreground">Coverage</dt>
              <dd>Unassessed — not all costs may be recorded</dd>
            </div>
          </dl>
          {notice && (
            <p role="status" className="text-sm">
              {notice}
            </p>
          )}
          {costs.entries.length === 0 ? (
            <p className="text-sm">
              No labour cost recorded — this is not zero.
            </p>
          ) : (
            <ul aria-label="Labour cost entries" className="space-y-3">
              {costs.entries.map((entry) => {
                const latest = latestRevision(entry);
                const shown =
                  entry.revisions.find(
                    (r) => r.revision_no === entry.effective_revision_no,
                  ) ??
                  [...entry.revisions]
                    .reverse()
                    .find((r) => r.amount !== null)!;
                const status = statuses[entry.status];
                const waiting = latest.recognised_at === null;
                const voidAllowed = mayCorrect && entry.status !== "VOIDED";
                return (
                  <li
                    key={entry.id}
                    data-testid={`labour-entry-${entry.id}`}
                    className="min-w-0 space-y-2 rounded-md border border-border p-3 break-words"
                  >
                    <div className="flex flex-wrap items-start justify-between gap-2">
                      <p className="font-medium">
                        {period(shown.occurred_from, shown.occurred_to)}
                      </p>
                      <StatusBadge tone={status.tone}>
                        {status.label}
                      </StatusBadge>
                    </div>
                    <p className="whitespace-pre-wrap">{shown.basis}</p>
                    <p>
                      {entry.effective_amount !== null ? (
                        <>
                          Counted:{" "}
                          <Money
                            value={entry.effective_amount}
                            currency={currency}
                          />
                        </>
                      ) : (
                        "Not counted"
                      )}
                      {waiting && latest.amount !== null && (
                        <span className="block text-sm text-muted-foreground">
                          Waiting:{" "}
                          <Money value={latest.amount} currency={currency} />
                        </span>
                      )}
                    </p>
                    <p className="text-sm text-muted-foreground">
                      Recorded by{" "}
                      {entry.revisions[0]!.recorded_by ??
                        "Employee unavailable"}
                    </p>
                    <details>
                      <summary className="cursor-pointer py-2 text-sm font-medium">
                        History ({entry.revisions.length})
                      </summary>
                      <ol className="space-y-3 pt-2">
                        {entry.revisions.map((revision) => (
                          <li
                            key={revision.revision_no}
                            className="space-y-1 border-l-2 border-border pl-3 text-sm"
                          >
                            <p className="font-medium">
                              Version {revision.revision_no}:{" "}
                              {kinds[revision.kind]}
                              {revision.amount !== null && (
                                <>
                                  {" "}
                                  <Money
                                    value={revision.amount}
                                    currency={currency}
                                  />
                                </>
                              )}
                            </p>
                            {revision.occurred_from && (
                              <p>
                                {period(
                                  revision.occurred_from,
                                  revision.occurred_to,
                                )}{" "}
                                · {revision.basis}
                              </p>
                            )}
                            {revision.source_reference && (
                              <p>Reference: {revision.source_reference}</p>
                            )}
                            {revision.reason && (
                              <p>Reason: {revision.reason}</p>
                            )}
                            <p className="text-muted-foreground">
                              {formatDateTime(revision.recorded_at)} ·{" "}
                              {revision.recorded_by ?? "Employee unavailable"}
                            </p>
                            <p className="text-muted-foreground">
                              {revision.recognised_at
                                ? `Recognised ${formatDateTime(revision.recognised_at)} · ${revision.recognised_by ?? "Employee unavailable"}`
                                : "Not recognised"}
                            </p>
                            {revision.adjustment !== null && (
                              <p>
                                Change to counted cost:{" "}
                                <Money
                                  value={revision.adjustment}
                                  currency={currency}
                                  signed
                                />
                              </p>
                            )}
                          </li>
                        ))}
                      </ol>
                    </details>
                    {open && ((waiting && mayRecognise) || voidAllowed) && (
                      <div className="flex flex-wrap gap-2">
                        {waiting && mayRecognise && (
                          <Button
                            type="button"
                            variant="outline"
                            className="h-11 md:h-9"
                            disabled={held}
                            title={
                              held ? "Resolve all open holds first." : undefined
                            }
                            onClick={() => setRecognising(entry.id)}
                          >
                            Recognise
                          </Button>
                        )}
                        {voidAllowed && (
                          <Button
                            type="button"
                            variant="outline"
                            className="h-11 md:h-9"
                            onClick={() => setForm({ entryId: entry.id })}
                          >
                            Correct or void
                          </Button>
                        )}
                      </div>
                    )}
                  </li>
                );
              })}
            </ul>
          )}
        </>
      )}
      {form && costs?.currency && (!form.entryId || editing) && (
        <JobLabourCostSheet
          key={form.entryId ?? "new"}
          jobId={jobId}
          currency={costs.currency}
          entry={editing}
          held={held}
          onClose={() => setForm(null)}
          onSaved={setNotice}
        />
      )}
      {confirming && (
        <RecogniseDialog
          key={confirming.id}
          jobId={jobId}
          currency={currency}
          entry={confirming}
          onClose={() => setRecognising(null)}
          onSaved={setNotice}
        />
      )}
    </section>
  );
}

function RecogniseDialog({
  jobId,
  currency,
  entry,
  onClose,
  onSaved,
}: {
  jobId: number;
  currency: string;
  entry: LabourEntry;
  onClose: () => void;
  onSaved: (message: string) => void;
}) {
  const { run, original, uncertain } = useLabourCommand(
    jobId,
    `recognise:${entry.id}`,
  );
  const latest = latestRevision(entry);

  return (
    <ConfirmActionDialog
      open
      onOpenChange={(next) => !next && onClose()}
      title="Recognise labour cost"
      confirmLabel={uncertain ? "Retry original request" : "Recognise cost"}
      cancelLabel="Cancel"
      destructive={false}
      description={
        latest.kind === "VOID" ? (
          <p>Recognising this void removes the entry from the Job cost.</p>
        ) : (
          <p>
            <Money value={latest.amount!} currency={currency} /> becomes the Job
            cost of this entry. It can only be changed by a later correction.
          </p>
        )
      }
      onConfirm={async () => {
        try {
          await run(
            original ?? {
              kind: "recognise",
              sourceId: entry.id,
              fields: {
                expected_revision_no: latest.revision_no,
                revision_fingerprint: latest.fingerprint,
              },
            },
          );
          onSaved("Labour cost recognised.");
        } catch (failure) {
          throw new Error(labourRefusal(failure));
        }
      }}
    />
  );
}
