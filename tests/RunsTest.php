<?php

use App\Runs\Delivery;
use App\Runs\ExecuteRequest;
use App\Runs\Offline;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/ChecksError.php';

/** Настоящие транзакции PostgreSQL. HTTP внутри процесса, с Redis. */
final class RunsTest extends TestCase
{
    use ChecksError;

    /** Замер до первого ответа доступен, видимость ещё неизвестна. */
    public function testReport(): void
    {
        $brand = DB::scalar("insert into project_brands(project_id,role,domain) values (?,'brand','test.org') returning id",[$this->project]);
        DB::insert("insert into brand_names(project_id,brand_id,display_name,name_key,is_primary) values (?,?,'Demo','demo',true)",[$this->project,$brand]);
        $run = $this->post(202);
        $url = $run['status_url'].'/report';
        $response = $this->http->handle(Request::create($url));
        self::assertSame(200, $response->getStatusCode());
        $report = json_decode($response->getContent(),true)['data'];
        self::assertNull($report['providers'][0]['visibility']);
        $spec = json_decode(file_get_contents(public_path('openapi.json')));
        $schema = $spec->paths->{'/api/projects/{project}/runs/{run}/report'}->get->responses->{200}
            ->content->{'application/json'}->schema;
        $visibility = $schema->properties->data->properties->providers->items->properties->visibility;
        self::assertTrue($visibility->nullable);
        self::assertSame('number',$visibility->type);
        $visibility->type = ['number','null'];
        self::assertTrue((new Opis\JsonSchema\Validator())->validate(json_decode($response->getContent()),$schema)->isValid());
        self::assertSame($url, $run['report_url']);
        self::assertSame($url, $this->post(200)['report_url']);
    }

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
    private function post(int $status, string $key = 'Demo', ?array $body = null, ?string $expectedCode = null): array
    {
        $request = Request::create("/api/projects/$this->project/runs", 'POST',
            server:['CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json','HTTP_IDEMPOTENCY_KEY'=>$key],
            content:json_encode($body ?? ['import_id'=>$this->import]));
        $response = $this->http->handle($request);
        self::assertSame($status, $response->getStatusCode(), $response->getContent());
        $json = json_decode($response->getContent(), true);
        $codes = [404=>'missing',422=>'invalid',503=>'run_unavailable'];
        if (isset($codes[$status])) {
            $this->checkError($response, 'runs', 'post', $status, $expectedCode ?? $codes[$status]);
        }
        if (in_array($status, [200,202], true)) {
            self::assertSame($json['data']['status_url'], $response->headers->get('Location'));
        }
        return $json['data'] ?? $json;
    }

    /**
     * Две строки дают четыре ожидающие пары. При поломке конфигурации старый ключ возвращает прежний
     * замер, новый получает 503 и остаётся свободным для регистрации после исправления.
     */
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

    /**
     * Подменяем генерацию и ломаем повторную запись фактов ограничением PostgreSQL. Откат сохраняет
     * старые факты и дату. Команда устраняет ошибку без второго вызова, даже принудительный разбор не
     * затирает более новую версию.
     */
    public function testAnswerRecovery(): void
    {
        $brand = DB::scalar("insert into project_brands(project_id,role,domain) values (?,'brand','test.org') returning id",[$this->project]);
        DB::insert("insert into brand_names(project_id,brand_id,display_name,name_key,is_primary) values (?,?,'Demo','demo',true)",[$this->project,$brand]);
        $run = $this->post(202)['id'];
        $id = DB::table('run_requests')->where('run_id',$run)->value('id');
        $executor = new class extends Offline {
            public int $calls = 0;

            /** Маркер между сообщениями не должен образовать имя. */
            public function send(object $input): \App\Providers\Result
            {
                $this->calls++;
                return new \App\Providers\Result(messages:['De','mo https://test.org/a']);
            }
        };
        $job = new ExecuteRequest($id,1);
        $answer = DB::table('answers')->where('run_request_id',$id);
        $facts = DB::table('answer_mentions')->where('run_request_id',$id);
        $parse = fn ($force=false) => \Illuminate\Support\Facades\Artisan::call('answers:parse',['run'=>$run,'--force'=>$force]);
        $job->handle(new Delivery(),$executor);
        self::assertNotNull($answer->value('parsed_at'));
        self::assertSame('test.org',$facts->value('host'));
        self::assertNull($facts->value('brand_name_id'));
        $before = $answer->first();
        self::assertSame(0,$parse());
        self::assertEquals($before,$answer->first());

        // Ограничение касается только этой строки. Старая версия остаётся читаемой после отката.
        DB::statement("ALTER TABLE answer_sources ADD CONSTRAINT fail_$id CHECK(run_request_id<>$id) NOT VALID");
        try {
            self::assertSame(1,$parse(true));
            self::assertSame($before->parsed_at,$answer->value('parsed_at'));
            self::assertSame('parse_failed',$answer->value('parse_error'));
            self::assertSame(1,$facts->count());
            self::assertSame(1,DB::table('answer_sources')->where('run_request_id',$id)->count());
        } finally {
            DB::statement("ALTER TABLE answer_sources DROP CONSTRAINT fail_$id");
        }
        self::assertSame(0,$parse());
        self::assertNull($answer->value('parse_error'));
        self::assertSame(1,$facts->count());
        (clone $answer)->update(['parser_version'=>99]);
        self::assertSame(1,$parse(true));
        self::assertSame(99,$answer->value('parser_version'));
        $job->handle(new Delivery(),$executor);
        self::assertSame(1,$executor->calls);
        self::assertSame('succeeded',DB::table('run_attempts')->where('run_request_id',$id)->value('outcome'));
    }

