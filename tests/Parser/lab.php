<?php

/**
 * Режим parser ручного стенда provider-lab с подменённым HTTP. В weather остаются
 * источники без упоминаний. В mixed два процесса обновляют факты без частичного
 * результата для читателя. В crash восстанавливаем разбор без новой генерации.
 * Отдельно проверяем обработку 500 синтетических ответов и измеряем SQL.
 */

use App\Projects\Dictionary;
use App\Runs\ExecuteRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;

// Вход только из provider-lab.php в luma_test с подменой HTTP и отдельной очередью.
config(['runs.mode'=>'live','runs.provider'=>'openai','runs.limit'=>3]);
$data = json_decode(file_get_contents(__DIR__.'/projects.json'),true,flags:JSON_THROW_ON_ERROR);
foreach ($data['projects']['air']['participants'] as $p) {
    $id = DB::scalar('INSERT INTO project_brands(project_id,role,domain) VALUES (?,?,?) RETURNING id',
        [$project,$p['id']==='north' ? 'brand' : 'competitor',$p['domain']]);
    foreach ([$p['name'], ...$p['aliases']] as $i=>$name) {
        DB::table('brand_names')->insert(Dictionary::name($name)+['project_id'=>$project,'brand_id'=>$id,'is_primary'=>$i===0]);
    }
}
foreach (['weather','mixed','crash'] as $case) {
    $run = $post($case,202);
    $ids = DB::table('run_requests')->where('run_id',$run)->where('provider','openai')->orderBy('id')->pluck('id');
    $queue = uniqid('parser');
    foreach ($ids->take($case==='crash' ? 1 : 3) as $id) {
        Queue::pushOn($queue,new ExecuteRequest($id,1));
    }
    $worker = new Process([PHP_BINARY,dirname(__DIR__).'/provider-lab.php','live',$queue,$case]);
    checkLab($worker->run()===($case==='crash' ? 77 : 0));
    $answers = DB::table('answers')->whereIn('run_request_id',$ids);
    $facts = DB::table('answer_mentions')->whereIn('run_request_id',$ids);
    $sources = DB::table('answer_sources')->whereIn('run_request_id',$ids);
    $ready = fn () => (clone $answers)->whereNotNull('parsed_at')->count();
    echo "$case run=$run ready=".$ready()." mentions=".$facts->count()." sources=".$sources->count().PHP_EOL;
    if ($case==='weather') {
        checkLab($ready()===3 && $facts->count()===0 && $sources->count()===6);
        continue;
    }
    // Независимое наблюдение за отправками, снимком, исходными данными и стоимостью.
    $snapshot = fn () => json_encode([
        DB::table('provider_calls')->where('id','>',$start)->count(),
        DB::table('runs')->find($run),
        DB::table('run_attempts')->whereIn('run_request_id',$ids)->orderBy('run_request_id')->get(),
        (clone $answers)->orderBy('run_request_id')->get(['content','sources','messages','synthetic','created_at']),
    ],JSON_THROW_ON_ERROR);
    $before = $snapshot();
    if ($case==='crash') {
        checkLab($ready()===0 && $answers->count()===1);
        checkLab(Artisan::call('answers:parse',['run'=>$run])===0);
        checkLab($ready()===1 && $facts->count()===1 && $snapshot()===$before);
        continue;
    }
    $verify = function () use ($facts,$sources,$ready) {
        checkLab($ready()===3 && $facts->count()===6 && $sources->count()===12);
        $names = (clone $facts)->join('brand_names as n','n.id','=','brand_name_id');
        checkLab((clone $names)->where('n.is_primary',true)->where('host','sales.sever-veter.ru')->count()===3);
        checkLab((clone $names)->where('n.is_primary',false)->where('host','yug.example')->count()===3);
        foreach (['both'=>3,'text'=>6,'metadata'=>3] as $origin=>$count) {
            checkLab((clone $sources)->where('origin',$origin)->count()===$count);
        }
    };
    $verify();
    // Обе команды должны дождаться одной блокировки. Читатель видит целый старый набор.
    DB::beginTransaction();
    try {
        DB::table('answers')->where('run_request_id',$ids[0])->lockForUpdate()->first();
        $jobs = [];
        foreach ([1,2] as $n) {
            $job = new Process([PHP_BINARY,'tools/start.php','php','artisan','answers:parse',(string)$run,'--force']);
            $job->start();
            $jobs[] = $job;
        }
        for ($i=0; $i<100; $i++) {
            $waiting = DB::scalar("SELECT count(*) FROM pg_stat_activity WHERE datname=current_database()
                AND wait_event_type='Lock' AND query ILIKE '%answers%for update%'");
            if ($waiting>=2) {
                break;
            }
            DB::statement('SELECT pg_stat_clear_snapshot()');
            usleep(100000);
        }
        checkLab($waiting>=2);
        // Независимое соединение читает данные между DELETE и откатом.
        DB::table('answer_mentions')->where('run_request_id',$ids[0])->delete();
        config(['database.connections.reader'=>config('database.connections.pgsql')]);
        checkLab(DB::connection('reader')->scalar("SELECT count(*) FROM answers a
            JOIN answer_mentions m USING(run_request_id) JOIN answer_sources s USING(run_request_id)
            WHERE a.run_request_id=? AND a.parsed_at IS NOT NULL",[$ids[0]])===8);
    } finally {
        DB::rollBack();
    }
    foreach ($jobs as $job) {
        checkLab($job->wait()===0);
    }
    $verify();
    checkLab($before===$snapshot());
}
checkLab(DB::table('provider_calls')->where('id','>',$start)->count()===7);
echo "calls=7 concurrent=2 recovered=1\n";

// Массовый опыт на отдельных синтетических строках, без заданий и запросов HTTP.
config(['runs.mode'=>'offline']);
$importId = DB::scalar("insert into prompt_imports(project_id,idempotency_key,path,size_bytes,sha256,status,imported_count,next_dispatch_at)
    values (?,?,?,500,'a','ready',250,now()) returning id",[$project,uniqid(),uniqid()]);
DB::insert("insert into prompts(import_id,line_number,content) select ?,i,'demo' from generate_series(1,250) i",[$importId]);
[$bulk] = app(\App\Runs\RegisterRun::class)($project,$importId,'bulk');
$sample = json_decode(file_get_contents(__DIR__.'/wire.json'),true,flags:JSON_THROW_ON_ERROR);
DB::insert("INSERT INTO answers(run_request_id,content,synthetic,messages,sources)
    SELECT id,?,true,?::jsonb,?::jsonb FROM run_requests WHERE run_id=?",
    [$sample['mixed'],json_encode([$sample['mixed']]),json_encode($sample['links']),$bulk]);
$count = $ms = 0;
DB::listen(function ($event) use (&$count,&$ms) {
    $count++;
    $ms += $event->time;
});
$startTime = hrtime(true);
checkLab(Artisan::call('answers:parse',['run'=>$bulk,'--force'=>true])===0);
printf("bulk=%d seconds=%.3f queries=%d sql_ms=%.2f\n",$bulk,(hrtime(true)-$startTime)/1e9,$count,$ms);
checkLab(DB::scalar('SELECT count(*) FROM answers a JOIN run_requests q ON q.id=a.run_request_id
    WHERE q.run_id=? AND parsed_at IS NOT NULL',[$bulk])===500);
