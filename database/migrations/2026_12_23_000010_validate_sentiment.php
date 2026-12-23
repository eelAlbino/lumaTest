<?php

use App\Database\AnswerSentiment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Отдельный проход по истории после завершения сборки индекса. */
return new class extends Migration
{
    public $withinTransaction = false;

    /** Допускает повтор после потери подтверждения до записи в журнал. */
    public function up(): void
    {
        AnswerSentiment::column();
        if (!AnswerSentiment::index()) {
            throw new RuntimeException('answers_sentiment_idx');
        }
        DB::transaction(function () {
            DB::unprepared("SET LOCAL lock_timeout='2s'; SET LOCAL statement_timeout='10min';
                ALTER TABLE public.answers VALIDATE CONSTRAINT answers_sentiment_check");
        });
    }

    /** Возвращает NOT VALID без окна для некорректных записей. */
    public function down(): void
    {
        AnswerSentiment::column();
        AnswerSentiment::alter('DROP CONSTRAINT answers_sentiment_check,
            ADD CONSTRAINT answers_sentiment_check CHECK (sentiment IN (-1,0,1)) NOT VALID');
    }
};
