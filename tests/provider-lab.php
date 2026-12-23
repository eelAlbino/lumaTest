<?php

/**
 * Ручной опыт в luma_test с двумя worker и подменой внешнего HTTP.
 * Дубли не удваивают вызовы. В partial один 429 оставляет пять ответов,
 * offline не выходит в сеть, blocked не создаёт попыток. Проверяем снимок модели
 * и отсутствие маркеров ключа и промпта в очереди, ответе API и выводе процессов.
 */

use App\Providers\Access;
use App\Runs\ExecuteRequest;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;

require __DIR__.'/../vendor/autoload.php';

// Только отдельная тестовая БД. Штатный worker не слушает случайную очередь опыта.
if (getenv('DB_DATABASE')!=='luma_test' || PHP_SAPI!=='cli') {
    exit(2);
}
$_ENV['APP_KEY'] = file_get_contents('/run/luma/key');
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** Сообщаем только номер проверки без данных вызова. */
function checkLab(bool $ok): void
{
    if (!$ok) {
        throw new LogicException((string)debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,1)[0]['line']);
    }
}

/** Проверяем фактические тела очереди, HTTP и stderr процессов. */
function safeLab(string $value): void
{
    checkLab(!str_contains($value,'probe-key') && !str_contains($value,'probe-prompt'));
}

$mode = $argv[1] ?? 'live';
$queue = $argv[2] ?? null;
config(['runs.mode'=>$mode,'runs.keys.openai'=>'probe-key','runs.keys.gemini'=>'probe-key',
    'runs.model'=>'changed','runs.max_tokens'=>99]);
Http::fake(function ($request) use ($argv) {
    $open = str_contains($request->url(),'api.openai.com');
    $name = $open ? 'openai' : 'gemini';
    $text = $open ? $request['input'] : $request['contents'][0]['parts'][0]['text'];
    $model = $open ? $request['model'] : basename($request->url());
    $tokens = $open ? $request['max_output_tokens'] : $request['generationConfig']['maxOutputTokens'];
    DB::table('provider_calls')->insert(['provider'=>$name,'pid'=>getmypid(),'model'=>$model,'tokens'=>$tokens]);
    if (in_array($argv[3] ?? null, ['weather','mixed','crash'], true)) {
        $data = json_decode(file_get_contents(__DIR__.'/Parser/wire.json'), true, flags: JSON_THROW_ON_ERROR);
        return Http::response(['status'=>'completed', 'output'=>[['type'=>'message', 'role'=>'assistant',
            'content'=>[['type'=>'output_text', 'text'=>$data[$argv[3]], 'annotations'=>$data['links']]]]]]);
    }
    usleep(100000);
    if (($argv[3] ?? null)==='partial' && !$open && $text==='probe-prompt3') {
        return Http::response(['error'=>['message'=>'probe-key']],429,['Retry-After'=>'2']);
    }
    return Http::response(file_get_contents(__DIR__."/fixtures/$name.json"),200,['x-request-id'=>'req_1']);
});
if ($queue && $mode==='blocked') {
    config(['runs.mode'=>'live']);
} else {
    $app->instance(Access::class,new class extends Access {
        /** Только в процессе теста с подменённым HTTP. */
        protected function liveEnabled(): bool
        {
            return true;
        }
    });
}
if ($queue) {
    if (($argv[3] ?? null) === 'crash') {
        // Завершаем отдельный процесс строго после фиксации ответа.
        $app->bind(\App\Parser\ParseAnswer::class, static fn () => exit(77));
    }
    exit(Artisan::call('queue:work',['--queue'=>$queue,'--stop-when-empty'=>true,'--tries'=>1,'--timeout'=>45]));
}

