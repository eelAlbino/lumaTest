<?php

use App\Runs\Delivery;
use App\Runs\ExecuteRequest;
use App\Runs\Offline;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/ChecksError.php';

/** Настоящие транзакции PostgreSQL. HTTP внутри процесса, без Redis. */
final class RunsTest extends TestCase
{
    use ChecksError;

    private $http;
    private int $project;
    private int $import;

    /** Две одинаковые строки должны дать четыре независимых задания. */
    protected function setUp(): void
    {
        $app = require __DIR__.'/../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        self::assertSame('luma_test', DB::scalar('select current_database()'));
        $this->http = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $this->project = DB::scalar('insert into projects default values returning id');
        $this->import = $this->dataset();
    }

    /** Минимальный набор без файлового ввода. */
    private function dataset(): int
    {
        $id = DB::scalar("insert into prompt_imports(project_id,idempotency_key,path,size_bytes,sha256,status,imported_count,next_dispatch_at)
            values (?, ?, ?, 3, 'a', 'ready', 2, now()) returning id", [$this->project, uniqid(), uniqid()]);
        DB::insert("insert into prompts(import_id,line_number,content) values (?,1,'A'),(?,2,'A')", [$id,$id]);
        return $id;
    }

    /** Возвращаем данные либо ошибку, сверяя Location отдельно. */
    private function post(int $status, string $key = 'Demo', ?array $body = null): array
    {
        $request = Request::create("/api/projects/$this->project/runs", 'POST',
            server:['CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json','HTTP_IDEMPOTENCY_KEY'=>$key],
            content:json_encode($body ?? ['import_id'=>$this->import]));
        $response = $this->http->handle($request);
        self::assertSame($status, $response->getStatusCode(), $response->getContent());
        $json = json_decode($response->getContent(), true);
        $codes = [404=>'missing',422=>'invalid',503=>'run_unavailable'];
        if (isset($codes[$status])) {
            $this->checkError($response, 'runs', 'post', $status, $codes[$status]);
        }
        if (in_array($status, [200,202], true)) {
            self::assertSame($json['data']['status_url'], $response->headers->get('Location'));
        }
        return $json['data'] ?? $json;
    }

    /** Сбой конфигурации не мешает чтению и не занимает новый ключ. */
    public function testRegistration(): void
    {
        $run = $this->post(202);
        self::assertSame(4, $run['pending']);
        self::assertSame('queued', $run['status']);
        config(['runs.mode'=>'live']);
        self::assertSame($run, $this->post(200));
        self::assertSame('run_unavailable', $this->post(503, 'demo')['code']);
        config(['runs.mode'=>'offline']);
        self::assertNotSame($run['id'], $this->post(202, 'demo')['id']);
    }

    /** Прямой вызов задания моделирует повторную доставку. */
    public function testDuplicate(): void
    {
        $run = $this->post(202);
        foreach (DB::table('run_requests')->where('run_id',$run['id'])->pluck('id') as $id) {
            foreach ([2,1,1] as $no) {
                (new ExecuteRequest($id,$no))->handle(new Delivery(), new Offline());
            }
            self::assertSame(1, DB::table('answers')->where('run_request_id',$id)->count());
            self::assertSame(1, DB::table('run_attempts')->where('run_request_id',$id)->count());
        }
        self::assertSame('completed', $this->post(200)['status']);
    }

    /** Проверяем приоритет принадлежности, конфликта и готовности. */
    public function testValidation(): void
    {
        foreach ([[],['import_id'=>0],['import_id'=>-1],['import_id'=>true],['import_id'=>'1'],
            ['import_id'=>1.5],['import_id'=>PHP_INT_MAX+1]] as $body) {
            self::assertArrayHasKey('import_id',$this->post(422,'Demo',$body)['errors']);
        }
        foreach (['','a,b',str_repeat('a',129)] as $key) {
            self::assertArrayHasKey('Idempotency-Key',$this->post(422,$key)['errors']);
        }
        self::assertArrayHasKey('mode',$this->post(422,'Demo',['import_id'=>1,'mode'=>'offline'])['errors']);
        // PHP сериализует единственный ключ 0 как список.
        $numeric = $this->post(422,'Demo',['import_id'=>1, 0=>'extra']);
        self::assertSame([[$numeric['message']]], $numeric['errors']);
        $run = $this->post(202);
        $other = $this->dataset();
        foreach (['pending','processing','failed'] as $status) {
            DB::table('prompt_imports')->where('id',$other)->update(compact('status'));
            self::assertSame('idempotency_conflict',$this->post(409,'Demo',['import_id'=>$other])['code']);
            self::assertSame('import_not_ready',$this->post(409,'new',['import_id'=>$other])['code']);
        }
        DB::table('prompt_imports')->where('id',$other)->update(['status'=>'ready','imported_count'=>3]);
        $this->post(503,'new',['import_id'=>$other]);
        self::assertSame(1,DB::table('runs')->where('project_id',$this->project)->count());
        DB::table('prompt_imports')->where('id',$other)->update(['imported_count'=>2]);
        $this->post(202,'new',['import_id'=>$other]);
        $this->post(404,'Demo',['import_id'=>PHP_INT_MAX]);
        $this->project = DB::scalar('insert into projects default values returning id');
        $this->post(404);
        foreach ([$this->project, PHP_INT_MAX, '9223372036854775808'] as $project) {
            $request = Request::create("/api/projects/$project/runs/".$run['id'],'GET',server:['HTTP_ACCEPT'=>'application/json']);
            $response = $this->http->handle($request);
            if (is_int($project)) {
                $this->checkError($response, 'runs/{run}', 'get', 404, 'missing');
            } else {
                // За пределами bigint маршрут не совпадает.
                self::assertSame(404, $response->getStatusCode());
                self::assertObjectNotHasProperty('code', json_decode($response->getContent()));
            }
        }
    }

    /** Сдвигаем сроки в БД вместо ожидания. Старый токен теряет оба права. */
    public function testOwnership(): void
    {
        $run = $this->post(202);
        $rows = DB::table('run_requests')->where('run_id',$run['id']);
        $id = $rows->value('id');
        $delivery = new Delivery();
        $old = $delivery->reserve($id,1);
        $rows->where('id',$id)->update(['lease_until'=>DB::raw('now()')]);
        $delivery->recover();
        self::assertSame('running',$this->post(200)['status']);
        $owner = $delivery->reserve($id,1);
        self::assertNull($delivery->begin($id,1,$old));
        self::assertNotNull($delivery->begin($id,1,$owner));
        self::assertNull($delivery->reserve($id,1));
        $rows->update(['lease_until'=>DB::raw('now()')]);
        $delivery->recover();
        $delivery->finish($id,1,$owner,10,new \App\Providers\Result(messages:['late']));
        self::assertSame(1,$this->post(200)['unknown']);
        self::assertSame('unknown',DB::table('run_attempts')->where('run_request_id',$id)->value('outcome'));
        self::assertFalse(DB::table('answers')->where('run_request_id',$id)->exists());
    }

    /** Нарушение NOT NULL при вставке ответа откатывает оба предшествующих UPDATE. */
    public function testAnswerRollback(): void
    {
        $run = $this->post(202);
        $id = DB::table('run_requests')->where('run_id',$run['id'])->value('id');
        $delivery = new Delivery();
        $owner = $delivery->reserve($id,1);
        $delivery->begin($id,1,$owner);
        try {
            $delivery->finish($id,1,$owner,2,new \App\Providers\Result());
            self::fail();
        } catch (Illuminate\Database\QueryException $e) {
            self::assertSame('23502',$e->getCode());
        }
        self::assertNull(DB::table('run_attempts')->where('run_request_id',$id)->value('outcome'));
        self::assertSame('in_flight',DB::table('run_requests')->where('id',$id)->value('status'));
        DB::table('run_requests')->where('id',$id)->update(['lease_until'=>DB::raw('now()')]);
        $delivery->recover();
        self::assertSame(1,$this->post(200)['unknown']);
        self::assertNull($delivery->reserve($id,1));
    }

    /** Первая отправка бросает исключение, остальные блокируются сменой режима. */
    public function testUncertainAndBlocked(): void
    {
        $run = $this->post(202);
        config(['runs.model'=>'changed','runs.provider'=>'gemini']);
        self::assertSame($run,$this->post(200));
        $executor = new class extends Offline {
            public int $calls = 0;
            public function send(object $input): \App\Providers\Result
            {
                $this->calls++;
                throw new RuntimeException();
            }
        };
        foreach (DB::table('run_requests')->where('run_id',$run['id'])->pluck('id') as $id) {
            (new ExecuteRequest($id,1))->handle(new Delivery(),$executor);
            config(['runs.mode'=>'live']);
        }
        $result = $this->post(200);
        self::assertSame(1,$executor->calls);
        self::assertSame(1,$result['unknown']);
        self::assertSame(3,$result['failed']);
        self::assertSame('completed_with_errors',$result['status']);
    }

    /** Проверяем реальные составные FK без помощи приложения. */
    public function testForeignKeys(): void
    {
        $run = $this->post(202);
        $other = $this->dataset();
        $otherProject = DB::scalar('insert into projects default values returning id');
        foreach ([
            ['update runs set project_id=? where id=?',[$otherProject,$run['id']]],
            ["update run_requests set provider='other' where id=(select min(id) from run_requests where run_id=?)",[$run['id']]],
            ['update run_requests set import_id=? where run_id=?',[$other,$run['id']]],
            ['update run_requests set prompt_id=(select min(id) from prompts where import_id=?) where id=(select min(id) from run_requests where run_id=?)',[$other,$run['id']]],
        ] as [$query,$bindings]) {
            try {
                DB::update($query,$bindings);
                self::fail();
            } catch (Illuminate\Database\QueryException $e) {
                self::assertSame('23503',$e->getCode());
            }
        }
    }

    /** Запрет исполнения не расходует попытку даже с заполненным ключом. */
    public function testGate(): void
    {
        config(['runs.keys.openai'=>'probe-key','runs.mode'=>'live']);
        $this->post(503);
        config(['runs.mode'=>'offline','runs.max_tokens'=>0]);
        $this->post(503);
        config(['runs.max_tokens'=>100]);
        $run = $this->post(202);
        $id = DB::table('run_requests')->where('run_id',$run['id'])->value('id');
        config(['runs.mode'=>'live']);
        (new ExecuteRequest($id,1))->handle(new Delivery(),new Offline());
        self::assertSame(1,$this->post(200)['failed']);
        self::assertFalse(DB::table('run_attempts')->where('run_request_id',$id)->exists());
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        restore_exception_handler();
    }
}
