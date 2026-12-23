<?php

use App\Database\AnswerSentiment;
use Illuminate\Database\Migrations\Migration;

/** Частичный индекс только для оценённых ответов. */
return new class extends Migration
{
    public $withinTransaction = false;

    /** Допускает повтор после потери подтверждения до записи в журнал. */
    public function up(): void
    {
        AnswerSentiment::concurrent(true);
    }

    /** Удаляет проверенный индекс вне транзакции. */
    public function down(): void
    {
        AnswerSentiment::concurrent(false);
    }
};