DB::statement('create table if not exists provider_calls (id bigserial, provider text,pid int,model text,tokens int)');
$start = DB::table('provider_calls')->max('id') ?? 0;
$project = DB::scalar('insert into projects default values returning id');
$import = DB::scalar("insert into prompt_imports(project_id,idempotency_key,path,size_bytes,sha256,status,imported_count,next_dispatch_at)
    values (?,?,?,42,'a','ready',3,now()) returning id",[$project,uniqid(),uniqid()]);
DB::insert("insert into prompts(import_id,line_number,content) select ?,i,'probe-prompt'||i from generate_series(1,3) i",[$import]);

/** Реальный маршрут Laravel внутри процесса, без открытого тестового порта. */
$post = function ($key,$status) use ($app,$project,$import) {
    $request = Request::create("/api/projects/$project/runs",'POST',
        server:['CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json','HTTP_IDEMPOTENCY_KEY'=>$key],
        content:json_encode(['import_id'=>$import]));
    $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
    safeLab($response->getContent());
    checkLab($response->getStatusCode()===$status);
    return json_decode($response->getContent())->data->id;
};

if ($mode === 'parser') {
    require __DIR__.'/Parser/lab.php';
    exit;
}

foreach (['openai','gemini','partial','offline','blocked'] as $case) {
    $live = $case!=='offline';
    $name = in_array($case,['gemini','partial'],true) ? 'gemini' : 'openai';
    config(['runs.mode'=>$live ? 'live' : 'offline','runs.provider'=>$name,'runs.model'=>'original',
        'runs.max_tokens'=>128,'runs.keys.openai'=>'probe-key','runs.keys.gemini'=>'probe-key']);
    // Для частичного результата оставляем только первые вызовы.
    config(['runs.limit'=>3]);
    $run = $post($case,202);
    config(['runs.model'=>'changed','runs.keys.'.$name=>null,'runs.provider'=>'gemini']);
    checkLab($post($case,200)===$run);
    $queue = uniqid('lab');
    $rows = DB::table('run_requests')->where('run_id',$run);
    foreach ($rows->pluck('id') as $id) {
        Queue::pushOn($queue,new ExecuteRequest($id,1));
        Queue::pushOn($queue,new ExecuteRequest($id,1));
    }
    $payloads = Redis::lrange("queues:$queue",0,-1);
    checkLab(count($payloads)===12);
    safeLab(implode('',$payloads));
    $workers = [];
    foreach ([1,2] as $i) {
        $worker = new Process([PHP_BINARY,__FILE__,$live && $case!=='blocked' ? 'live' : $case,$queue,$case]);
        $worker->start();
        $workers[] = $worker;
    }
    foreach ($workers as $worker) {
        checkLab($worker->wait()===0);
        safeLab($worker->getErrorOutput().$worker->getOutput());
    }
    $attempts = DB::table('run_attempts')->whereIn('run_request_id',$rows->select('id'));
    $answers = DB::table('answers')->whereIn('run_request_id',$rows);
    $blocked = $case==='blocked';
    $failed = $blocked ? 6 : (int)($case==='partial');
    checkLab((clone $rows)->where('status','failed')->count()===$failed);
    checkLab($attempts->count()===($blocked ? 0 : 6));
    checkLab($answers->count()===6-$failed);
    checkLab((clone $answers)->where('synthetic',true)->count()===($blocked ? 0 : ($live ? 3 : 6)));
    if ($case==='partial') {
        checkLab((clone $attempts)->where('http_status',429)->where('error_code','rate_limit')
            ->where('retry_after_seconds',2)->count()===1);
    }
    if ($live && !$blocked) {
        checkLab((clone $attempts)->where('actual_model','actual')->where('response_id','res_1')
            ->where('request_id','req_1')->whereNotNull('usage')->whereNotNull('duration_ms')->count()===3-$failed);
        checkLab((clone $answers)->whereRaw('jsonb_array_length(sources)>0')->count()===3-$failed);
    }
    $current = DB::table('provider_calls')->where('id','>',$start)->count();
    checkLab($current===match ($case) {'openai'=>3,'gemini'=>6,default=>9});
    echo "$case run=$run failed=$failed answers=".$answers->count().PHP_EOL;
}
$calls = DB::table('provider_calls')->where('id','>',$start);
checkLab($calls->count()===9 && (clone $calls)->where('tokens',128)->count()===9);
foreach (['openai'=>'original','gemini'=>'original:generateContent'] as $name=>$model) {
    $group = (clone $calls)->where('provider',$name)->where('model',$model);
    checkLab($group->count()===($name==='openai' ? 3 : 6));
    echo "$name calls=".$group->count()." workers=".$group->distinct()->count('pid').PHP_EOL;
}
