<?php

namespace App\Console\Commands;

use App\Database\AnswerSentiment;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Одноразовая проверка локальной БД Compose. Существующую схему меняет только оператор. */
final class InitializeDemo extends Command
{
    protected $signature = 'demo:init';

    /** Миграции выполняются вне общей транзакции из-за CREATE INDEX CONCURRENTLY. */
    public function handle(Migrator $migrator): int
    {
        try {
            // Сессионная блокировка живёт до выхода процесса. Не ждём другой запуск.
            $state = DB::selectOne(<<<'SQL'
                SELECT current_database() AS name, pg_try_advisory_lock(37001) AS locked,
                    NOT EXISTS (
                        SELECT FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
                        WHERE n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
                    ) AS empty
                SQL);
            if ($state->name === 'luma' && $state->locked
                && (!$state->empty || $this->call('migrate', ['--force' => true]) === self::SUCCESS)
                && $this->current($migrator)) {
                return self::SUCCESS;
            }
        } catch (Throwable $error) {
            // Не печатаем строку подключения и SQL с параметрами.
            $this->error($error::class);
        }

        $this->error((require resource_path('diagnostics.ru.php'))['init']);

        return self::FAILURE;
    }

    /** Журнал не обнаружит ручное удаление таблицы или незавершённое восстановление индекса. */
    private function current(Migrator $migrator): bool
    {
        $expected = array_keys($migrator->getMigrationFiles(database_path('migrations')));
        $actual = DB::table('public.migrations')->orderBy('migration')->pluck('migration')->all();
        if (!$expected || $actual !== $expected) {
            return false;
        }

        // PostgreSQL проверяет имена столбцов без чтения строк.
        foreach ([
            'projects' => 'id,created_at,updated_at',
            'project_brands' => 'id,project_id,role,domain',
            'brand_names' => 'id,project_id,brand_id,display_name,name_key,is_primary',
            'prompt_imports' => 'id,project_id,idempotency_key,sha256,size_bytes,path,status,byte_offset,imported_count,
                skipped_count,failures,error_code,error_line,next_dispatch_at,created_at,updated_at',
            'prompts' => 'id,import_id,line_number,content',
            'runs' => 'id,project_id,import_id,idempotency_key,mode,expected,created_at,live_limit,first_used,retry_used',
            'run_providers' => 'run_id,position,provider,model,synthetic,timeout_seconds,max_tokens,connect_seconds,stub_mode,scope',
            'run_requests' => 'id,run_id,import_id,prompt_id,provider,status,owner,lease_until,first_reserved_at,
                next_dispatch_at,attempt_no,error_code,rate_errors,server_errors,not_before,wait_reason,stop_reason',
            'run_attempts' => 'run_request_id,attempt_no,started_at,finished_at,duration_ms,outcome,http_status,error_code,
                error_class,retry_after_seconds,request_id,response_id,actual_model,usage,scope,admitted_at',
            'answers' => 'run_request_id,content,synthetic,created_at,messages,sources,parser_version,parsed_at,parse_error,parse_attempt_version',
            'failed_jobs' => 'id,uuid,connection,queue,payload,exception,failed_at',
            'quota_groups' => 'scope,paused_until,blocked,unlocked_at,unlock_reason',
            'answer_mentions' => 'run_request_id,brand_id,brand_name_id,host',
            'answer_sources' => 'run_request_id,url,url_hash,host,brand_id,origin',
        ] as $table => $columns) {
            DB::select("SELECT $columns FROM public.$table LIMIT 0");
        }

        return AnswerSentiment::column() && AnswerSentiment::index()
            && DB::table('pg_constraint')->whereRaw("conrelid='public.answers'::regclass")
                ->where('conname', 'answers_sentiment_check')->where('convalidated', true)->exists();
    }
}
