<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5 SP5a — internal direct labour cost on a Job (ADR 0146; docs/phases/phase-5-sp5a-labour-physical-design.md). ADDITIVE; no route, no grant, every duty
 * inactive:
 *
 *  - job_cost_events: the Job's own cost history (separate from job_events, so cost writes never advance the lifecycle generation). Each event has a per-Job
 *    `cost_sequence`, the cost generation future coverage assessments pin.
 *  - job_labour_sources / job_labour_revisions: a stable labour component and its append-only versions (RECORD, CORRECT, VOID). DIRECT_AMOUNT, LABOUR_INTERNAL,
 *    company base currency only, whole amount to the Job's DEFAULT activity.
 *  - job_labour_recognitions / job_labour_allocations / job_labour_adjustments: recognising an exact revision, the money it puts on the Job, and the signed
 *    difference against the value it replaces.
 *  - job_labour_receipts: one per actor and request key, safe references only.
 *  - job_closeout_assessments and job_closeouts gain a nullable `cost_sequence` (the cost generation observed). A closeout never commits while a labour source has
 *    an unrecognised latest revision.
 *
 * Every new table is history (no UPDATE, DELETE or TRUNCATE); inserts take the Job head lock and the database clock. A deferred COMMIT-time check refuses a cost event
 * without exactly the children its operation names, a recognised cost without its allocation, or a replacement without its adjustment. Rolling back refuses while any
 * labour row or recorded cost generation exists, checked after the tables are locked.
 */
