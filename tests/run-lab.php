<?php

/**
 * Ручной опыт на пустом стенде. В race два HTTP-запроса делят один ключ.
 * Одинаковый импорт даёт 202 и 200, разные — 202 и 409. Тройные доставки
 * проверяем по отдельному журналу приёма. kill ставит задание для остановки worker
 * до или после приёма. В large из 10 001 строки должно получиться 20 002 пары.
 */

use App\Runs\Delivery;
use App\Runs\ExecuteRequest;
use App\Runs\Offline;
use App\Runs\RegisterRun;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require __DIR__.'/../vendor/autoload.php';

// Только отдельный пустой Compose без штатных worker и диспетчера. См. docs/runs.md.
if (getenv('RUN_LAB') !== 'isolated') {
    exit(2);
}
$_ENV['APP_KEY'] = file_get_contents('/run/luma/key');
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$action = $argv[1];

/** Останавливаем опыт на первом нарушении инварианта. */
function verify(bool $ok): void
{
    if (!$ok) {
        throw new LogicException((string) debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,1)[0]['line']);
    }
}

/** Создаём только входные данные. Тексты повторяются намеренно. */
function dataset(int $project, int $count): int
{
    $id = DB::scalar("insert into prompt_imports(project_id,idempotency_key,path,size_bytes,sha256,status,imported_count,next_dispatch_at)
        values (?, ?, ?, ?, 'a', 'ready', ?, now()) returning id", [$project,uniqid(),uniqid(),2*$count,$count]);
    DB::insert("insert into prompts(import_id,line_number,content) select ?,i,'A' from generate_series(1,?) i", [$id,$count]);
    return $id;
}

/** Оба HTTP-процесса должны ждать блокировку INSERT после чтения свободного ключа. */
function race(int $project, int $first, int $second, string $key): int
{
    DB::beginTransaction();
    DB::statement('lock table runs in share mode');
    foreach ([$first,$second] as $import) {
        $pipes[] = popen("curl --max-time 12 -sS -w '%{http_code}' -H 'Content-Type: application/json' ".
            "-H 'Accept: application/json' -H 'Idempotency-Key: $key' -d '{\"import_id\":$import}' ".
            "http://localhost:8000/api/projects/$project/runs",'r');
    }
    $until = hrtime(true)+8_000_000_000;
    while (DB::scalar("select count(*) from pg_locks where relation='runs'::regclass and not granted and mode='RowExclusiveLock'") !== 2) {
        usleep(20000);
        verify(hrtime(true)<$until);
    }
    DB::commit();
    foreach ($pipes as $pipe) {
        $response = stream_get_contents($pipe);
        verify(pclose($pipe)===0);
        $codes[] = (int) substr($response,-3);
        $json = json_decode(substr($response,0,-3),flags:JSON_THROW_ON_ERROR);
        if (isset($json->data)) {
            $id ??= $json->data->id;
            verify($id===$json->data->id);
        } else {
            verify($json->code==='idempotency_conflict');
        }
    }
    sort($codes);
    echo json_encode([$codes,$id]),PHP_EOL;
    verify($codes===($first===$second ? [200,202] : [202,409]));
    verify(DB::table('run_requests')->where('run_id',$id)->count()===6);
    return $id;
}

/** Связываем наблюдение с ID, не изменяя рабочее задание. */
final class LabDelivery extends Delivery
{
    public static int $current;

    /** Точка остановки после фиксации reserved. */
    public function begin(int $id, int $no, string $owner): ?object
    {
        self::$current = $id;
        if (getenv('STOP_AT')==='reserved') {
            posix_kill(getmypid(),SIGKILL);
        }
        return parent::begin($id,$no,$owner);
    }
}

/** Задержка первой позиции проверяет независимый прогресс второй. */
final class LabOffline extends Offline
{
    /** Наблюдатель с отдельной от финализации фиксацией. */
    public function send(object $input): \App\Providers\Result
    {
        verify(DB::transactionLevel()===0);
        DB::insert('insert into lab_calls(request_id,pid,provider) values (?,?,?)',[LabDelivery::$current,getmypid(),$input->provider]);
        if (getenv('STOP_AT')==='accepted') {
            posix_kill(getmypid(),SIGKILL);
        }
        usleep($input->provider==='stub' ? 100000 : 600000);
        return parent::send($input);
    }
}

if ($action==='worker') {
    // Записываем приём в autocommit до возврата из исполнителя. SIGKILL не даёт выполнить finally.
    $app->bind(Delivery::class, LabDelivery::class);
    $app->bind(Offline::class, LabOffline::class);
    exit(Artisan::call('queue:work',['--stop-when-empty'=>true,'--tries'=>1,'--timeout'=>45]));
}

if ($action==='race') {
    verify(!DB::table('runs')->exists() && Queue::size()===0);
    DB::statement('create table lab_calls (request_id bigint, pid int, provider text, received_at timestamptz default clock_timestamp())');
    $project = DB::scalar('insert into projects default values returning id');
    $first = dataset($project,3);
    $same = race($project,$first,$first,'same');
    race($project,$first,dataset($project,3),'different');
    foreach (DB::table('run_requests')->where('run_id',$same)->orderBy('id')->pluck('id') as $id) {
        for ($i=0;$i<3;$i++) {
            Queue::push(new ExecuteRequest($id,1));
        }
    }
    verify(Queue::size()===18);
    exit;
}

if ($action==='kill') {
    $id = DB::table('run_requests')->where('status','pending')->min('id');
    Queue::push(new ExecuteRequest($id,1));
    echo $id,PHP_EOL;
    exit;
}

if ($action==='large') {
    $project = DB::scalar('insert into projects default values returning id');
    $import = dataset($project,10001);
    memory_reset_peak_usage();
    $start = hrtime(true);
    [$run] = (new RegisterRun())($project,$import,'large');
    echo json_encode(['id'=>$run,'ms'=>(hrtime(true)-$start)/1e6,'peak'=>memory_get_peak_usage(true)]),PHP_EOL;
    verify(DB::table('run_requests')->where('run_id',$run)->count()===20002);
    exit;
}
