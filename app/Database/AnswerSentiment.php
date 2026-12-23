<?php

namespace App\Database;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Контракт миграций PostgreSQL 17. Один исполнитель, без параллельного изменения схемы. */
final class AnswerSentiment
{
    /** Отсутствие обоих объектов допустимо только при первом расширении. */
    public static function column(bool $optional = false): bool
    {
        $state = DB::selectOne(<<<'SQL'
            SELECT a.attnum, c.oid, a.atttypid='smallint'::regtype AND NOT a.attnotnull
                AND NOT a.atthasdef AND NOT a.atthasmissing AND c.contype='c'
                AND NOT c.connoinherit AND c.conkey=ARRAY[a.attnum]
                AND pg_get_expr(c.conbin,c.conrelid) = '(sentiment = ANY (ARRAY[''-1''::integer, 0, 1]))' AS matches
            FROM pg_class t
            LEFT JOIN pg_attribute a ON a.attrelid=t.oid AND a.attname='sentiment' AND NOT a.attisdropped
            LEFT JOIN pg_constraint c ON c.conrelid=t.oid AND c.conname='answers_sentiment_check'
            WHERE t.oid='public.answers'::regclass
            SQL);
        if ($optional && !$state->attnum && !$state->oid) {
            return false;
        }
        if (!$state->matches) {
            throw new RuntimeException('answers_sentiment_check');
        }

        return true;
    }

    /** Каноническое определение включает метод, ключи и предикат. Чужой объект или INVALID требует разбора. */
    public static function index(): bool
    {
        $row = DB::selectOne(<<<'SQL'
            SELECT i.indisvalid AND i.indisready AND i.indislive AND i.indrelid='public.answers'::regclass
                AND pg_get_indexdef(i.indexrelid) =
                'CREATE INDEX answers_sentiment_idx ON public.answers USING btree (sentiment) WHERE (sentiment IS NOT NULL)' AS matches
            FROM pg_class t LEFT JOIN pg_index i ON i.indexrelid=t.oid
            WHERE t.oid=to_regclass('public.answers_sentiment_idx')
            SQL);
        if ($row && !$row->matches) {
            throw new RuntimeException('answers_sentiment_idx');
        }

        return $row !== null;
    }

    /** Настройки действуют только до закрытия отдельной сессии, в том числе при исключении. */
    public static function concurrent(bool $create): void
    {
        if (DB::transactionLevel() || DB::connection()->getPdo()->inTransaction()) {
            throw new RuntimeException('CONCURRENTLY');
        }
        self::column();
        if (self::index() === $create) {
            return;
        }
        $session = app('db.factory')->make(DB::connection()->getConfig());
        try {
            $session->unprepared("SET lock_timeout='10s'; SET statement_timeout='10min'");
            $session->unprepared($create
                ? 'CREATE INDEX CONCURRENTLY answers_sentiment_idx ON public.answers USING btree (sentiment) WHERE sentiment IS NOT NULL'
                : 'DROP INDEX CONCURRENTLY public.answers_sentiment_idx');
        } finally {
            $session->disconnect();
        }
    }

    /** Только один ALTER под сильной блокировкой. Каталог проверяется до открытия транзакции. */
    public static function alter(string $operation): void
    {
        DB::transaction(function () use ($operation) {
            DB::unprepared("SET LOCAL lock_timeout='250ms'; SET LOCAL statement_timeout='3s';
                ALTER TABLE public.answers ".$operation);
        });
    }
}