return new class extends Migration
{
    private const TABLES = ['job_labour_receipts', 'job_labour_adjustments', 'job_labour_allocations', 'job_labour_recognitions', 'job_labour_revisions', 'job_labour_sources', 'job_cost_events'];

    public function up(): void
    {
        Schema::table('job_activities', function (Blueprint $t): void {
            $t->unique(['company_id', 'job_id', 'id'], 'job_activities_job_unique');
        });

        Schema::create('job_cost_events', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->unsignedBigInteger('job_id');
            $t->unsignedInteger('cost_sequence');
            $t->string('operation', 20);
            $t->unsignedBigInteger('source_id');
            $t->unsignedBigInteger('actor_id');
            $t->uuid('command_identity');
            $t->char('semantic_intent_hash', 64);
            $t->timestampTz('recorded_at', 6)->useCurrent();
            $t->unique(['company_id', 'id'], 'job_cost_events_company_id_unique');
            $t->unique(['company_id', 'job_id', 'id'], 'job_cost_events_job_unique');
            $t->unique(['company_id', 'job_id', 'cost_sequence'], 'job_cost_events_sequence_unique');
            $t->unique(['company_id', 'job_id', 'command_identity'], 'job_cost_events_command_unique');
            $t->foreign(['company_id', 'job_id'], 'job_cost_events_job_fk')->references(['company_id', 'id'])->on('service_jobs');
            $t->foreign(['company_id', 'actor_id'], 'job_cost_events_actor_fk')->references(['company_id', 'id'])->on('users');
        });
        DB::statement("ALTER TABLE job_cost_events ADD CONSTRAINT job_cost_events_shape CHECK (
            cost_sequence >= 1 AND operation IN ('RECORD','RECORD_RECOGNISE','RECOGNISE','CORRECT','CORRECT_RECOGNISE','VOID','VOID_RECOGNISE')
            AND semantic_intent_hash ~ '^[0-9a-f]{64}\$'
        )");

        Schema::create('job_labour_sources', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->unsignedBigInteger('job_id');
            $t->unsignedBigInteger('activity_id');
            $t->unsignedInteger('source_no');
            $t->string('method', 20);
            $t->string('category', 30);
            $t->unsignedBigInteger('cost_event_id');
            $t->unsignedBigInteger('created_by');
            $t->timestampTz('recorded_at', 6)->useCurrent();
            $t->unique(['company_id', 'id'], 'job_labour_sources_company_id_unique');
            $t->unique(['company_id', 'job_id', 'id'], 'job_labour_sources_job_unique');
            $t->unique(['company_id', 'job_id', 'source_no'], 'job_labour_sources_number_unique');
            $t->unique(['company_id', 'cost_event_id'], 'job_labour_sources_event_unique');
            $t->foreign(['company_id', 'job_id'], 'job_labour_sources_job_fk')->references(['company_id', 'id'])->on('service_jobs');
            $t->foreign(['company_id', 'job_id', 'activity_id'], 'job_labour_sources_activity_fk')->references(['company_id', 'job_id', 'id'])->on('job_activities');
            $t->foreign(['company_id', 'job_id', 'cost_event_id'], 'job_labour_sources_event_fk')->references(['company_id', 'job_id', 'id'])->on('job_cost_events');
            $t->foreign(['company_id', 'created_by'], 'job_labour_sources_actor_fk')->references(['company_id', 'id'])->on('users');
        });
        DB::statement("ALTER TABLE job_labour_sources ADD CONSTRAINT job_labour_sources_shape CHECK (source_no >= 1 AND method = 'DIRECT_AMOUNT' AND category = 'LABOUR_INTERNAL')");
        // The RECORD event names the source it creates; both are written in one transaction, so this one direction is checked at COMMIT.
        DB::statement('ALTER TABLE job_cost_events ADD CONSTRAINT job_cost_events_source_fk FOREIGN KEY (company_id, job_id, source_id)
            REFERENCES job_labour_sources (company_id, job_id, id) DEFERRABLE INITIALLY DEFERRED');

        Schema::create('job_labour_revisions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->unsignedBigInteger('job_id');
            $t->unsignedBigInteger('source_id');
            $t->unsignedInteger('revision_no');
            $t->unsignedBigInteger('predecessor_id')->nullable();
            $t->string('kind', 10);
            $t->decimal('amount', 19, 4)->nullable();
            $t->foreignId('currency_id')->nullable()->constrained('currencies');
            $t->decimal('fx_rate', 19, 9)->nullable();
            $t->decimal('base_amount', 19, 4)->nullable();
            $t->date('occurred_from')->nullable();
            $t->date('occurred_to')->nullable();
            $t->string('occurrence_precision', 10)->nullable();
            $t->text('basis')->nullable();
            $t->string('source_reference', 120)->nullable();
            $t->text('reason')->nullable();
            $t->char('fingerprint', 64);
            $t->unsignedBigInteger('cost_event_id');
            $t->unsignedBigInteger('declared_by');
            $t->timestampTz('recorded_at', 6)->useCurrent();
            $t->unique(['company_id', 'id'], 'job_labour_revisions_company_id_unique');
            $t->unique(['company_id', 'source_id', 'id'], 'job_labour_revisions_source_unique');
            $t->unique(['company_id', 'source_id', 'revision_no'], 'job_labour_revisions_number_unique');
            $t->unique(['company_id', 'cost_event_id'], 'job_labour_revisions_event_unique');
            $t->foreign(['company_id', 'job_id', 'source_id'], 'job_labour_revisions_source_fk')->references(['company_id', 'job_id', 'id'])->on('job_labour_sources');
            $t->foreign(['company_id', 'source_id', 'predecessor_id'], 'job_labour_revisions_predecessor_fk')->references(['company_id', 'source_id', 'id'])->on('job_labour_revisions');
            $t->foreign(['company_id', 'job_id', 'cost_event_id'], 'job_labour_revisions_event_fk')->references(['company_id', 'job_id', 'id'])->on('job_cost_events');
            $t->foreign(['company_id', 'declared_by'], 'job_labour_revisions_actor_fk')->references(['company_id', 'id'])->on('users');
        });
        DB::statement("ALTER TABLE job_labour_revisions ADD CONSTRAINT job_labour_revisions_shape CHECK (
            revision_no >= 1 AND kind IN ('RECORD','CORRECT','VOID')
            AND ((kind = 'RECORD') = (revision_no = 1)) AND ((revision_no = 1) = (predecessor_id IS NULL))
            AND fingerprint ~ '^[0-9a-f]{64}\$'
            AND (kind = 'RECORD' OR (reason IS NOT NULL AND length(btrim(reason)) > 0 AND length(reason) <= 1000))
            AND (kind <> 'RECORD' OR reason IS NULL)
            AND (CASE WHEN kind = 'VOID' THEN
                amount IS NULL AND currency_id IS NULL AND fx_rate IS NULL AND base_amount IS NULL AND occurred_from IS NULL AND occurred_to IS NULL
                AND occurrence_precision IS NULL AND basis IS NULL AND source_reference IS NULL
            ELSE
                amount IS NOT NULL AND amount > 0 AND currency_id IS NOT NULL AND fx_rate = 1 AND base_amount = amount
                AND occurred_from IS NOT NULL AND occurred_to IS NOT NULL AND occurred_from <= occurred_to
                AND occurrence_precision = (CASE WHEN occurred_from = occurred_to THEN 'DAY' ELSE 'PERIOD' END)
                AND basis IS NOT NULL AND length(btrim(basis)) > 0 AND length(basis) <= 500
                AND (source_reference IS NULL OR length(btrim(source_reference)) > 0)
            END)
        )");

        Schema::create('job_labour_recognitions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->unsignedBigInteger('job_id');
            $t->unsignedBigInteger('source_id');
            $t->unsignedBigInteger('revision_id');
            $t->char('revision_fingerprint', 64);
            $t->string('approval_mode', 10);
            $t->unsignedBigInteger('cost_event_id');
            $t->unsignedBigInteger('actor_id');
            $t->timestampTz('recorded_at', 6)->useCurrent();
            $t->unique(['company_id', 'id'], 'job_labour_recognitions_company_id_unique');
            $t->unique(['company_id', 'source_id', 'id'], 'job_labour_recognitions_source_unique');
            $t->unique(['company_id', 'revision_id'], 'job_labour_recognitions_revision_unique');
            $t->unique(['company_id', 'cost_event_id'], 'job_labour_recognitions_event_unique');
            $t->foreign(['company_id', 'job_id', 'source_id'], 'job_labour_recognitions_source_fk')->references(['company_id', 'job_id', 'id'])->on('job_labour_sources');
            $t->foreign(['company_id', 'source_id', 'revision_id'], 'job_labour_recognitions_revision_fk')->references(['company_id', 'source_id', 'id'])->on('job_labour_revisions');
            $t->foreign(['company_id', 'job_id', 'cost_event_id'], 'job_labour_recognitions_event_fk')->references(['company_id', 'job_id', 'id'])->on('job_cost_events');
            $t->foreign(['company_id', 'actor_id'], 'job_labour_recognitions_actor_fk')->references(['company_id', 'id'])->on('users');
        });
        DB::statement("ALTER TABLE job_labour_recognitions ADD CONSTRAINT job_labour_recognitions_shape CHECK (approval_mode = 'NONE' AND revision_fingerprint ~ '^[0-9a-f]{64}\$')");

        Schema::create('job_labour_allocations', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->unsignedBigInteger('job_id');
            $t->unsignedBigInteger('source_id');
            $t->unsignedBigInteger('recognition_id');
            $t->unsignedBigInteger('activity_id');
            $t->string('category', 30);
            $t->decimal('amount', 19, 4);
            $t->foreignId('currency_id')->constrained('currencies');
            $t->decimal('fx_rate', 19, 9);
            $t->decimal('base_amount', 19, 4);
            $t->unsignedBigInteger('supersedes_id')->nullable();
            $t->timestampTz('recorded_at', 6)->useCurrent();
            $t->unique(['company_id', 'id'], 'job_labour_allocations_company_id_unique');
            $t->unique(['company_id', 'source_id', 'id'], 'job_labour_allocations_source_unique');
            $t->unique(['company_id', 'recognition_id'], 'job_labour_allocations_recognition_unique');
            $t->unique(['company_id', 'supersedes_id'], 'job_labour_allocations_supersedes_unique');
            $t->foreign(['company_id', 'job_id', 'source_id'], 'job_labour_allocations_source_fk')->references(['company_id', 'job_id', 'id'])->on('job_labour_sources');
            $t->foreign(['company_id', 'source_id', 'recognition_id'], 'job_labour_allocations_recognition_fk')->references(['company_id', 'source_id', 'id'])->on('job_labour_recognitions');
            $t->foreign(['company_id', 'job_id', 'activity_id'], 'job_labour_allocations_activity_fk')->references(['company_id', 'job_id', 'id'])->on('job_activities');
            $t->foreign(['company_id', 'source_id', 'supersedes_id'], 'job_labour_allocations_supersedes_fk')->references(['company_id', 'source_id', 'id'])->on('job_labour_allocations');
        });
        DB::statement("ALTER TABLE job_labour_allocations ADD CONSTRAINT job_labour_allocations_shape CHECK (
            category = 'LABOUR_INTERNAL' AND amount > 0 AND fx_rate = 1 AND base_amount = amount
        )");

        Schema::create('job_labour_adjustments', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->unsignedBigInteger('job_id');
            $t->unsignedBigInteger('source_id');
            $t->unsignedBigInteger('recognition_id');
            $t->unsignedBigInteger('from_allocation_id');
            $t->unsignedBigInteger('to_allocation_id')->nullable();
            $t->decimal('delta_base_amount', 19, 4);
            $t->timestampTz('recorded_at', 6)->useCurrent();
            $t->unique(['company_id', 'id'], 'job_labour_adjustments_company_id_unique');
            $t->unique(['company_id', 'recognition_id'], 'job_labour_adjustments_recognition_unique');
            $t->foreign(['company_id', 'job_id', 'source_id'], 'job_labour_adjustments_source_fk')->references(['company_id', 'job_id', 'id'])->on('job_labour_sources');
            $t->foreign(['company_id', 'source_id', 'recognition_id'], 'job_labour_adjustments_recognition_fk')->references(['company_id', 'source_id', 'id'])->on('job_labour_recognitions');
            $t->foreign(['company_id', 'source_id', 'from_allocation_id'], 'job_labour_adjustments_from_fk')->references(['company_id', 'source_id', 'id'])->on('job_labour_allocations');
            $t->foreign(['company_id', 'source_id', 'to_allocation_id'], 'job_labour_adjustments_to_fk')->references(['company_id', 'source_id', 'id'])->on('job_labour_allocations');
        });

        Schema::create('job_labour_receipts', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->unsignedBigInteger('job_id');
            $t->unsignedBigInteger('actor_id');
            $t->string('request_key', 120);
            $t->string('operation', 20);
            $t->char('intent_hash', 64);
            $t->unsignedBigInteger('cost_event_id');
            $t->unsignedInteger('contract_version');
            $t->timestampTz('recorded_at', 6)->useCurrent();
            $t->unique(['company_id', 'id'], 'job_labour_receipts_company_id_unique');
            $t->unique(['company_id', 'actor_id', 'request_key'], 'job_labour_receipts_key_unique');
            $t->foreign(['company_id', 'job_id'], 'job_labour_receipts_job_fk')->references(['company_id', 'id'])->on('service_jobs');
            $t->foreign(['company_id', 'job_id', 'cost_event_id'], 'job_labour_receipts_event_fk')->references(['company_id', 'job_id', 'id'])->on('job_cost_events');
            $t->foreign(['company_id', 'actor_id'], 'job_labour_receipts_actor_fk')->references(['company_id', 'id'])->on('users');
        });
        DB::statement("ALTER TABLE job_labour_receipts ADD CONSTRAINT job_labour_receipts_shape CHECK (
            length(btrim(request_key)) > 0 AND intent_hash ~ '^[0-9a-f]{64}\$' AND contract_version >= 1
            AND operation IN ('RECORD','RECORD_RECOGNISE','RECOGNISE','CORRECT','CORRECT_RECOGNISE','VOID','VOID_RECOGNISE')
        )");

        Schema::table('job_closeout_assessments', function (Blueprint $t): void {
            $t->unsignedInteger('cost_sequence')->nullable();
        });
        Schema::table('job_closeouts', function (Blueprint $t): void {
            $t->unsignedInteger('cost_sequence')->nullable();
        });

        DB::unprepared($this->triggers());
    }

    public function down(): void
    {
        // Lock first, then look: an unlocked pre-check could be overtaken by an insert between the check and the drops.
        DB::statement('LOCK TABLE '.implode(', ', self::TABLES).', job_closeouts, job_closeout_assessments, job_activities IN ACCESS EXCLUSIVE MODE');
        foreach (self::TABLES as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException("{$table} has rows; rolling this migration back would erase Job labour cost evidence. Plan a backout first.");
            }
        }
        if (DB::table('job_closeouts')->whereNotNull('cost_sequence')->exists() || DB::table('job_closeout_assessments')->whereNotNull('cost_sequence')->exists()) {
            throw new RuntimeException('Closeouts or assessments recorded the cost generation they observed; rolling this migration back would erase it. Plan a backout first.');
        }

        DB::statement('DROP TRIGGER IF EXISTS job_closeouts_labour_pending ON job_closeouts');
        DB::statement('ALTER TABLE job_cost_events DROP CONSTRAINT IF EXISTS job_cost_events_source_fk');
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        DB::statement('DROP FUNCTION IF EXISTS job_labour_closeout_guard_v1()');
        DB::statement('DROP FUNCTION IF EXISTS job_labour_consistency_v1()');
        DB::statement('DROP FUNCTION IF EXISTS job_labour_evidence_guard_v1()');
        Schema::table('job_closeouts', fn (Blueprint $t) => $t->dropColumn('cost_sequence'));
        Schema::table('job_closeout_assessments', fn (Blueprint $t) => $t->dropColumn('cost_sequence'));
        Schema::table('job_activities', fn (Blueprint $t) => $t->dropUnique('job_activities_job_unique'));
    }

    private function triggers(): string
    {
        $guards = '';
        foreach (self::TABLES as $table) {
            $guards .= "CREATE TRIGGER {$table}_guard BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION job_evidence_append_only_guard();\n";
            $guards .= "CREATE TRIGGER {$table}_truncate_guard BEFORE TRUNCATE ON {$table} FOR EACH STATEMENT EXECUTE FUNCTION job_evidence_append_only_guard();\n";
            $guards .= "CREATE TRIGGER {$table}_evidence_guard BEFORE INSERT ON {$table} FOR EACH ROW EXECUTE FUNCTION job_labour_evidence_guard_v1();\n";
        }
        $consistency = '';
        foreach (array_reverse(array_diff(self::TABLES, ['job_labour_receipts'])) as $table) {
            $consistency .= "CREATE CONSTRAINT TRIGGER {$table}_labour_consistency AFTER INSERT ON {$table} DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION job_labour_consistency_v1();\n";
        }

        return <<<SQL
-- Every labour insert takes the Job head lock first (the same stable order as every other Jobs writer) and the recorded time from the database clock.
CREATE OR REPLACE FUNCTION job_labour_evidence_guard_v1() RETURNS trigger LANGUAGE plpgsql AS \$\$
DECLARE
 j service_jobs%ROWTYPE;
 v_prev int;
 v_base bigint;
 pv job_labour_revisions%ROWTYPE;
 rv job_labour_revisions%ROWTYPE;
BEGIN
 SELECT * INTO j FROM service_jobs WHERE company_id = NEW.company_id AND id = NEW.job_id FOR UPDATE;
 IF NOT FOUND THEN
  RAISE EXCEPTION 'Labour cost evidence names no Job of its company' USING ERRCODE = '23503';
 END IF;
 NEW.recorded_at := clock_timestamp();

 IF TG_TABLE_NAME = 'job_cost_events' THEN
  IF j.state NOT IN ('ACTIVE', 'COMPLETED') THEN
   RAISE EXCEPTION 'Job % is % and takes no labour cost', NEW.job_id, j.state USING ERRCODE = '23514';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM job_sales_origins WHERE company_id = NEW.company_id AND job_id = NEW.job_id) THEN
   RAISE EXCEPTION 'Job % has no supported origin for labour cost', NEW.job_id USING ERRCODE = '23514';
  END IF;
  SELECT COALESCE(max(cost_sequence), 0) INTO v_prev FROM job_cost_events WHERE company_id = NEW.company_id AND job_id = NEW.job_id;
  IF NEW.cost_sequence <> v_prev + 1 THEN
   RAISE EXCEPTION 'Job % cost sequence must follow % (got %)', NEW.job_id, v_prev, NEW.cost_sequence USING ERRCODE = '23514';
  END IF;
 ELSIF TG_TABLE_NAME = 'job_labour_sources' THEN
  IF NOT EXISTS (SELECT 1 FROM job_activities WHERE company_id = NEW.company_id AND job_id = NEW.job_id AND id = NEW.activity_id AND kind = 'DEFAULT') THEN
   RAISE EXCEPTION 'Job % labour must be allocated to its DEFAULT activity', NEW.job_id USING ERRCODE = '23514';
  END IF;
  SELECT COALESCE(max(source_no), 0) INTO v_prev FROM job_labour_sources WHERE company_id = NEW.company_id AND job_id = NEW.job_id;
  IF NEW.source_no <> v_prev + 1 THEN
   RAISE EXCEPTION 'Job % labour source number must follow %', NEW.job_id, v_prev USING ERRCODE = '23514';
  END IF;
 ELSIF TG_TABLE_NAME = 'job_labour_revisions' THEN
  IF NEW.kind <> 'VOID' THEN
   SELECT base_currency_id INTO v_base FROM companies WHERE id = NEW.company_id;
   IF v_base IS NULL OR NEW.currency_id <> v_base THEN
    RAISE EXCEPTION 'Job % labour cost must be in the company base currency', NEW.job_id USING ERRCODE = '23514';
   END IF;
  END IF;
  IF NEW.predecessor_id IS NOT NULL THEN
   SELECT * INTO pv FROM job_labour_revisions WHERE company_id = NEW.company_id AND source_id = NEW.source_id AND id = NEW.predecessor_id;
   IF pv.revision_no <> NEW.revision_no - 1 THEN
    RAISE EXCEPTION 'Labour revision % must follow its immediate predecessor', NEW.revision_no USING ERRCODE = '23514';
   END IF;
   IF pv.kind = 'VOID' AND EXISTS (SELECT 1 FROM job_labour_recognitions WHERE company_id = pv.company_id AND revision_id = pv.id) THEN
    RAISE EXCEPTION 'A labour source whose void is recognised takes no further revision' USING ERRCODE = '23514';
   END IF;
  END IF;
 ELSIF TG_TABLE_NAME = 'job_labour_recognitions' THEN
  SELECT * INTO rv FROM job_labour_revisions WHERE company_id = NEW.company_id AND source_id = NEW.source_id AND id = NEW.revision_id;
  IF NOT FOUND OR rv.fingerprint <> NEW.revision_fingerprint THEN
   RAISE EXCEPTION 'A labour recognition must name the exact revision it recognises' USING ERRCODE = '23514';
  END IF;
  IF EXISTS (SELECT 1 FROM job_labour_revisions WHERE company_id = NEW.company_id AND source_id = NEW.source_id AND revision_no > rv.revision_no) THEN
   RAISE EXCEPTION 'Only the latest labour revision can be recognised' USING ERRCODE = '23514';
  END IF;
  IF EXISTS (SELECT 1 FROM job_holds hd WHERE hd.company_id = NEW.company_id AND hd.job_id = NEW.job_id
    AND NOT EXISTS (SELECT 1 FROM job_hold_resolutions r WHERE r.company_id = hd.company_id AND r.hold_id = hd.id)) THEN
   RAISE EXCEPTION 'Job % has an open hold; labour cannot be recognised', NEW.job_id USING ERRCODE = '23514';
  END IF;
 END IF;
 RETURN NEW;
