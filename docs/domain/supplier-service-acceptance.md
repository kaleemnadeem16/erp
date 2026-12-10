[← Domain index](README.md)

# Supplier service acceptance (Purchasing)

**2026-12-10 · design note for the first slice of [ADR 0149](../decisions/0149-attribute-external-job-costs-through-owning-sources-and-reconciliation.md)
(E2, E5, E7, E8 of the [resolution](../phases/phase-5-purchasing-external-resolution.md)).** Duties ship
**STAGED**: nothing is registered, granted or activated. Job attribution, cost recognition, valuation,
invoices and Finance are **not** part of this slice.

## What it is

For service work bought on an issued purchase order, Purchasing records **how much the supplier
performed** (a performance record) and then **accepts, disputes or rejects** that quantity (a
decision). It is the one reusable supplier-acceptance source that Jobs can later reference; Jobs
never keeps its own acceptance total. It is not a goods receipt and has no stock effect.

## Eligible lines

A purchase-order line qualifies only when its item is **not stocked** and of type `SERVICE`,
`LABOUR` or `PLANT` (hire), and its purchase unit equals its stock unit (`uom_factor = 1`).
Anything else refuses (`SERVICE_LINE_NOT_ELIGIBLE`). Quantities are in the line's ordered unit
(days, visits, stages, each), scale 4. Goods receipt already refuses non-stocked items at posting,
so a service line can never be "received" into stock.

## Tables (additive, company-scoped, append-only)

```
service_performance_records            -- one recorded performed/chargeable portion of one PO line
  id, company_id → companies
  purchase_order_id, purchase_order_line_id   FK (company_id, purchase_order_id, id) → purchase_order_lines
  performed_qty  decimal(19,4)  CHECK > 0
  performed_from date, performed_to date NULL   CHECK to >= from   -- occurrence / charge period
  supplier_reference varchar NULL, note text NULL                   -- evidence reference, not a document store
  recorded_by FK (company_id, id) → users, recorded_at timestamptz
  request_key varchar(85), payload_hash char(64)   UNIQUE (company_id, request_key)

service_acceptance_decisions           -- how one record's quantity is split; corrections append
  id, company_id, performance_record_id, purchase_order_line_id, performed_qty
     FK (company_id, performance_record_id, purchase_order_line_id, performed_qty) → the record
  supersedes_decision_id NULL  FK (company_id, performance_record_id, id) → same record's decision
  accepted_qty, disputed_qty, rejected_qty  decimal(19,4) >= 0, sum = performed_qty
  reason text  -- required when disputed or rejected > 0, and for every correction
  decided_by FK users, decided_at timestamptz
  request_key, payload_hash   UNIQUE (company_id, request_key)
  UNIQUE (company_id, supersedes_decision_id); one root per record (partial unique)
```

The two uniques make each record's decisions a single linear chain: the **effective** decision is
the one nothing supersedes. Both tables refuse `UPDATE`, `DELETE` and `TRUNCATE` in the database.
Insert triggers re-check eligibility, order status and line capacity, so a raw writer is refused too.

## Rules

- **Record** needs an `ISSUED` order. **Decide/correct** needs `ISSUED` or `CLOSED` (a cancelled
  order can have no records, see below).
- **Capacity** per line: Σ(performed − effective rejected) ≤ ordered − short-closed. Pending
  (undecided), disputed and accepted all hold capacity; a rejected portion releases it so rework
  can be recorded. Accepted can therefore never exceed the ordered quantity.
- **Decision** splits the whole record: accepted + disputed + rejected = performed. A correction
  names the current head (`expected_head_decision_id`); a stale head refuses (`STALE_DECISION`).
  History is never edited. A disputed portion stays open until a correction resolves it.
- **Record corrections**: a record is immutable. A recording mistake is corrected by a decision
  rejecting it with a reason; the record and the reason remain visible.
- **Order closing**: a service line is complete when its effective accepted quantity reaches the
  ordered quantity (or it is short-closed). A decision that completes the last open line closes
  the order, as a final goods receipt does; a correction that reopens a line reopens a closed order.
- **Valuation**: none here. No price, amount or currency is stored or returned; recognition and
  pinned valuation belong to the later shared cost foundation.

## Authority (STAGED duties)

| Duty | Does |
|---|---|
| `purchasing.service-acceptance.view` | Read performance records and decisions for a reachable order (quantities only) |
| `purchasing.service-acceptance.record` | Record a performed portion |
| `purchasing.service-acceptance.decide` | Accept / dispute / reject, and correct a decision |

