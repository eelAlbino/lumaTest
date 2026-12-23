<?php

/**
 * Ручной опыт в luma_test с двумя процессами и подменённым HTTP. При потере части
 * или всего ключа Redis журнал PostgreSQL не даёт превысить квоту. Другая группа
 * продолжает работу. Проверяем минуту, сутки со сдвигом истории и гонку за один повтор.
 * В режиме pause два одновременных 429 не должны сократить общую паузу.
 */

use App\Runs\ExecuteRequest;
use App\Runs\RegisterRun;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;

require __DIR__.'/../vendor/autoload.php';

if (getenv('DB_DATABASE')!=='luma_test' || PHP_SAPI!=='cli') {
    exit(2);
}
$_ENV['APP_KEY'] = file_get_contents('/run/luma/key');
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** Отдельная область на опыт. Только HTTP подменён, журнал ведётся вне Delivery. */
function configureLab(string $name,int $rpm,int $rpd): void
{
    config(['runs.mode'=>'live','runs.enabled'=>true,'runs.keys.openai'=>'probe-key','runs.limit'=>4,
        'runs.quotas.openai'=>['group'=>$name,'rpm'=>$rpm,'rpd'=>$rpd]]);
}

/** Ошибка указывает строку опыта. */
function ensureLab(bool $ok): void
{
    if (!$ok) {
        fwrite(STDERR,(string)debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,1)[0]['line']);
        exit(1);
    }
}

Http::preventStrayRequests();
if (isset($argv[1]) && $argv[1]!=='pause') {
    [, $name,$queue,$code] = $argv;
    configureLab($name,$code==='500' ? 100 : 2,$code==='500' ? 100 : 3);
    Http::fake(function ($request) use ($name,$code) {
        DB::insert('insert into quota_calls(scope,pid) values (?,?)',[$name,getmypid()]);
        if ($code==='429') {
            // Барьер держит оба fake-вызова до допуска второй пары.
            $end = microtime(true)+10;
            while (DB::table('quota_calls')->where('scope',$name)->count()<2) {
                ensureLab(microtime(true)<$end);
                usleep(20000);
            }
            $long = $request['input']==='item1';
            if (!$long) {
                usleep(500000);
            }
            return Http::response([],429,['Retry-After'=>$long ? '90' : '5']);
        }
        usleep(300000);
        return Http::response(file_get_contents(__DIR__.'/fixtures/openai.json'),(int)$code);
    });
    exit(Artisan::call('queue:work',['--queue'=>$queue,'--stop-when-empty'=>true,'--tries'=>1]));
}

/** Два настоящих процесса слушают разные очереди, даже если одна пара отложена. */
function wave(string $name,array $ids,int $attempt=1,int $status=200): void
{
    $jobs = [];
    foreach ($ids as $id) {
        $queue = uniqid('wave');
        Queue::pushOn($queue,new ExecuteRequest($id,$attempt));
        $jobs[] = new Process([PHP_BINARY,__FILE__,$name,$queue,$status]);
    }
    foreach ($jobs as $job) {
        $job->start();
    }
    foreach ($jobs as $job) {
        ensureLab($job->wait()===0);
    }
}

/** Новый проект из трёх строк для одной волны. */
function rowsLab(): array
{
    $project = DB::scalar('insert into projects default values returning id');
    $import = DB::scalar("insert into prompt_imports(project_id,idempotency_key,path,size_bytes,sha256,status,imported_count,next_dispatch_at)
        values (?,?,?,42,'a','ready',3,now()) returning id",[$project,uniqid(),uniqid()]);
    DB::insert("insert into prompts(import_id,line_number,content) select ?,i,'item'||i from generate_series(1,3) i",[$import]);
    [$run] = (new RegisterRun())($project,$import,'demo');
    return DB::table('run_requests')->where('run_id',$run)->where('provider','openai')->orderBy('id')->pluck('id')->all();
}

DB::statement('create table if not exists quota_calls(scope text,pid int,received timestamptz default clock_timestamp())');
if (($argv[1] ?? '')==='pause') {
    $name = uniqid('pause');
    configureLab($name,2,3);
    [$a,$b] = rowsLab();
    wave($name,[$a,$b],1,429);
    ensureLab(DB::scalar("select paused_until>now()+interval '70 seconds' from quota_groups where scope=?",["live:openai:$name"]));
    ensureLab(DB::scalar('select sum(rate_errors) from run_requests where id in (?,?)',[$a,$b])===2);
    echo "parallel pause OK\n";
    exit;
}
$name = uniqid('minute');
configureLab($name,2,3);
[$a,$c,$e] = rowsLab();
[$b,$d] = rowsLab();
$calls = DB::table('quota_calls')->where('scope',$name);
$key = "quota:live:openai:$name";
wave($name,[$a,$b]);
ensureLab((clone $calls)->distinct()->count('pid')===2);
wave($name,[$c]);
ensureLab($calls->count()===2 && Redis::ttl($key)>86000);
// Удаляем одну запись, затем весь ключ. Оба ложных разрешения должен отклонить SQL.
Redis::zremrangebyrank($key,0,0);
wave($name,[$d]);
ensureLab(Redis::zcard($key)===2 && $calls->count()===2);
Redis::del($key);
wave($name,[$e]);
ensureLab(Redis::zcard($key)===1 && $calls->count()===2);
echo "two workers, partial loss and key loss OK $name\n";
$other = uniqid('other');
configureLab($other,2,3);
wave($other,[rowsLab()[0]]);
ensureLab(DB::table('quota_calls')->where('scope',$other)->count()===1);

$race = uniqid('race');
configureLab($race,100,100);
[$x,$y,$z] = rowsLab();
wave($race,[$x,$y],1,500);
sleep(7);
wave($race,[$x,$y],2,500);
wave($race,[$z],1,500);
ensureLab(DB::table('quota_calls')->where('scope',$race)->count()===4);
$budget = DB::table('runs')->find(DB::table('run_requests')->where('id',$x)->value('run_id'));
ensureLab($budget->first_used===3 && $budget->retry_used===1);
echo "race first=3 retry=1\n";

// После опыта с потерей ключа убираем ложный слот и возвращаем реальные метки.
Redis::del($key);
foreach ([$a,$b] as $id) {
    $time = DB::scalar('select (extract(epoch from admitted_at)*1000000)::bigint from run_attempts where run_request_id=?',[$id]);
    Redis::zadd($key,$time,"restored$id");
}
$remaining = DB::scalar('select ceil(extract(epoch from not_before-now())) from run_requests where id=?',[$c]);
sleep(max(0,$remaining+1));
wave($name,[$c]);
wave($name,[$d]);
ensureLab($calls->count()===3);
echo json_encode($calls->orderBy('received')->get()).PHP_EOL;
ensureLab(DB::scalar("select not_before>now()+interval '23 hours' from run_requests where id=?",[$d]));
// Подготавливаем три исторических старта, самый ранний выйдет через 10 с.
Redis::del($key);
foreach ([$a,$b,$c] as $i=>$id) {
    $time = DB::scalar("update run_attempts set admitted_at=clock_timestamp()-interval '24 hours'+? * interval '1 second'
        where run_request_id=? returning (extract(epoch from admitted_at)*1000000)::bigint",[10+10*$i,$id]);
    Redis::zadd($key,$time,"history$i");
}
DB::update("update run_requests set not_before=now() where id=?",[$d]);
wave($name,[$d]);
ensureLab($calls->count()===3);
sleep(11);
wave($name,[$d]);
ensureLab($calls->count()===4);
echo "day OK\n";
