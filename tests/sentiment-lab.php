<?php

use App\Database\AnswerSentiment;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/** Останавливаем опыт на первой потере данных или превышении бюджета. */
function checkLab(bool $ok, string $step): void
{
    if (!$ok) {
        throw new RuntimeException($step);
    }
}

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
restore_exception_handler();
$pdo = DB::connection()->getPdo();
checkLab(getenv('DB_HOST') === 'db' && preg_match('/^luma036_lab[0-9]*$/D',getenv('DB_DATABASE'))
    && DB::scalar('select current_database()') === getenv('DB_DATABASE')
    && DB::scalar("select to_regclass('public.migrations')") === null, 'database');
$base = glob('database/migrations/2026_12_*_00000[1-7]_*.php');
$app->make(Kernel::class)->call('migrate',['--path'=>$base,'--force'=>true]);
DB::unprepared(strtr(file_get_contents(__DIR__.'/fixtures/sentiment.sql'), [':total'=>60000,':initial'=>50000]));
$node = DB::scalar("select pg_relation_filenode('answers')");
echo DB::scalar("select version()||' bytes='||pg_total_relation_size('answers')")." node=$node\n";
$block = app('db.factory')->make(DB::connection()->getConfig())->getPdo();
$write = $pdo->prepare("insert into answers(run_request_id,content,synthetic,messages,sources)
    values (?, ?,true,jsonb_build_array(?::text),'[]') returning run_request_id");
$read = $pdo->prepare('select a.content from answers a join run_requests q on q.id=a.run_request_id where q.run_id=1 and q.id=?');
$star = $pdo->prepare('select a.* from answers a where run_request_id=1');
$star->execute();
$star->fetchAll();
$id = 50000;
$paths = glob('database/migrations/*_sentiment.php');
foreach (['conflict'=>0,'expand'=>0,'cancel'=>1,'build'=>1,'validate'=>2] as $stage=>$i) {
    $fail = ['conflict'=>'55P03','cancel'=>'57014'][$stage] ?? null;
    if (in_array($stage,['conflict','cancel','build'])) {
        $block->beginTransaction();
        $block->exec($i ? 'lock answers in row exclusive mode' : 'lock answers in access share mode');
    }
    $process = new Process(['php','artisan','migrate','--force','--path='.$paths[$i]],null,
        ['PGAPPNAME'=>'sentiment_lab_'.$stage,'PGOPTIONS'=>'-c log_min_duration_statement=0','LOG_CHANNEL'=>'null']);
    $process->start();
    $times = [[],[],[]];
    $seen = null;
    $during = 0;
    $cancelled = false;
    $start = hrtime(true);
    while ($process->isRunning()) {
        $process->checkTimeout();
        $active = DB::selectOne("select pid,wait_event_type,extract(epoch from clock_timestamp()-query_start)*1000 ms
            from pg_stat_activity where datname=current_database() and application_name=? and state='active'
            and query ~* '(ALTER TABLE public.answers|CREATE INDEX CONCURRENTLY answers_sentiment_idx)'",
            ['sentiment_lab_'.$stage]);
        if ($active) {
            $seen ??= hrtime(true);
            if ($stage === 'cancel' && !$cancelled) {
                $progress = DB::selectOne("select phase,indisready,indisvalid,indislive from pg_stat_progress_create_index
                    join pg_index on indexrelid=index_relid where pid=? and index_relid=to_regclass('public.answers_sentiment_idx')",
                    [$active->pid]);
                if ($progress && str_starts_with($progress->phase,'waiting for writers')) {
                    echo json_encode($progress)."\n";
                    $cancelled = DB::scalar('select pg_cancel_backend(?)',[$active->pid]);
                }
            }
            if ($stage === 'build' && $block->inTransaction() && hrtime(true)-$seen > 100000000) {
                $block->commit();
            }
            $during++;
        }
        $t = hrtime(true);
        $id++;
        $write->execute([$id,"probe-$id","probe-$id"]);
        checkLab($write->fetchColumn() === $id,'id');
        $mid = hrtime(true);
        $read->execute([$id]);
        checkLab($read->fetchColumn() === "probe-$id",'content');
        $end = hrtime(true);
        checkLab(max($mid-$t,$end-$mid)<1000000000,'latency');
        $times[0][] = ($mid-$t)/1e6;
        $times[1][] = ($end-$mid)/1e6;
        // Как в парсере, новый объект запроса на каждый вызов.
        checkLab(DB::selectOne('select a.* from answers a where run_request_id=?',[$id])->content === "probe-$id",'star');
        $times[2][] = (hrtime(true)-$end)/1e6;
        checkLab(end($times[2]) < 1000,'star latency');
        usleep(1000);
    }
    if ($block->inTransaction()) {
        $block->rollBack();
    }
    $out = $process->getOutput().$process->getErrorOutput();
    echo "$stage ".round((hrtime(true)-$start)/1e6,2)." ms pairs=".count($times[0])." observed=$during ";
    foreach ($times as $samples) {
        sort($samples);
        printf("%.2f/%.2f ",$samples[(int)(count($samples)*0.95)],max($samples));
    }
    echo ($fail ?? 'OK')."\n";
    checkLab($fail ? !$process->isSuccessful() && str_contains($out,$fail) : $process->isSuccessful(),$out);
    checkLab(DB::table('migrations')->where('migration',basename($paths[$i],'.php'))->exists() === !$fail,'journal');
    if ($stage === 'conflict') {
        checkLab(!AnswerSentiment::column(true),'rollback');
    }
    if ($stage === 'expand') {
        try {
            $star->execute();
            checkLab(false,'cached star');
        } catch (PDOException $e) {
            checkLab($e->getCode() === '0A000','cached plan');
            echo "cached * 0A000\n";
        }
    }
    if ($stage === 'cancel') {
        $bad = DB::selectOne("select indisready,indisvalid,indislive,pg_get_indexdef(indexrelid) def
            from pg_index where indexrelid='public.answers_sentiment_idx'::regclass");
        echo json_encode($bad)."\n";
        checkLab($cancelled && !$bad->indisvalid && $bad->indislive &&
            $bad->def === 'CREATE INDEX answers_sentiment_idx ON public.answers USING btree (sentiment) WHERE (sentiment IS NOT NULL)'
            && !DB::scalar("select exists(select from pg_stat_progress_create_index where relid='public.answers'::regclass)"),'invalid');
        DB::unprepared('DROP INDEX CONCURRENTLY public.answers_sentiment_idx');
    }
    if ($stage === 'build') {
        checkLab($during > 0 && !$block->inTransaction(), 'overlap');
        checkLab(AnswerSentiment::index(), 'build');

        AnswerSentiment::concurrent(false);
        checkLab(!AnswerSentiment::index(),'lost');
        AnswerSentiment::concurrent(true);
        checkLab(AnswerSentiment::index(),'repair');
        echo "repair OK\n";
    }
    if ($stage === 'validate') {
        // На одноразовой базе возвращаем третий этап, затем выполняем DDL без журнала.
        $kernel = $app->make(Kernel::class);
        $options = ['--path'=>[$paths[2]],'--force'=>true];
        checkLab($kernel->call('migrate:rollback',$options + ['--step'=>1]) === 0,'undo validation');
        (require $paths[2])->up();
        $constraint = "select oid from pg_constraint where conrelid='answers'::regclass
            and conname='answers_sentiment_check' and convalidated";
        $oid = DB::scalar($constraint);
        checkLab($oid && !DB::table('migrations')->where('migration',basename($paths[2],'.php'))->exists(),'gap');
        checkLab($kernel->call('migrate',$options) === 0 && DB::scalar($constraint) === $oid
            && DB::table('migrations')->where('migration',basename($paths[2],'.php'))->count() === 1,'repeat');
        echo "gap OK oid=$oid\n";
    }
}
checkLab($node === DB::scalar("select pg_relation_filenode('answers')") && DB::scalar("select count(*) from answers
    where run_request_id between 1 and ? and content='probe-'||run_request_id and synthetic
    and messages=jsonb_build_array(content) and sources='[]' and sentiment is null",[$id]) === $id
    && DB::table('answers')->count() === $id && DB::scalar("select convalidated from pg_constraint
    where conrelid='answers'::regclass and conname='answers_sentiment_check'"),'final');
echo "OK $id node=$node\n";