They are listed in `ServiceAcceptanceDutyManifest` as `STAGED`, are not registered and are refused
for everyone, including a hand-made permission row, until a separately authorised release makes
them `ACTIVE`. Each is checked in the Form Request **and** in the Action. Record and decide are
independent; one person may hold both (no mandatory independent reviewer). Record scope reuses
purchase-order reach (ADR 0192) judged under the exact duty; out of reach is 404. Read access is
any of the three duties, each judged by its own reach.

## Transactions, locks and retries

One transaction per write, in this order: company access fence → actor re-read (active member,
duty active and held) → purchase-order header (`lockForDuty`, reach under the lock) → the
purchase-order line → the performance record (decisions) → key lookup and checks → insert. This is
compatible with every existing writer: goods receipt post/reverse lock receipt → receipt lines →
order headers → order lines; short-close locks header → line; cancel locks the header. Nobody
locks a line before its header, and no existing writer touches the new tables.

`request_key` (≤ 85) is required. The same key with the same payload returns the original record
or decision (HTTP 200) after current authority and reach are re-checked under the locks; the same
key with a different payload or target refuses (`REQUEST_KEY_REUSED`, 409). A fresh key cannot
double-count: capacity bounds every record, and a decision's head check bounds every correction.

## Existing writers that must respect accepted quantities

| Writer | Change in this slice |
|---|---|
| `CancelPurchaseOrder` | Refuses when the order has any performance record (`SERVICE_PERFORMANCE_RECORDED`); unperformed service is ended by short-close instead, which keeps the accepted history. |
| `ShortClosePurchaseOrderLine` | For a service line: refuses while any portion is undecided or disputed (`SERVICE_DECISION_OPEN`); otherwise closes ordered − accepted. Goods lines unchanged. |
| `PostGoodsReceipt`, `ReverseGoodsReceipt` | Their "is every line complete" check counts accepted service quantity, so a mixed order closes or reopens correctly. No other change. |
| Goods receipt create/post | Unchanged: posting already refuses a non-stocked item, so no fake service receipt and no stock movement. |
| Open-PO cutover, supplier returns, QA | Unaffected (goods only; cutover creates no service records). |

## Refusing choices made for the owner (ambiguous contract points)

1. Lines with a unit conversion (`uom_factor ≠ 1`) are refused rather than converted.
2. Cancelling an order with any recorded service is refused rather than cancelling around it.
3. Short-close of a service line with undecided or disputed work is refused.
4. A rejected portion releases capacity for rework (rework chargeability stays a separate later
   disposition); the alternative is to keep rejected portions holding capacity.
5. Hire periods are recorded as a quantity plus an optional from/to period; on/off-hire, minimum
   and idle terms are not modelled yet.

## Screen and API

`GET /purchase-orders/{id}/service-acceptance`, `POST …/service-acceptance/lines/{line}/records`,
`POST …/service-acceptance/records/{record}/decisions` (201 new, 200 exact retry, 404 out of reach,
409 `REQUEST_KEY_REUSED` / `STALE_DECISION`, 422 other reason codes above).

The purchase-order detail shows a **Service acceptance** section (non-draft orders with eligible
lines) only to a holder of an acceptance duty, so today it shows to nobody. Forms open inline in the
section, like the detail's existing cancel and short-close confirmations, rather than in a nested
sheet: the record is already a sheet and each form is three to five fields.

| Contract element | UI destination | Availability | Status |
|---|---|---|---|
| Line quantities (ordered, awaiting, accepted, disputed, rejected, short-closed, open) | Per-line summary | Any duty | Implemented |
| Records with period, reference, note, recorder | Record list | Any duty | Implemented |
| Decision and correction history, current vs superseded, reasons | Record history | Any duty | Implemented |
| Record performed | Inline form per line | `can.record`, open > 0 | Implemented |
| Decide / correct | Inline form per record | `can.decide` | Implemented; stale refusal keeps the form and reloads |
| List filters/sorts/columns | — | — | Not applicable: no list endpoint; the section lives on one order |
| Bulk actions, print, export | — | — | Deliberately deferred: no contract yet |

Browser checks: `service-acceptance.unit.spec.ts` (mocked API, since no real user can hold a
STAGED duty): hidden without a duty, reader view, keyed record and decide intents, reason
requirement, stale correction, phone width and accessibility in light and dark.

## Still to deliver before activation

Reviewed holders and a release decision; Job technical evidence and attribution; valuation and
cost recognition; hire on/off and minimum terms; a demo seeder once a duty can be active.

## Related

- [External Job cost attribution](job-external-cost-attribution.md) · [Purchasing](purchasing.md)
- [ADR 0149](../decisions/0149-attribute-external-job-costs-through-owning-sources-and-reconciliation.md) · [ADR 0192](../decisions/0192-purchase-order-record-scope.md)
- [Domain integrity](../architecture/domain-integrity.md) · [Authorization](../architecture/authorization.md)
