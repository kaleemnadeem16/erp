<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Supplier service acceptance (ADR 0149 first slice, docs/domain/supplier-service-acceptance.md). ADDITIVE; duties ship STAGED, nothing is granted.
 *
 *  - `service_performance_records`: one recorded performed/chargeable portion of one eligible purchase-order line (non-stocked SERVICE/LABOUR/PLANT item,
 *    purchase unit = stock unit). Immutable. The order must be ISSUED.
 *  - `service_acceptance_decisions`: how one record's whole quantity splits into accepted / disputed / rejected. Immutable; a correction is a new decision that
 *    supersedes the current head. One root per record and at most one successor per decision make every record's decisions one linear chain.
 *  - Insert guards lock the order header then the line (the order every Purchasing writer uses) and re-check eligibility, status and line capacity:
 *    Σ(performed − effective rejected) ≤ ordered − short-closed.
 *
 * Rolling back refuses while any record exists, checked after the tables are locked.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Lets a record bind its line AND that line's own order in one tenant-safe key.
        DB::statement('ALTER TABLE purchase_order_lines ADD CONSTRAINT purchase_order_lines_company_order_id_unique UNIQUE (company_id, purchase_order_id, id)');

        Schema::create('service_performance_records', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->unsignedBigInteger('purchase_order_id');
            $t->unsignedBigInteger('purchase_order_line_id');
            $t->decimal('performed_qty', 19, 4);
            $t->date('performed_from');
            $t->date('performed_to')->nullable();
            $t->string('supplier_reference', 120)->nullable();
            $t->text('note')->nullable();
            $t->unsignedBigInteger('recorded_by');
            $t->timestampTz('recorded_at', 6)->useCurrent();
            $t->string('request_key', 85);
            $t->char('payload_hash', 64);
            $t->unique(['company_id', 'id'], 'service_performance_records_company_id_unique');
            $t->unique(['company_id', 'id', 'purchase_order_line_id', 'performed_qty'], 'service_performance_records_decision_key_unique');
            $t->unique(['company_id', 'request_key'], 'service_performance_records_request_key_unique');
            $t->index(['company_id', 'purchase_order_id'], 'service_performance_records_order_index');
            $t->index(['company_id', 'purchase_order_line_id'], 'service_performance_records_line_index');
            $t->foreign(['company_id', 'purchase_order_id'], 'service_performance_records_order_fk')->references(['company_id', 'id'])->on('purchase_orders');
            $t->foreign(['company_id', 'purchase_order_id', 'purchase_order_line_id'], 'service_performance_records_line_fk')
                ->references(['company_id', 'purchase_order_id', 'id'])->on('purchase_order_lines');
            $t->foreign(['company_id', 'recorded_by'], 'service_performance_records_actor_fk')->references(['company_id', 'id'])->on('users');
        });
        DB::statement("ALTER TABLE service_performance_records ADD CONSTRAINT service_performance_records_shape CHECK (
            performed_qty > 0 AND (performed_to IS NULL OR performed_to >= performed_from) AND length(btrim(request_key)) > 0
            AND (supplier_reference IS NULL OR length(btrim(supplier_reference)) > 0) AND payload_hash ~ '^[0-9a-f]{64}\$'
        )");

        Schema::create('service_acceptance_decisions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->unsignedBigInteger('performance_record_id');
            $t->unsignedBigInteger('purchase_order_line_id');
            $t->decimal('performed_qty', 19, 4);
            $t->unsignedBigInteger('supersedes_decision_id')->nullable();
            $t->decimal('accepted_qty', 19, 4);
            $t->decimal('disputed_qty', 19, 4);
            $t->decimal('rejected_qty', 19, 4);
            $t->text('reason')->nullable();
            $t->unsignedBigInteger('decided_by');
            $t->timestampTz('decided_at', 6)->useCurrent();
            $t->string('request_key', 85);
            $t->char('payload_hash', 64);
            $t->unique(['company_id', 'id'], 'service_acceptance_decisions_company_id_unique');
            $t->unique(['company_id', 'performance_record_id', 'id'], 'service_acceptance_decisions_record_id_unique');
            $t->unique(['company_id', 'supersedes_decision_id'], 'service_acceptance_decisions_one_successor');
            $t->unique(['company_id', 'request_key'], 'service_acceptance_decisions_request_key_unique');
            $t->foreign(['company_id', 'performance_record_id', 'purchase_order_line_id', 'performed_qty'], 'service_acceptance_decisions_record_fk')
                ->references(['company_id', 'id', 'purchase_order_line_id', 'performed_qty'])->on('service_performance_records');
            $t->foreign(['company_id', 'performance_record_id', 'supersedes_decision_id'], 'service_acceptance_decisions_supersedes_fk')
                ->references(['company_id', 'performance_record_id', 'id'])->on('service_acceptance_decisions');
            $t->foreign(['company_id', 'decided_by'], 'service_acceptance_decisions_actor_fk')->references(['company_id', 'id'])->on('users');
        });
        DB::statement('CREATE UNIQUE INDEX service_acceptance_decisions_one_root ON service_acceptance_decisions (company_id, performance_record_id) WHERE supersedes_decision_id IS NULL');
        DB::statement("ALTER TABLE service_acceptance_decisions ADD CONSTRAINT service_acceptance_decisions_shape CHECK (
            accepted_qty >= 0 AND disputed_qty >= 0 AND rejected_qty >= 0 AND accepted_qty + disputed_qty + rejected_qty = performed_qty
            AND (reason IS NULL OR length(btrim(reason)) > 0)
            AND ((disputed_qty = 0 AND rejected_qty = 0 AND supersedes_decision_id IS NULL) OR reason IS NOT NULL)
            AND length(btrim(request_key)) > 0 AND payload_hash ~ '^[0-9a-f]{64}\$'
        )");

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION service_acceptance_append_only() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 RAISE EXCEPTION 'Supplier service acceptance evidence is append-only; record a correction instead' USING ERRCODE = '23514';
END $$;
CREATE TRIGGER service_performance_records_append_only BEFORE UPDATE OR DELETE ON service_performance_records FOR EACH ROW EXECUTE FUNCTION service_acceptance_append_only();
CREATE TRIGGER service_performance_records_truncate BEFORE TRUNCATE ON service_performance_records FOR EACH STATEMENT EXECUTE FUNCTION service_acceptance_append_only();
CREATE TRIGGER service_acceptance_decisions_append_only BEFORE UPDATE OR DELETE ON service_acceptance_decisions FOR EACH ROW EXECUTE FUNCTION service_acceptance_append_only();
CREATE TRIGGER service_acceptance_decisions_truncate BEFORE TRUNCATE ON service_acceptance_decisions FOR EACH STATEMENT EXECUTE FUNCTION service_acceptance_append_only();

