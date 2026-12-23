<?php

/**
 * На изолированном стенде без Redis вызываем обработчик напрямую в offline.
 * Пара остаётся pending с причиной redis_unavailable и будущим сроком без попытки.
 * Возобновление работы после запуска Redis проверяется отдельно по выведенным ID.
 */

use App\Runs\Delivery;
use App\Runs\ExecuteRequest;
use App\Runs\Offline;
use App\Runs\RegisterRun;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';

// Только отдельный стенд без фоновых процессов. После старта Redis работу подберёт диспетчер.
if (getenv('RUN_LAB')!=='isolated' || getenv('RUN_MODE')!=='offline') {
    exit(2);
}
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$project = DB::scalar('insert into projects default values returning id');
$import = DB::scalar("insert into prompt_imports(project_id,idempotency_key,path,size_bytes,sha256,status,imported_count,next_dispatch_at)
    values (?,?,?,2,'a','ready',1,now()) returning id",[$project,uniqid(),uniqid()]);
DB::insert("insert into prompts(import_id,line_number,content) values (?,1,'A')",[$import]);
[$run] = (new RegisterRun())($project,$import,'outage');
$id = DB::table('run_requests')->where('run_id',$run)->value('id');
(new ExecuteRequest($id,1))->handle(new Delivery(),new Offline());
echo json_encode(compact('project','run','id')).PHP_EOL;
exit(DB::scalar("select status='pending' and wait_reason='redis_unavailable' and not_before>now()
    and not exists(select from run_attempts where run_request_id=?) from run_requests where id=?",[$id,$id]) ? 0 : 1);
