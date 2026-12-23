<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Стабильная область на позицию, журнал допусков и два независимых резерва. */
return new class extends Migration
{
    /** Старые автономные замеры получают стандартную группу. */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE quota_groups(scope text PRIMARY KEY, paused_until timestamptz, blocked text, unlocked_at timestamptz, unlock_reason text);
            ALTER TABLE runs ADD live_limit integer NOT NULL DEFAULT 0,
                ADD first_used integer NOT NULL DEFAULT 0, ADD retry_used integer NOT NULL DEFAULT 0;
            ALTER TABLE run_providers ADD scope text;
            UPDATE run_providers s SET scope=r.mode||':'||provider||':default' FROM runs r WHERE r.id=s.run_id;
            INSERT INTO quota_groups SELECT DISTINCT scope FROM run_providers;
            ALTER TABLE run_providers ALTER scope SET NOT NULL, ADD FOREIGN KEY(scope) REFERENCES quota_groups;
            ALTER TABLE run_requests DROP CONSTRAINT run_requests_attempt_no_check, ADD CHECK(attempt_no BETWEEN 1 AND 10),
                ADD rate_errors integer NOT NULL DEFAULT 0, ADD server_errors integer NOT NULL DEFAULT 0,
                ADD not_before timestamptz NOT NULL DEFAULT now(), ADD wait_reason text, ADD stop_reason text;
            ALTER TABLE run_attempts DROP CONSTRAINT run_attempts_attempt_no_check, ADD CHECK(attempt_no BETWEEN 1 AND 10),
                ADD scope text, ADD admitted_at timestamptz NOT NULL DEFAULT clock_timestamp();
            CREATE INDEX quota_history ON run_attempts(scope,admitted_at DESC);
            SQL);
    }

    /** Старое ограничение запрещает откат при наличии повторных попыток. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE run_attempts DROP CONSTRAINT run_attempts_attempt_no_check, ADD CHECK(attempt_no=1),
                DROP scope, DROP admitted_at;
            ALTER TABLE run_requests DROP CONSTRAINT run_requests_attempt_no_check, ADD CHECK(attempt_no=1),
                DROP rate_errors, DROP server_errors, DROP not_before, DROP wait_reason, DROP stop_reason;
            ALTER TABLE run_providers DROP scope;
            ALTER TABLE runs DROP live_limit, DROP first_used, DROP retry_used;
            DROP TABLE quota_groups;
            SQL);
    }
};