    /**
     * Первую запись фактов блокируем в БД. Генерация остаётся успешной, текст сохранён с parse_failed
     * без источников. После снятия ограничения answers:parse восстанавливает источник.
     */
    public function testFirstParseFailure(): void
    {
        $run = $this->post(202)['id'];
        $id = DB::table('run_requests')->where('run_id',$run)->value('id');
        $executor = new class extends Offline {
            /** Без внешнего HTTP. Источник гарантирует вставку в проверяемую таблицу. */
            public function send(object $input): \App\Providers\Result
            {
                return new \App\Providers\Result(messages:['https://test.org/first']);
            }
        };
        DB::statement("ALTER TABLE answer_sources ADD CONSTRAINT fail_$id CHECK(run_request_id<>$id) NOT VALID");
        try {
            (new ExecuteRequest($id,1))->handle(new Delivery(),$executor);
            $row = DB::table('answers')->where('run_request_id',$id)->first();
            self::assertSame('https://test.org/first',$row->content);
            self::assertNull($row->parsed_at);
            self::assertSame('parse_failed',$row->parse_error);
            self::assertSame('succeeded',DB::table('run_requests')->find($id)->status);
            self::assertSame(0,DB::table('answer_sources')->where('run_request_id',$id)->count());
        } finally {
            DB::statement("ALTER TABLE answer_sources DROP CONSTRAINT fail_$id");
        }
        self::assertSame(0,\Illuminate\Support\Facades\Artisan::call('answers:parse',['run'=>$run]));
        self::assertSame(1,DB::table('answer_sources')->where('run_request_id',$id)->count());
    }

