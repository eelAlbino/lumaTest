<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Снимок запуска, журнал потенциальных отправок и первичные ответы. */
return new class extends Migration
{
    /** Составные ссылки запрещают подмену импорта и позиции даже при прямой вставке. */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE runs (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                project_id bigint NOT NULL,
                import_id bigint NOT NULL,
                idempotency_key varchar(128) COLLATE "C" NOT NULL,
                mode text NOT NULL CHECK (mode='offline'),
                expected integer NOT NULL CHECK (expected>0 AND expected%2=0),
                created_at timestamptz NOT NULL DEFAULT now(),
                FOREIGN KEY (project_id,import_id) REFERENCES prompt_imports(project_id,id),
                UNIQUE (project_id,idempotency_key),
                UNIQUE (id,import_id)
            );
            CREATE TABLE run_providers (
                run_id bigint REFERENCES runs,
                position smallint NOT NULL CHECK (position IN (1,2)),
                provider text NOT NULL,
                model text NOT NULL,
                synthetic boolean NOT NULL CHECK (synthetic),
                timeout_seconds integer NOT NULL CHECK (timeout_seconds BETWEEN 1 AND 30),
                PRIMARY KEY (run_id,provider),
                UNIQUE (run_id,position)
            );
            CREATE TABLE run_requests (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                run_id bigint NOT NULL,
                import_id bigint NOT NULL,
                prompt_id bigint NOT NULL,
                provider text NOT NULL,
                status text NOT NULL DEFAULT 'pending'
                    CHECK (status IN ('pending','reserved','in_flight','succeeded','failed','unknown')),
                owner uuid,
                lease_until timestamptz,
                first_reserved_at timestamptz,
                next_dispatch_at timestamptz NOT NULL DEFAULT now(),
                attempt_no integer NOT NULL DEFAULT 1 CHECK (attempt_no=1),
                error_code text,
                CHECK ((status IN ('reserved','in_flight')) = (owner IS NOT NULL)),
                CHECK ((owner IS NULL) = (lease_until IS NULL)),
                FOREIGN KEY (run_id,import_id) REFERENCES runs(id,import_id),
                FOREIGN KEY (import_id,prompt_id) REFERENCES prompts(import_id,id),
                FOREIGN KEY (run_id,provider) REFERENCES run_providers(run_id,provider),
                UNIQUE (run_id,prompt_id,provider)
            );
            CREATE INDEX due_requests ON run_requests(next_dispatch_at,id) WHERE status='pending';
            CREATE INDEX expired_requests ON run_requests(lease_until,id) WHERE status IN ('reserved','in_flight');

            CREATE TABLE run_attempts (
                run_request_id bigint REFERENCES run_requests,
                attempt_no integer CHECK (attempt_no=1),
                started_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                finished_at timestamptz,
                duration_ms bigint CHECK (duration_ms>=0),
                outcome text CHECK (outcome IN ('succeeded','failed','unknown')),
                PRIMARY KEY (run_request_id,attempt_no)
            );
            CREATE TABLE answers (
                run_request_id bigint PRIMARY KEY REFERENCES run_requests,
                content text NOT NULL,
                synthetic boolean NOT NULL CHECK (synthetic),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp()
            );
        SQL);
    }

    /** Снимаем весь граф ссылок одним оператором. */
    public function down(): void
    {
        DB::statement('DROP TABLE answers, run_attempts, run_requests, run_providers, runs');
    }
};
