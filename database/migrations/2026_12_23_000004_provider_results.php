<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Снимок и диагностика хранятся отдельно от успешного ответа. */
return new class extends Migration
{
    /** Значения по умолчанию сохраняют исполнимость снимков 031. */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE runs DROP CONSTRAINT runs_mode_check, ADD CHECK (mode IN ('offline','live'));
            ALTER TABLE run_providers DROP CONSTRAINT run_providers_synthetic_check,
                ADD CHECK (provider <> 'stub' OR synthetic),
                ADD max_tokens integer NOT NULL DEFAULT 512 CHECK (max_tokens BETWEEN 1 AND 65536),
                ADD connect_seconds integer NOT NULL DEFAULT 1 CHECK (connect_seconds BETWEEN 1 AND timeout_seconds),
                ADD stub_mode text NOT NULL DEFAULT 'demo' CHECK (stub_mode IN ('demo','random'));
            ALTER TABLE run_attempts ADD http_status integer, ADD error_code text, ADD error_class text,
                ADD retry_after_seconds bigint, ADD request_id text, ADD response_id text,
                ADD actual_model text, ADD usage jsonb;
            ALTER TABLE answers DROP CONSTRAINT answers_synthetic_check,
                ADD messages jsonb, ADD sources jsonb;
            UPDATE answers SET messages=jsonb_build_array(content),sources='[]';
            ALTER TABLE answers ALTER messages SET NOT NULL, ALTER sources SET NOT NULL;
            SQL);
    }

    /** Откат на данных live намеренно остановит ограничение 031. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE runs DROP CONSTRAINT runs_mode_check, ADD CHECK (mode='offline');
            ALTER TABLE run_providers DROP CONSTRAINT run_providers_check, ADD CHECK (synthetic),
                DROP max_tokens, DROP connect_seconds, DROP stub_mode;
            ALTER TABLE run_attempts DROP http_status, DROP error_code, DROP error_class,
                DROP retry_after_seconds, DROP request_id, DROP response_id, DROP actual_model, DROP usage;
            ALTER TABLE answers ADD CHECK (synthetic), DROP messages, DROP sources;
            SQL);
    }
};