-- Holding (non-rejected) service quantity on one line, with one record's rejected quantity optionally replaced by a proposed decision.
CREATE OR REPLACE FUNCTION service_line_held_qty(p_company bigint, p_line bigint, p_record bigint, p_rejected numeric) RETURNS numeric LANGUAGE sql STABLE AS $$
 SELECT COALESCE(SUM(r.performed_qty - CASE WHEN r.id = p_record THEN p_rejected ELSE COALESCE((
   SELECT d.rejected_qty FROM service_acceptance_decisions d
   WHERE d.company_id = r.company_id AND d.performance_record_id = r.id
     AND NOT EXISTS (SELECT 1 FROM service_acceptance_decisions s WHERE s.company_id = d.company_id AND s.supersedes_decision_id = d.id)), 0) END), 0)
 FROM service_performance_records r WHERE r.company_id = p_company AND r.purchase_order_line_id = p_line
$$;

CREATE OR REPLACE FUNCTION service_acceptance_line_guard(p_company bigint, p_order bigint, p_line bigint, p_statuses text[]) RETURNS purchase_order_lines LANGUAGE plpgsql AS $$
DECLARE
 po purchase_orders%ROWTYPE;
 ln purchase_order_lines%ROWTYPE;
 it items%ROWTYPE;
BEGIN
 -- Header before line: the stable order every Purchasing writer uses (the Action already holds both).
 SELECT * INTO po FROM purchase_orders WHERE company_id = p_company AND id = p_order FOR UPDATE;
 SELECT * INTO ln FROM purchase_order_lines WHERE company_id = p_company AND purchase_order_id = p_order AND id = p_line FOR UPDATE;
 SELECT * INTO it FROM items WHERE company_id = p_company AND id = ln.item_id;
 IF po.id IS NULL OR ln.id IS NULL OR NOT (po.status = ANY (p_statuses)) THEN
  RAISE EXCEPTION 'Service acceptance needs an issued purchase-order line' USING ERRCODE = '23514';
 END IF;
 IF it.is_stocked OR it.type NOT IN ('SERVICE', 'LABOUR', 'PLANT') OR ln.purchase_uom_id <> ln.stock_uom_id OR ln.uom_factor <> 1 THEN
  RAISE EXCEPTION 'Only a non-stocked service, labour or hire line in its own unit can carry service acceptance' USING ERRCODE = '23514';
 END IF;
 RETURN ln;
END $$;

CREATE OR REPLACE FUNCTION service_performance_record_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
 ln purchase_order_lines%ROWTYPE;
