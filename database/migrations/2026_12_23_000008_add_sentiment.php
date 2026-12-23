<?php

use App\Database\AnswerSentiment;
use Illuminate\Database\Migrations\Migration;

/** Расширение без перезаписи истории. */
return new class extends Migration
{
    public $withinTransaction = false;

    /** Допускает повтор после потери подтверждения до записи в журнал. */
    public function up(): void
    {
        if (!AnswerSentiment::column(true)) {
            if (AnswerSentiment::index()) {
                throw new RuntimeException('answers_sentiment_idx');
            }
            AnswerSentiment::alter('ADD COLUMN sentiment smallint NULL,
                ADD CONSTRAINT answers_sentiment_check CHECK (sentiment IN (-1,0,1)) NOT VALID');
        }
    }

    /** Уничтожает оценки. Только для одноразовой базы. */
    public function down(): void
    {
        AnswerSentiment::column();
        if (AnswerSentiment::index()) {
            throw new RuntimeException('answers_sentiment_idx');
        }
        AnswerSentiment::alter('DROP CONSTRAINT answers_sentiment_check, DROP COLUMN sentiment');
    }
};
