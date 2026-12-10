import { useRef, useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import {
  jobsCorrectLabourCost,
  jobsRecogniseLabourCost,
  jobsRecordLabourCost,
  useJobsLabourCosts,
  user as readCurrentUser,
  type CorrectJobLabourCostRequest,
  type JobLabourCostResource,
  type RecogniseJobLabourCostRequest,
  type RecordJobLabourCostRequest,
} from "@erp/core-api";
import {
  getApiErrorMessage,
  getApiReasonCode,
  isApiError,
  shouldRetryQuery,
} from "../../lib/api-errors";
import { useAuthStore } from "../../stores/auth-store";
import { retainJobAttempt, uuid } from "./job-operation-contract";

export type LabourEntry = JobLabourCostResource["entries"][number];

export const latestRevision = (entry: LabourEntry) =>
  entry.revisions[entry.revisions.length - 1]!;

const advice: Record<string, string> = {
  LABOUR_JOB_STATE: "Labour cost needs a started Job that is not closed.",
  LABOUR_JOB_ON_HOLD: "Resolve every open hold before recognising.",
  LABOUR_REVISION_STALE:
    "The latest entry has been loaded. Review it before trying again.",
  LABOUR_ALREADY_RECOGNISED: "The latest entry has been loaded.",
  LABOUR_SOURCE_VOIDED: "Record a new labour cost instead.",
  LOCK_WAIT_TIMEOUT: "Retry the original request in a moment.",
};

export function labourRefusal(failure: unknown): string {
  return [
    getApiErrorMessage(failure) ?? "The change could not be confirmed.",
    advice[getApiReasonCode(failure) ?? ""],
  ]
    .filter(Boolean)
    .join(" ");
}

export function useJobLabourCosts(jobId: number) {
  const query = useJobsLabourCosts(jobId, {
    query: { retry: shouldRetryQuery },
  });
  const costs = query.data?.status === 200 ? query.data.data.data : undefined;
  return { query, costs };
}

export type LabourCommand =
  | { kind: "record"; fields: Omit<RecordJobLabourCostRequest, Identity> }
  | {
      kind: "recognise";
      sourceId: number;
      fields: Omit<RecogniseJobLabourCostRequest, Identity>;
    }
  | {
      kind: "correct";
      sourceId: number;
      fields: Omit<CorrectJobLabourCostRequest, Identity>;
    };
type Identity = "request_key" | "command_identity";
type Attempt = {
  command: LabourCommand;
  request_key: string;
  command_identity: string;
};

// A request whose result is unknown is kept for the session, per person, Job and form, so that retrying can never record it twice.
const unresolved = new Map<string, Attempt>();
useAuthStore.subscribe((state, previous) => {
  if (state.user?.id !== previous.user?.id) unresolved.clear();
});

async function send(jobId: number, { command, ...ids }: Attempt) {
  const result =
    command.kind === "record"
      ? await jobsRecordLabourCost(jobId, { ...command.fields, ...ids })
      : command.kind === "recognise"
        ? await jobsRecogniseLabourCost(jobId, command.sourceId, {
            ...command.fields,
            ...ids,
          })
        : await jobsCorrectLabourCost(jobId, command.sourceId, {
            ...command.fields,
            ...ids,
          });
  if (result.status !== 200) throw new Error("The change was not confirmed.");
  return result.data.data;
}

/** One form or row action: stable identities across retries of the same request, and a refresh after any answer. */
export function useLabourCommand(jobId: number, form: string) {
  const actorId = useAuthStore((s) => s.user?.id ?? 0);
  const key = `${actorId}:${jobId}:${form}`;
  const cache = useQueryClient();
  const attempt = useRef<Attempt | null>(unresolved.get(key) ?? null);
  const busy = useRef(false);
  const [uncertain, setUncertain] = useState(() => unresolved.has(key));
  const [pending, setPending] = useState(false);

  async function refresh() {
    await cache.invalidateQueries({
      predicate: (query) =>
        typeof query.queryKey[0] === "string" &&
        query.queryKey[0].startsWith("/v1/jobs"),
    });
  }

  /** Resolves when the server confirms; rejects with its refusal. While uncertain the original request is resent. */
  async function run(command: LabourCommand): Promise<void> {
    if (busy.current) return;
    busy.current = true;
    setPending(true);
    const intent = JSON.stringify(command);
    if (
      !unresolved.has(key) &&
      (!attempt.current || JSON.stringify(attempt.current.command) !== intent)
    )
      attempt.current = {
        command,
        request_key: uuid(),
        command_identity: uuid(),
      };
    const current = unresolved.get(key) ?? attempt.current!;
    try {
      await send(jobId, current);
      attempt.current = null;
      unresolved.delete(key);
      setUncertain(false);
      await refresh();
    } catch (failure) {
      if (retainJobAttempt(failure)) {
        unresolved.set(key, current);
        setUncertain(true);
      } else {
        attempt.current = null;
        unresolved.delete(key);
        setUncertain(false);
        if (isApiError(failure) && [401, 403].includes(failure.status)) {
          try {
            const me = await readCurrentUser();
            if (me.status === 200)
              useAuthStore.getState().setUser(me.data.data);
          } catch {
            useAuthStore.getState().setUser(null);
          }
        }
        await refresh();
      }
      throw failure;
    } finally {
      busy.current = false;
      setPending(false);
    }
  }

  return { run, pending, uncertain, original: unresolved.get(key)?.command };
}