    /**
     * Длинная ссылка должна сохраниться целиком. Пробуем изменить принадлежность фактов прямым SQL.
     * Составные внешние ключи отклоняют чужой проект и вариант другого участника (23503).
     */
    public function testAnswerIsolation(): void
    {
        $other = DB::scalar('insert into projects default values returning id');
        foreach ([$this->project,$other] as $project) {
            $brands[$project] = DB::scalar("insert into project_brands(project_id,role,domain)
                values (?,'brand','same.org') returning id",[$project]);
        }
        DB::insert("insert into brand_names(project_id,brand_id,display_name,name_key,is_primary)
            values (?, ?, 'Same', 'same', true)",[$this->project,$brands[$this->project]]);
        $rival = DB::scalar("insert into project_brands(project_id,role) values (?,'competitor') returning id",[$this->project]);
        $variant = DB::scalar("insert into brand_names(project_id,brand_id,display_name,name_key,is_primary)
            values (?,?,'Demo','demo',true) returning id",[$this->project,$rival]);
        $run = $this->post(202)['id'];
        $id = DB::table('run_requests')->where('run_id',$run)->value('id');
        $url = 'https://same.org/?q='.str_repeat('a',10000);
        DB::table('answers')->insert(['run_request_id'=>$id,'content'=>$url,'messages'=>json_encode([$url]),
            'sources'=>'[]','synthetic'=>true]);
        self::assertSame(0,\Illuminate\Support\Facades\Artisan::call('answers:parse',['run'=>$run]));
        self::assertSame($url,DB::table('answer_sources')->where('run_request_id',$id)->value('url'));
        foreach (['answer_sources','answer_mentions'] as $table) {
            $row = DB::table($table)->where('run_request_id',$id);
            self::assertSame($brands[$this->project],$row->value('brand_id'));
            try {
                (clone $row)->update(['brand_id'=>$brands[$other]]);
                self::fail('project');
            } catch (\Illuminate\Database\QueryException $e) {
                self::assertSame('23503',(string)$e->getCode());
            }
        }
        $this->expectException(\Illuminate\Database\QueryException::class);
        $row->update(['brand_name_id'=>$variant]);
    }

    /**
     * Вызываем обработчик повторно для тех же пар без запуска worker. У каждой остаётся одна попытка и
     * один ответ, повтор POST показывает завершённый замер.
     */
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

    /**
     * Некорректные типы, диапазон ID, лишние поля и плохие ключи дают 422. Для незавершённого или
     * проваленного импорта конфликт ключа приоритетнее ошибки готовности. Несходящиеся счётчики не
     * создают замер. Чужие данные скрыты за 404.
     */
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

    /**
     * Имитируем истечение срока сначала до допуска, затем после него. Старый владелец не начинает
     * вызов, новый получает допуск. После истечения срока запоздалый ответ не меняет unknown.
     */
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

    /**
     * Ответ без текста нарушает NOT NULL. PostgreSQL откатывает закрытие попытки и смену статуса пары.
     * После истечения срока остаётся unknown, повторная отправка запрещена.
     */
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

    /**
     * Подменённый исполнитель бросает исключение, затем меняется режим. Только первая пара получает
     * unknown, три остальные завершаются отказом без отправки. Итог — completed_with_errors.
     */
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

    /**
     * Подставляем несовместимые идентификаторы напрямую в PostgreSQL. Связь с чужим проектом,
     * провайдером, импортом или строкой должен отклонить именно внешний ключ (23503).
     */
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

    /**
     * После регистрации запрещаем исполнение при заполненном ключе. Обработчик завершает пару ошибкой
     * до создания попытки.
     */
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

    /**
     * При лимите в три вызова на две строки подменяем ответы HTTP. Две первые попытки и один повтор
     * исчерпывают бюджет. Обе пары останавливаются без четвёртой отправки.
     */
    public function testRetryReserve(): void
    {
        $this->live(3);
        $run = $this->post(202);
        [$a,$b] = DB::table('run_requests')->where('run_id',$run['id'])->where('provider','openai')->pluck('id');
        Http::fakeSequence()->push([],500)->push([],500)->push([],500);
        foreach ([[$a,1],[$a,2],[$a,3],[$b,1]] as [$id,$no]) {
            DB::table('run_requests')->where('id',$id)->update(['not_before'=>now()]);
            (new ExecuteRequest($id,$no))->handle(new Delivery(),new Offline());
        }
        $status = $this->post(200);
        self::assertSame(2,$status['first_used']);
        self::assertSame(1,$status['retry_used']);
        self::assertSame(0,$status['retry_remaining']);
        self::assertSame(2,DB::table('run_requests')->where('run_id',$run['id'])->where('stop_reason','retry_budget_exhausted')->count());
        Http::assertSentCount(3);
    }

    /** Каждый сценарий получает отдельную группу Redis. */
    private function live(int $limit): void
    {
        Http::preventStrayRequests();
        config(['runs.mode'=>'live','runs.enabled'=>true,'runs.keys.openai'=>'probe-key',
            'runs.limit'=>$limit,'runs.quotas.openai.group'=>uniqid()]);
    }

    /**
     * Лимит меньше числа строк даёт ошибку по схеме и оставляет ключ свободным. Изменение настроек не
     * меняет снимок. Нулевой лимит снимает потолок повторов по бюджету, проверка конфигурации квот
     * остаётся.
     */
    public function testLiveLimits(): void
    {
        $this->live(1);
        $error = $this->post(422, expectedCode:'live_request_limit_exceeded');
        $spec = json_decode(file_get_contents(public_path('openapi.json')));
        $schema = $spec->paths->{'/api/projects/{project}/runs'}->post->responses->{'422'}->content->{'application/json'}->schema;
        $validator = new Opis\JsonSchema\Validator();
        self::assertTrue($validator->validate((object)$error,$schema)->isValid());
        $broken = $error;
        unset($broken['limit']);
        self::assertFalse($validator->validate((object)$broken,$schema)->isValid());
        self::assertSame(['live_request_limit_exceeded',2,1],[$error['code'],$error['required'],$error['limit']]);
        config(['runs.limit'=>2]);
        self::assertSame(0,$this->post(202)['retry_remaining']);
        config(['runs.limit'=>null]);
        self::assertSame(2,$this->post(200)['live_limit']);
        self::assertSame('quota_config',$this->post(503,'new',expectedCode:'quota_config')['code']);
        config(['runs.limit'=>0,'runs.quotas.openai.rpm'=>0]);
        $this->post(503,'new',expectedCode:'quota_config');
        config(['runs.quotas.openai.rpm'=>2,'runs.quotas.openai.rpd'=>1]);
        self::assertNull($this->post(202,'new')['retry_remaining']);
    }

    /**
     * Подменённый 429 приостанавливает обе внешние пары, заглушка продолжает работу. После паузы
     * устаревшая доставка не вызывает HTTP. Ошибка оплаты блокирует и следующий замер до ручной
     * разблокировки.
     */
    public function testPause(): void
    {
        $this->live(0);
        $run = $this->post(202);
        $pairs = DB::table('run_requests')->where('run_id',$run['id']);
        [$a,$b] = (clone $pairs)->where('provider','openai')->pluck('id');
        $stub = (clone $pairs)->where('provider','stub')->value('id');
        Http::fakeSequence()->push([],429,['Retry-After'=>'60'])
            ->push(file_get_contents(__DIR__.'/fixtures/openai.json'))
            ->push(['error'=>['code'=>'insufficient_quota']],429);
        foreach ([$a,$b,$stub] as $id) {
            (new ExecuteRequest($id,1))->handle(new Delivery(),new Offline());
        }
        Http::assertSentCount(1);
        $status = $this->post(200);
        self::assertSame(1,$status['succeeded']);
        self::assertSame(2,collect($status['waits'])->firstWhere('reason','group_pause')['count']);
        $scope = 'live:openai:'.config('runs.quotas.openai.group');
        DB::table('quota_groups')->where('scope',$scope)->update(['paused_until'=>now()]);
        $pairs->update(['not_before'=>now()]);
        foreach ([[$a,1],[$a,2],[$b,1]] as [$id,$no]) {
            (new ExecuteRequest($id,$no))->handle(new Delivery(),new Offline());
        }
        Http::assertSentCount(3);
        self::assertSame(12,$this->post(200)['usage']['total']);
        $next = $this->post(202,'next');
        self::assertTrue(collect($next['waits'])->firstWhere('reason','billing_quota')['manual']);
        self::assertSame(0,Illuminate\Support\Facades\Artisan::call('quota:status',['--unlock'=>$scope,'--reason'=>'test']));
        self::assertSame(4,$this->post(200,'next')['waits'][0]['count']);
    }

    /**
     * Сдвигаем сроки в БД между подменёнными HTTP-ответами. Три 500 и восемь 429 исчерпывают свои
     * пределы. Смешанная серия доходит до успеха. Учитываем токены каждой попытки, включая ошибки.
     */
    public function testSeries(): void
    {
        $this->live(0);
        $fake = Http::fakeSequence();
        foreach ([[500,500,500],[500,429,500,200],array_fill(0,8,429)] as $i=>$series) {
            $run = $this->post(202,"case$i");
            $id = DB::table('run_requests')->where('run_id',$run['id'])->where('provider','openai')->value('id');
            foreach ($series as $index=>$code) {
                $fake->push(file_get_contents(__DIR__.'/fixtures/openai.json'),$code);
                DB::table('run_requests')->where('id',$id)->update(['not_before'=>now()]);
                DB::table('quota_groups')->where('scope','live:openai:'.config('runs.quotas.openai.group'))->update(['paused_until'=>now()]);
                (new ExecuteRequest($id,$index+1))->handle(new Delivery(),new Offline());
            }
            $pair = DB::table('run_requests')->find($id);
            self::assertSame($i===1 ? 'succeeded' : 'failed',$pair->status);
            self::assertSame(count($series),$pair->attempt_no);
            self::assertSame(count($series)*12,$this->post(200,"case$i")['usage']['total']);
        }
        Http::assertSentCount(15);
    }

    /**
     * После выдачи слота Redis вызываем конфликт уникальности при записи попытки. Расход в PostgreSQL
     * откатывается, слот Redis остаётся занят, HTTP не отправлен.
     */
    public function testAdmissionRollback(): void
    {
        $this->live(2);
        Http::fake();
        $run = $this->post(202);
        $id = DB::table('run_requests')->where('run_id',$run['id'])->where('provider','openai')->value('id');
        $delivery = new Delivery();
        $owner = $delivery->reserve($id,1);
        DB::insert('insert into run_attempts(run_request_id,attempt_no) values (?,1)',[$id]);
        try {
            $delivery->begin($id,1,$owner);
            self::fail();
        } catch (Illuminate\Database\QueryException $e) {
            self::assertSame('23505',$e->getCode());
        }
        self::assertSame(0,$this->post(200)['first_used']);
        self::assertSame(1,Illuminate\Support\Facades\Redis::zcard('quota:live:openai:'.config('runs.quotas.openai.group')));
        Http::assertNothingSent();
    }

    /**
     * В реальном Redis заменяем только часы Lua. Сверяем ожидание за секунду до освобождения и допуск
     * ровно через минуту и сутки, в том числе при уменьшении лимита. Проверяем размер и срок жизни
     * истории.
     */
    public function testExactWindows(): void
    {
        $redis = Illuminate\Support\Facades\Redis::connection();
        $key = uniqid('limits:');
        $call = function (int $second,int $rpm,int $rpd) use ($redis,$key) {
            $lua = str_replace("redis.call('TIME')","{".$second.",0}",file_get_contents(resource_path('quota.lua')));
            return $redis->eval($lua,1,$key,$rpm,$rpd,uniqid());
        };
        self::assertSame(0,$call(100000,2,3));
        self::assertSame(0,$call(100000,2,3));
        self::assertSame(60000,$call(100000,1,3));
        self::assertSame(1000,$call(100059,2,3));
        self::assertSame(0,$call(100060,2,3));
        self::assertSame(86400000,$call(100060,2,1));
        self::assertSame(1000,$call(186399,2,3));
        self::assertSame(0,$call(186400,2,3));
        self::assertSame(2,$redis->zcard($key));
        self::assertGreaterThan(86390,$redis->ttl($key));
    }

    /**
     * Подменённый отказ авторизации блокирует исходную группу. После смены группы старый снимок
     * получает quota_config без второго HTTP-запроса.
     */
    public function testScopeChange(): void
    {
        $this->live(2);
        $run = $this->post(202);
        [$a,$b] = DB::table('run_requests')->where('run_id',$run['id'])->where('provider','openai')->pluck('id');
        Http::fakeSequence()->push([],401);
        (new ExecuteRequest($a,1))->handle(new Delivery(),new Offline());
        self::assertTrue(collect($this->post(200)['waits'])->firstWhere('reason','authentication')['manual']);
        config(['runs.quotas.openai.group'=>uniqid()]);
        (new ExecuteRequest($b,1))->handle(new Delivery(),new Offline());
        self::assertSame('quota_config',DB::table('run_requests')->find($b)->error_code);
        Http::assertSentCount(1);
    }

    /**
     * Имитируем потерю процесса после фиксации допуска без реального HTTP. Исход unknown не возвращает
     * вызов в бюджет и не даёт нового захвата. Неизвестный расход токенов остаётся null.
     */
    public function testLiveLease(): void
    {
        $this->live(2);
        $run = $this->post(202);
        $id = DB::table('run_requests')->where('run_id',$run['id'])->where('provider','openai')->value('id');
        $delivery = new Delivery();
        $owner = $delivery->reserve($id,1);
        self::assertNotNull($delivery->begin($id,1,$owner));
        DB::table('run_requests')->where('id',$id)->update(['lease_until'=>now()]);
        $delivery->recover();
        self::assertNull($delivery->reserve($id,1));
        $status = $this->post(200);
        self::assertSame([1,1,1,null],[$status['unknown'],$status['first_used'],$status['usage']['incomplete'],$status['usage']['total']]);
    }

    /** Запрос через ядро. Ответ списка проверяем до преобразования JSON в массив. */
    private function readHistory(string $url, int $status = 200): array
    {
        $response = $this->http->handle(Request::create($url, server:['HTTP_ACCEPT'=>'application/json']));
        self::assertSame($status, $response->getStatusCode(), $url);
        $body = json_decode($response->getContent(), flags:JSON_THROW_ON_ERROR);
        if (preg_match('~/([^/?]+)(?:\?.*)?$~', $url, $match) && in_array($match[1], ['imports','runs'], true)) {
            $spec = json_decode(file_get_contents(public_path('openapi.json')));
            $operation = $spec->paths->{"/api/projects/{project}/$match[1]"}->get;
            $media = $operation->responses->$status->content->{'application/json'};
            $validator = new Opis\JsonSchema\Validator();
            self::assertTrue($validator->validate($body, $media->schema)->isValid(), $url);
            self::assertTrue($validator->validate($media->example, $media->schema)->isValid());
        }
        return json_decode($response->getContent(), true);
    }

    /** Чужие записи новее обеих своих. Размер страницы не меняет число обращений к БД. */
    public function testHistoryPages(): void
    {
        $project = $this->project;
        $first = $this->post(202);
        $imports = [$this->import];
        $this->import = $this->dataset();
        array_unshift($imports, $this->import);
        $second = $this->post(202, 'second');
        $this->project = DB::scalar('insert into projects default values returning id');
        foreach (['imports','runs'] as $path) {
            self::assertSame(['data'=>[], 'meta'=>['page'=>1,'per_page'=>20,'has_more'=>false]],
                $this->readHistory("/api/projects/$this->project/$path"));
        }
        $this->import = $this->dataset();
        $this->post(202);
        foreach (['imports'=>$imports, 'runs'=>[$second['id'],$first['id']]] as $path=>$ids) {
            $url = "/api/projects/$project/$path";
            DB::enableQueryLog();
            DB::flushQueryLog();
            $one = $this->readHistory("$url?per_page=1");
            $queries = count(DB::getQueryLog());
            DB::flushQueryLog();
            $all = $this->readHistory("$url?per_page=100")['data'];
            self::assertCount($queries, DB::getQueryLog());
            DB::disableQueryLog();
            self::assertSame($ids, array_column($all, 'id'));
            self::assertSame(['data'=>[$all[0]],'meta'=>['page'=>1,'per_page'=>1,'has_more'=>true]], $one);
            self::assertSame(['data'=>[$all[1]],'meta'=>['page'=>2,'per_page'=>1,'has_more'=>false]],
                $this->readHistory("$url?page=2&per_page=1"));
            self::assertSame([], $this->readHistory("$url?page=2147483647&per_page=100")['data']);
            foreach ($all as $row) {
                self::assertSame("$url/".$row['id'], $row['status_url']);
                $detail = $this->readHistory($row['status_url'])['data'];
                if ($path === 'runs') {
                    $this->readHistory($row['report_url']);
                } else {
                    $detail['status_url'] = $row['status_url'];
                }
                self::assertEquals($row, array_intersect_key($detail, $row));
            }
        }
    }

    /** Ошибки маршрутизации, отсутствующий проект и недопустимые параметры страницы. */
    public function testHistoryValidation(): void
    {
        foreach (['imports','runs'] as $path) {
            foreach (['0','-1','01','abc',PHP_INT_MAX,'9223372036854775808'] as $id) {
                self::assertSame('missing', $this->readHistory("/api/projects/$id/$path", 404)['code']);
            }
            foreach (['page=0','page=2147483648','page=1.5','per_page=','per_page=101','per_page[]=1'] as $query) {
                $error = $this->readHistory("/api/projects/$this->project/$path?$query", 422);
                self::assertArrayHasKey(strtok($query,'=['), $error['errors']);
            }
        }
    }

    /** После первого успеха меняем режим, чтобы остальные задания завершились ошибкой без сети. */
    public function testHistoryProgress(): void
    {
        $run = $this->post(202);
        $url = "/api/projects/$this->project/runs";
        foreach (DB::table('run_requests')->where('run_id',$run['id'])->pluck('id') as $id) {
            (new ExecuteRequest($id,1))->handle(new Delivery(),new Offline());
            config(['runs.mode'=>'live']);
            $row = $this->readHistory($url)['data'][0];
            $detail = $this->readHistory($run['status_url'])['data'];
            self::assertEquals($row, array_intersect_key($detail, $row));
            self::assertSame($row['pending'] ? 'running' : 'completed_with_errors', $row['status']);
        }
        self::assertSame([1,3], [$row['succeeded'],$row['failed']]);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        restore_exception_handler();
    }
}