BEGIN
 ln := service_acceptance_line_guard(NEW.company_id, NEW.purchase_order_id, NEW.purchase_order_line_id, ARRAY['ISSUED']);
 IF service_line_held_qty(NEW.company_id, ln.id, NULL, 0) + NEW.performed_qty > ln.ordered_qty - ln.short_closed_stock_qty THEN
  RAISE EXCEPTION 'Recorded service would exceed the open ordered quantity' USING ERRCODE = '23514';
 END IF;
 NEW.recorded_at := now();
 RETURN NEW;
END $$;
CREATE TRIGGER service_performance_record_guard BEFORE INSERT ON service_performance_records FOR EACH ROW EXECUTE FUNCTION service_performance_record_guard();

CREATE OR REPLACE FUNCTION service_acceptance_decision_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
 rec service_performance_records%ROWTYPE;
 ln purchase_order_lines%ROWTYPE;
BEGIN
 SELECT * INTO rec FROM service_performance_records WHERE company_id = NEW.company_id AND id = NEW.performance_record_id;
 ln := service_acceptance_line_guard(NEW.company_id, rec.purchase_order_id, rec.purchase_order_line_id, ARRAY['ISSUED', 'CLOSED']);
 PERFORM 1 FROM service_performance_records WHERE company_id = NEW.company_id AND id = NEW.performance_record_id FOR UPDATE;
 IF service_line_held_qty(NEW.company_id, ln.id, NEW.performance_record_id, NEW.rejected_qty) > ln.ordered_qty - ln.short_closed_stock_qty THEN
  RAISE EXCEPTION 'The decision would exceed the open ordered quantity' USING ERRCODE = '23514';
 END IF;
 NEW.decided_at := now();
 RETURN NEW;
END $$;
CREATE TRIGGER service_acceptance_decision_guard BEFORE INSERT ON service_acceptance_decisions FOR EACH ROW EXECUTE FUNCTION service_acceptance_decision_guard();

-- Existing writers: a short-close may not cut below the service quantity a line already holds, and an order with recorded service cannot be cancelled.
CREATE OR REPLACE FUNCTION service_acceptance_line_short_close_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NEW.short_closed_stock_qty IS DISTINCT FROM OLD.short_closed_stock_qty
   AND service_line_held_qty(NEW.company_id, NEW.id, NULL, 0) > NEW.ordered_qty - NEW.short_closed_stock_qty THEN
  RAISE EXCEPTION 'A short-close cannot remove recorded or accepted service quantity' USING ERRCODE = '23514';
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER service_acceptance_line_short_close_guard BEFORE UPDATE OF short_closed_stock_qty ON purchase_order_lines FOR EACH ROW EXECUTE FUNCTION service_acceptance_line_short_close_guard();

CREATE OR REPLACE FUNCTION service_acceptance_order_cancel_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NEW.status = 'CANCELLED' AND OLD.status IS DISTINCT FROM 'CANCELLED'
   AND EXISTS (SELECT 1 FROM service_performance_records WHERE company_id = NEW.company_id AND purchase_order_id = NEW.id) THEN
  RAISE EXCEPTION 'A purchase order with recorded supplier service cannot be cancelled' USING ERRCODE = '23514';
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER service_acceptance_order_cancel_guard BEFORE UPDATE OF status ON purchase_orders FOR EACH ROW EXECUTE FUNCTION service_acceptance_order_cancel_guard();
SQL);
    }

    public function down(): void
    {
        // Lock first, then look: an unlocked pre-check could be overtaken by an insert between the check and the drop.
        DB::statement('LOCK TABLE service_performance_records, service_acceptance_decisions IN ACCESS EXCLUSIVE MODE');
        if (DB::table('service_performance_records')->exists()) {
            throw new RuntimeException('Supplier service performance records exist; rolling this migration back would erase acceptance evidence. Plan a backout first.');
        }
        DB::statement('DROP TRIGGER IF EXISTS service_acceptance_order_cancel_guard ON purchase_orders');
        DB::statement('DROP TRIGGER IF EXISTS service_acceptance_line_short_close_guard ON purchase_order_lines');
        Schema::drop('service_acceptance_decisions');
        Schema::drop('service_performance_records');
        DB::unprepared('DROP FUNCTION IF EXISTS service_acceptance_order_cancel_guard(), service_acceptance_line_short_close_guard(), service_acceptance_decision_guard(), service_performance_record_guard(), service_acceptance_line_guard(bigint, bigint, bigint, text[]), service_line_held_qty(bigint, bigint, bigint, numeric), service_acceptance_append_only()');
        DB::statement('ALTER TABLE purchase_order_lines DROP CONSTRAINT purchase_order_lines_company_order_id_unique');
    }
};
