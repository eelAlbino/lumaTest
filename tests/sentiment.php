<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Проверка схемы без тестовой транзакции. База должна быть новой для каждого запуска. */
function verifySchema(bool $ok, string $step): void
{
    if (!$ok) {
        throw new RuntimeException($step);
    }
}

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
restore_exception_handler();
verifySchema(DB::scalar('select current_database()') === 'luma_sentiment_ci'
    && DB::scalar("select to_regclass('public.projects')") === null, 'database');

$base = glob('database/migrations/2026_12_*_00000[1-7]_*.php');
$steps = glob('database/migrations/*_sentiment.php');
verifySchema(Artisan::call('migrate', ['--path'=>$base,'--force'=>true]) === 0, 'base');
DB::unprepared(strtr(file_get_contents(__DIR__.'/fixtures/sentiment.sql'), [':total'=>6,':initial'=>1]));
verifySchema(count($steps) === 3, 'steps');
foreach ($steps as $i=>$path) {
    // Имитируем завершение DDL до записи Laravel. Повтор не должен заменить объект.
    $migration = require $path;
    $migration->up();
    $oid = DB::scalar("select to_regclass('public.answers_sentiment_idx')::oid");
    verifySchema(!DB::table('migrations')->where('migration',basename($path,'.php'))->exists(), 'gap');
    verifySchema(Artisan::call('migrate', ['--path'=>$path,'--force'=>true]) === 0, $path);
    verifySchema(DB::table('migrations')->where('migration',basename($path,'.php'))->count() === 1, 'journal');
    verifySchema(DB::scalar("select convalidated from pg_constraint where conrelid='answers'::regclass
        and conname='answers_sentiment_check'") === ($i === 2), 'validation');
    verifySchema(($oid !== null) === ($i > 0) && DB::scalar("select to_regclass('public.answers_sentiment_idx')::oid") === $oid, 'index');
    if ($i === 0) {
        DB::statement('alter table answers alter column sentiment set default 0');
        try {
            $migration->up();
            verifySchema(false, 'default');
        } catch (RuntimeException $error) {
            verifySchema($error->getMessage() === 'answers_sentiment_check', 'default');
        }
        DB::statement('alter table answers alter column sentiment drop default');
        DB::statement('create index answers_sentiment_idx on answers(content)');
        try {
            (require $steps[1])->up();
            verifySchema(false, 'collision');
        } catch (RuntimeException $error) {
            verifySchema($error->getMessage() === 'answers_sentiment_idx', 'collision');
        }
        DB::statement('drop index answers_sentiment_idx');
        try {
            DB::statement('update answers set sentiment=2');
            verifySchema(false, 'not valid');
        } catch (PDOException $error) {
            verifySchema($error->getCode() === '23514', 'check');
        }
    }
}
verifySchema(DB::scalar("select count(*) from pg_attribute where attrelid='public.answers'::regclass
    and attname='sentiment' and atttypid='smallint'::regtype and not attnotnull and not atthasdef") === 1,
    'answers.sentiment');
verifySchema(DB::scalar("select content from answers where run_request_id=1 and sentiment is null") === 'probe-1','history');
foreach ([2=>null,3=>-1,4=>0,5=>1,6=>2] as $id=>$value) {
    try {
        DB::insert("insert into answers(run_request_id,content,synthetic,messages,sources,sentiment)
            values (?,'new',true,'[]','[]',?)", [$id,$value]);
        verifySchema($value !== 2, 'invalid');
    } catch (PDOException $error) {
        verifySchema($value === 2 && $error->getCode() === '23514', $error->getMessage());
    }
}
foreach (array_reverse($steps) as $path) {
    verifySchema(Artisan::call('migrate:rollback', ['--path'=>[$path],'--step'=>1,'--force'=>true]) === 0, 'down');
    verifySchema(!DB::table('migrations')->where('migration',basename($path,'.php'))->exists(), 'down journal');
    if ($path === $steps[2]) {
        verifySchema(DB::scalar("select convalidated from pg_constraint where conrelid='answers'::regclass
            and conname='answers_sentiment_check'") === false, 'not valid');
    }
    if ($path === $steps[1]) {
        verifySchema(DB::scalar("select to_regclass('public.answers_sentiment_idx')") === null, 'drop index');
    }
}
verifySchema(!DB::getSchemaBuilder()->hasColumn('answers','sentiment'), 'drop');
verifySchema(Artisan::call('migrate', ['--path'=>$steps,'--force'=>true]) === 0, 'up');
verifySchema(DB::scalar('select count(*) from answers where sentiment is null') === 5, 'restore');
echo "OK\n";
