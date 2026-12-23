<?php

use App\Runs\Delivery;
use App\Runs\ExecuteRequest;
use App\Runs\Offline;
use App\Runs\RegisterRun;
use App\Runs\RunReport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

// Отдельный HTTP-процесс на 8035 читает ту же тестовую БД. Никаких внешних запросов.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (DB::scalar('select current_database()') !== 'luma_test' || config('runs.mode') !== 'offline') {
    exit(1);
}

/** Синтетический импорт, без чтения файла. */
function dataset(int $project,int $size): int
{
    $import = DB::scalar("insert into prompt_imports(project_id,idempotency_key,path,size_bytes,sha256,status,imported_count,next_dispatch_at)
        values (?,?,?,3,'a','ready',?,now()) returning id",[$project,uniqid(),uniqid(),$size]);
    DB::insert("insert into prompts(import_id,line_number,content) select ?,i,'Demo' from generate_series(1,?::int) i",[$import,$size]);
    return (new RegisterRun())($project,$import,uniqid())[0];
}

/** Сетевое чтение в отдельном процессе и соединении PostgreSQL. */
function readReport(int $project,int $run): array
{
    $url = "http://127.0.0.1:8035/api/projects/$project/runs/$run/report";
    return json_decode(file_get_contents($url),true,flags:JSON_THROW_ON_ERROR)['data'];
}

$project = DB::scalar('insert into projects default values returning id');
$brand = DB::scalar("insert into project_brands(project_id,role,domain) values (?,'brand','demo.example') returning id",[$project]);
DB::insert("insert into brand_names(project_id,brand_id,display_name,name_key,is_primary) values (?,?,'Demo','demo',true)",[$project,$brand]);
$small = dataset($project,3);
$phase = 'worker';
$seen = [];
// Обработчик останавливает писателя до возврата HTTP. Читатель не должен видеть незавершённую запись.
DB::listen(function ($event) use (&$phase,&$seen,$project,$small) {
    $query = strtolower(trim($event->sql));
    if (($phase==='worker' && str_starts_with($query,'insert into answers'))
        || ($phase==='parse' && str_starts_with($query,'delete from "answer_mentions"'))) {
        $report = readReport($project,$small);
        $seen[$phase][] = [$report['summary']['succeeded'],$report['summary']['analyzed'],$report['providers'][0]['brand_hits']];
    }
});
foreach (DB::table('run_requests')->where('run_id',$small)->orderBy('id')->pluck('id') as $id) {
    (new ExecuteRequest($id,1))->handle(new Delivery(),new Offline());
}
$phase = 'parse';
if (Artisan::call('answers:parse',['run'=>$small,'--force'=>true]) !== 0) {
    throw new RuntimeException('parse');
}
$phase = '';
echo json_encode($seen),PHP_EOL;
if (array_column($seen['worker'],0)!==range(0,5) || array_column($seen['worker'],1)!==range(0,5)
    || $seen['parse']!==array_fill(0,6,[6,6,3])) {
    throw new RuntimeException('snapshot');
}

$large = dataset($project,10001);
dataset($project,10001);
DB::update("update run_requests set status='succeeded',first_reserved_at=now() where run_id=?",[$large]);
DB::insert("insert into answers(run_request_id,content,synthetic,messages,sources,parsed_at,parser_version)
    select id,'Demo',true,'[\"Demo\"]','[]',now(),1 from run_requests where run_id=?",[$large]);
DB::insert("insert into answer_mentions(run_request_id,brand_id,host) select id,?,'demo.example' from run_requests where run_id=?",[$brand,$large]);
DB::insert("insert into answer_sources(run_request_id,url,host,origin)
    select id,'https://demo.example/'||i,'demo.example','text' from run_requests cross join generate_series(1,5) i where run_id=?",[$large]);
foreach (['run_requests','answers','answer_mentions','answer_sources','run_attempts'] as $table) {
    DB::statement("analyze $table");
}

foreach ([$small,$large] as $run) {
    $plan = DB::select('EXPLAIN (ANALYZE, BUFFERS) '.RunReport::SQL,[$project,$run,$run]);
    file_put_contents("/tmp/report-$run.txt",implode("\n",array_column($plan,'QUERY PLAN')));
    $sql = $http = [];
    readReport($project,$run);
    DB::enableQueryLog();
    memory_reset_peak_usage();
    for ($i=0;$i<21;$i++) {
        $start = hrtime(true);
        $report = readReport($project,$run);
        $http[] = (hrtime(true)-$start)/1e6;
        if ($run===$large && ($report['top_domains'][0]['answers']!==20002 || $report['summary']['analyzed']!==20002)) {
            throw new RuntimeException('count');
        }
        DB::flushQueryLog();
        (new RunReport())($project,$run);
        $queries = DB::getQueryLog();
        if (count($queries)!==1) {
            throw new RuntimeException('queries');
        }
        $sql[] = $queries[0]['time'];
    }
    DB::disableQueryLog();
    sort($sql);
    sort($http);
    echo json_encode(['run'=>$run,'sql_ms'=>[$sql[10],$sql[19]],'http_ms'=>[$http[10],$http[19]],
        'peak_bytes'=>memory_get_peak_usage(true)]),PHP_EOL;
}
