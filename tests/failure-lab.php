<?php

/**
 * Ручная проверка с SIGKILL и настоящим возвратом сообщений Redis в luma_test.
 * До допуска диспетчер восстанавливает работу, после приёма остаётся unknown без ответа.
 * В обоих случаях ждём один приём и запись о сбое доставки по UUID без тестовых маркеров.
 */

use App\Providers\Access;
use App\Runs\Delivery;
use App\Runs\ExecuteRequest;
use App\Runs\RegisterRun;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;

require __DIR__.'/../vendor/autoload.php';

// Диспетчер обходит всю БД. Нужен отдельный стенд без других процессов.
if (getenv('FAILURE_LAB') !== 'isolated' || getenv('DB_DATABASE') !== 'luma_test' || PHP_SAPI !== 'cli') {
    exit(2);
}
$_ENV['APP_KEY'] = file_get_contents('/run/luma/key');
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** Диагностика по номеру строки, без содержимого задания. */
function ensureLab(bool $ok): void
{
    if (!$ok) {
        throw new LogicException((string) debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
    }
}

/** Проверяем оба маркера в сыром теле и в диагностике. */
function safeFailure(string $text): void
{
    ensureLab(!str_contains($text, 'probe-key') && !str_contains($text, 'probe-prompt'));
}

ensureLab(DB::scalar('select current_database()') === 'luma_test');
$queue = $argv[1] ?? uniqid('fail');
$stop = $argv[2] ?? null;
config(['queue.connections.redis.queue'=>$queue, 'runs.mode'=>'live',
    'runs.provider'=>'openai', 'runs.keys.openai'=>'probe-key']);
Http::preventStrayRequests();
Http::fake(function ($request) use ($stop) {
    // Отдельная запись в autocommit переживёт гибель worker.
    DB::table('failure_receipts')->insert(['marker'=>$request['input']]);
    if ($stop === 'accepted') {
        posix_kill(getmypid(), SIGKILL);
    }
    return Http::response(file_get_contents(__DIR__.'/fixtures/openai.json'));
});
$app->instance(Access::class, new class extends Access {
    /** Только внутри процесса с имитацией HTTP. */
    protected function liveEnabled(): bool
    {
        return true;
    }
});
if ($stop === 'reserved') {
    $app->instance(Delivery::class, new class extends Delivery {
        /** Резерв уже записан, попытка ещё не открыта. */
        public function begin(int $id, int $no, string $owner): ?object
        {
            posix_kill(getmypid(), SIGKILL);
            return null;
        }
    });
}
if ($stop) {
    exit(Artisan::call('queue:work', ['--queue'=>$queue, '--tries'=>1, '--timeout'=>45, '--stop-when-empty'=>true]));
}

/** Каждый worker стартует заново, чтобы SIGKILL не прерывал наблюдение. */
function runFailureWorker(string $queue, string $phase): string
{
    $child = new Process([PHP_BINARY, __FILE__, $queue, $phase]);
    try {
        $code = $child->run();
    } catch (Symfony\Component\Process\Exception\ProcessSignaledException) {
        $code = $child->getExitCode();
    }
    $log = $child->getOutput().$child->getErrorOutput();
    safeFailure($log);
    ensureLab(!str_contains($log, '42P01'));
    ensureLab($phase === 'drain' ? $code === 0 : $child->getTermSignal() === SIGKILL);
    return $log;
}

ensureLab(config('queue.connections.redis.retry_after') === 90);
DB::statement('create table if not exists failure_receipts (marker text)');
$project = DB::scalar('insert into projects default values returning id');
$import = DB::scalar("insert into prompt_imports(project_id,idempotency_key,path,size_bytes,sha256,status,imported_count,next_dispatch_at)
    values (?,?,?,42,'a','ready',2,now()) returning id", [$project,uniqid(),uniqid()]);
DB::insert("insert into prompts(import_id,line_number,content) select ?,i,?::text||i from generate_series(1,2) i",
    [$import, "probe-prompt-$queue-"]);
[$run] = app(RegisterRun::class)($project, $import, $queue);
$rows = DB::table('run_requests')->where('run_id', $run);
$ids = (clone $rows)->where('provider', 'openai')->orderBy('id')->pluck('id')->all();
ensureLab(count($ids) === 2);
$started = time();
foreach (['reserved', 'accepted'] as $i=>$phase) {
    Queue::push(new ExecuteRequest($ids[$i], 1));
    $raw = Redis::lindex("queues:$queue", 0);
    safeFailure($raw);
    $uuid = json_decode($raw)->uuid;
    runFailureWorker($queue, $phase);
    $key = "queues:$queue:reserved";
    foreach (Redis::zrange($key, 0, -1) as $item) {
        if (json_decode($item)->uuid === $uuid) {
            $expires[$uuid] = (int) Redis::zscore($key, $item);
        }
    }
    ensureLab($expires[$uuid] >= $started + 90);
    ensureLab((clone $rows)->find($ids[$i])->status === ($i ? 'in_flight' : 'reserved'));
    echo "$phase uuid=$uuid due={$expires[$uuid]}\n";
}
// Сначала ждём штатного возврата двух сообщений, затем ставим исправные за ними.
sleep(max(0, max($expires) - time() + 1));
$log = runFailureWorker($queue, 'drain');
ensureLab(str_contains($log, 'MaxAttemptsExceededException'));
ensureLab(Artisan::call('queue:failed') === 0);
$list = Artisan::output();
safeFailure($list);
foreach ($expires as $uuid=>$due) {
    $record = DB::table('failed_jobs')->where('uuid', $uuid)->first();
    ensureLab($record && $record->queue === $queue && $record->connection === 'redis');
    safeFailure($record->payload.$record->exception);
    ensureLab(str_contains($list, $uuid) && str_contains($record->exception, MaxAttemptsExceededException::class));
    ensureLab(json_decode($record->payload)->uuid === $uuid && strtotime($record->failed_at) >= $due);
    echo "$uuid failed_at=$record->failed_at\n";
}
ensureLab(Artisan::call('work:dispatch', ['--once'=>true]) === 0);
runFailureWorker($queue, 'drain');
foreach ($ids as $i=>$id) {
    $row = (clone $rows)->find($id);
    $marker = DB::table('prompts')->find($row->prompt_id)->content;
    $attempts = DB::table('run_attempts')->where('run_request_id', $id);
    $answers = DB::table('answers')->where('run_request_id', $id)->count();
    $calls = DB::table('failure_receipts')->where('marker', $marker)->count();
    echo "$id status=$row->status receipts=$calls answers=$answers\n";
    ensureLab($row->status === ($i ? 'unknown' : 'succeeded'));
    ensureLab($attempts->count() === 1 && $attempts->first()->outcome === $row->status);
    ensureLab($calls === 1 && $answers === 1-$i);
}
ensureLab((clone $rows)->where('status', 'succeeded')->count() === 3);
ensureLab(DB::table('failed_jobs')->where('queue', $queue)->count() === 2 && Queue::size() === 0);
echo "OK\n";