END \$\$;

-- COMMIT-time completeness, judged per cost event: exactly the children its operation names, all of its source and actor; every recognised non-VOID revision
-- has its one allocation equal to the revision's money; a recognition replacing an effective allocation supersedes it and carries the signed adjustment.
CREATE OR REPLACE FUNCTION job_labour_consistency_v1() RETURNS trigger LANGUAGE plpgsql AS \$\$
DECLARE
 v_event bigint;
 e job_cost_events%ROWTYPE;
 s job_labour_sources%ROWTYPE;
 v job_labour_revisions%ROWTYPE;
 r job_labour_recognitions%ROWTYPE;
 a job_labour_allocations%ROWTYPE;
 pr job_labour_recognitions%ROWTYPE;
 pa job_labour_allocations%ROWTYPE;
 d job_labour_adjustments%ROWTYPE;
 n_s int; n_v int; n_r int; n_a int; n_d int;
 v_kind text;
BEGIN
 IF TG_TABLE_NAME = 'job_cost_events' THEN
  v_event := NEW.id;
 ELSIF TG_TABLE_NAME IN ('job_labour_allocations', 'job_labour_adjustments') THEN
  SELECT cost_event_id INTO v_event FROM job_labour_recognitions WHERE company_id = NEW.company_id AND id = NEW.recognition_id;
 ELSE
  v_event := NEW.cost_event_id;
 END IF;
 SELECT * INTO e FROM job_cost_events WHERE company_id = NEW.company_id AND id = v_event;
 IF NOT FOUND THEN
  RAISE EXCEPTION 'Labour cost evidence names no cost event' USING ERRCODE = '23514';
 END IF;

 SELECT count(*) INTO n_s FROM job_labour_sources WHERE company_id = e.company_id AND cost_event_id = e.id;
 SELECT count(*) INTO n_v FROM job_labour_revisions WHERE company_id = e.company_id AND cost_event_id = e.id;
 SELECT count(*) INTO n_r FROM job_labour_recognitions WHERE company_id = e.company_id AND cost_event_id = e.id;
 IF (n_s, n_v, n_r) IS DISTINCT FROM (
   CASE WHEN e.operation IN ('RECORD', 'RECORD_RECOGNISE') THEN 1 ELSE 0 END,
   CASE WHEN e.operation = 'RECOGNISE' THEN 0 ELSE 1 END,
   CASE WHEN e.operation IN ('RECOGNISE', 'RECORD_RECOGNISE', 'CORRECT_RECOGNISE', 'VOID_RECOGNISE') THEN 1 ELSE 0 END) THEN
  RAISE EXCEPTION 'Cost event % (%) does not have exactly the labour evidence its operation names', e.cost_sequence, e.operation USING ERRCODE = '23514';
 END IF;

 IF n_s = 1 THEN
  SELECT * INTO s FROM job_labour_sources WHERE company_id = e.company_id AND cost_event_id = e.id;
  IF s.id <> e.source_id OR s.created_by <> e.actor_id THEN
   RAISE EXCEPTION 'Cost event % does not agree with the labour source it records', e.cost_sequence USING ERRCODE = '23514';
  END IF;
 END IF;
 IF n_v = 1 THEN
  SELECT * INTO v FROM job_labour_revisions WHERE company_id = e.company_id AND cost_event_id = e.id;
  v_kind := CASE WHEN e.operation LIKE 'RECORD%' THEN 'RECORD' WHEN e.operation LIKE 'CORRECT%' THEN 'CORRECT' ELSE 'VOID' END;
  IF v.source_id <> e.source_id OR v.declared_by <> e.actor_id OR v.kind <> v_kind THEN
   RAISE EXCEPTION 'Cost event % does not agree with the labour revision it writes', e.cost_sequence USING ERRCODE = '23514';
  END IF;
 END IF;
 IF n_r = 0 THEN
  RETURN NULL;
 END IF;

 SELECT * INTO r FROM job_labour_recognitions WHERE company_id = e.company_id AND cost_event_id = e.id;
 IF r.source_id <> e.source_id OR r.actor_id <> e.actor_id OR (n_v = 1 AND r.revision_id <> v.id) THEN
  RAISE EXCEPTION 'Cost event % does not agree with the labour recognition it writes', e.cost_sequence USING ERRCODE = '23514';
 END IF;
 SELECT * INTO v FROM job_labour_revisions WHERE company_id = r.company_id AND id = r.revision_id;
 SELECT * INTO s FROM job_labour_sources WHERE company_id = r.company_id AND id = r.source_id;

 -- The effective allocation this recognition replaces: that of the source's latest EARLIER recognised revision (none when that one was a void).
 SELECT p.* INTO pr FROM job_labour_recognitions p JOIN job_labour_revisions pv ON pv.company_id = p.company_id AND pv.id = p.revision_id
  WHERE p.company_id = r.company_id AND p.source_id = r.source_id AND pv.revision_no < v.revision_no ORDER BY pv.revision_no DESC LIMIT 1;
 IF pr.id IS NOT NULL THEN
  SELECT * INTO pa FROM job_labour_allocations WHERE company_id = pr.company_id AND recognition_id = pr.id;
 END IF;

 SELECT count(*) INTO n_a FROM job_labour_allocations WHERE company_id = r.company_id AND recognition_id = r.id;
 IF n_a <> (CASE WHEN v.kind = 'VOID' THEN 0 ELSE 1 END) THEN
  RAISE EXCEPTION 'A recognised labour revision must carry exactly its allocation (none for a void)' USING ERRCODE = '23514';
 END IF;
 IF n_a = 1 THEN
  SELECT * INTO a FROM job_labour_allocations WHERE company_id = r.company_id AND recognition_id = r.id;
  IF a.amount <> v.amount OR a.currency_id <> v.currency_id OR a.fx_rate <> v.fx_rate OR a.base_amount <> v.base_amount
   OR a.activity_id <> s.activity_id OR a.category <> s.category OR a.supersedes_id IS DISTINCT FROM pa.id THEN
   RAISE EXCEPTION 'A labour allocation must equal its recognised revision and supersede the value it replaces' USING ERRCODE = '23514';
  END IF;
 END IF;

 SELECT count(*) INTO n_d FROM job_labour_adjustments WHERE company_id = r.company_id AND recognition_id = r.id;
 IF n_d <> (CASE WHEN pa.id IS NULL THEN 0 ELSE 1 END) THEN
  RAISE EXCEPTION 'A recognition replacing an effective labour value must carry exactly one adjustment' USING ERRCODE = '23514';
 END IF;
 IF n_d = 1 THEN
  SELECT * INTO d FROM job_labour_adjustments WHERE company_id = r.company_id AND recognition_id = r.id;
  IF d.from_allocation_id <> pa.id OR d.to_allocation_id IS DISTINCT FROM a.id OR d.delta_base_amount <> COALESCE(a.base_amount, 0) - pa.base_amount THEN
   RAISE EXCEPTION 'A labour adjustment must be the exact signed difference between the values it bridges' USING ERRCODE = '23514';
  END IF;
 END IF;
 RETURN NULL;
END \$\$;

-- A Job is never closed with a known labour cost left unrecognised.
CREATE OR REPLACE FUNCTION job_labour_closeout_guard_v1() RETURNS trigger LANGUAGE plpgsql AS \$\$
BEGIN
 IF EXISTS (SELECT 1 FROM job_labour_sources s
   JOIN LATERAL (SELECT id FROM job_labour_revisions v WHERE v.company_id = s.company_id AND v.source_id = s.id ORDER BY v.revision_no DESC LIMIT 1) latest ON true
   WHERE s.company_id = NEW.company_id AND s.job_id = NEW.job_id
   AND NOT EXISTS (SELECT 1 FROM job_labour_recognitions r WHERE r.company_id = s.company_id AND r.revision_id = latest.id)) THEN
  RAISE EXCEPTION 'Job % has labour cost recorded but not recognised and cannot be closed', NEW.job_id USING ERRCODE = '23514';
 END IF;
 RETURN NULL;
END \$\$;
CREATE CONSTRAINT TRIGGER job_closeouts_labour_pending AFTER INSERT ON job_closeouts DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION job_labour_closeout_guard_v1();

{$guards}
{$consistency}
SQL;
    }
};
