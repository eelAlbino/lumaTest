<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Импорт хранит и результат регистрации, и точку возобновления. */
return new class extends Migration
{
    /** Составные ключи позволяют ссылаться на набор в рамках проекта. */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE prompt_imports (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                project_id bigint NOT NULL REFERENCES projects,
                idempotency_key varchar(128) COLLATE "C" NOT NULL,
                sha256 char(64) NOT NULL,
                size_bytes integer NOT NULL CHECK (size_bytes BETWEEN 0 AND 104857600),
                path text NOT NULL UNIQUE,
                status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','processing','ready','failed')),
                byte_offset integer NOT NULL DEFAULT 0 CHECK (byte_offset BETWEEN 0 AND size_bytes),
                imported_count integer NOT NULL DEFAULT 0 CHECK (imported_count >= 0),
                skipped_count integer NOT NULL DEFAULT 0 CHECK (skipped_count >= 0),
                failures integer NOT NULL DEFAULT 0 CHECK (failures >= 0),
                error_code text,
                error_line integer,
                next_dispatch_at timestamptz NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (project_id, idempotency_key),
                UNIQUE (project_id, id)
            );
            CREATE INDEX due_imports ON prompt_imports (next_dispatch_at, id)
                WHERE status IN ('pending','processing');

            CREATE TABLE prompts (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                import_id bigint NOT NULL REFERENCES prompt_imports,
                line_number integer NOT NULL CHECK (line_number > 0),
                content text NOT NULL,
                UNIQUE (import_id, line_number),
                UNIQUE (import_id, id)
            );
        SQL);
    }

    /** Зависимости следующих миграций должны быть сняты заранее. */
    public function down(): void
    {
        DB::statement('DROP TABLE prompts, prompt_imports');
    }
};
