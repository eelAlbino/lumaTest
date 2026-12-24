<?php

use App\Imports\ProcessImport;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/ChecksError.php';

/** Настоящие PostgreSQL и диск. Подменяем передачу файла, задание вызываем вручную. */
final class ImportsTest extends TestCase
{
    use ChecksError;

    private $http;
    private int $project;
    private string $path;

    /** Отдельная база позволяет проверять результаты commit. */
    protected function setUp(): void
    {
        $app = require __DIR__.'/../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        self::assertSame('luma_test', DB::scalar('select current_database()'));
        $this->project = DB::scalar('insert into projects default values returning id');
        $this->http = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $this->path = tempnam('/tmp', 'fixture');
    }

    /** Исходник должен пережить любой импорт. */
    protected function tearDown(): void
    {
        unlink($this->path);
        restore_error_handler();
        restore_exception_handler();
    }

    /** Проверяем статус и ссылку отдельно от тела. */
    private function send(string $bytes, string $key, int $status): array
    {
        file_put_contents($this->path, $bytes);
        $file = new UploadedFile($this->path, uniqid(), test: true);
        $request = Request::create("/api/projects/$this->project/imports", 'POST',
            files: ['file' => $file], server: ['CONTENT_TYPE'=>'multipart/form-data',
                'HTTP_ACCEPT'=>'application/json', 'HTTP_IDEMPOTENCY_KEY'=>$key]);
        $response = $this->http->handle($request);
        self::assertSame($status, $response->getStatusCode(), $response->getContent());
        $json = json_decode($response->getContent(), true);
        $codes = [404=>'missing',413=>'large',422=>'invalid',503=>'storage'];
        if (isset($codes[$status])) {
            $this->checkError($response, 'imports', 'post', $status, $codes[$status]);
        }
        if (in_array($status, [200,202], true)) {
            self::assertSame($json['data']['status_url'], $response->headers->get('Location'));
        }
        return $json['data'] ?? $json;
    }

    /**
     * Один файл с BOM, CRLF, пустыми строками, повтором и текстом «0» передаём через HTTP и CLI. Один
     * ключ возвращает прежний импорт, смена регистра создаёт второй. Оба сохраняют пробелы и номера
     * строк, исходник цел. Другие байты под первым ключом дают 409.
     */
    public function testParity(): void
    {
        $bytes = "\u{feff} A \r\n\u{a0}\t\n0\n\n A ";
        $first = $this->send($bytes, 'Demo', 202);
        self::assertSame('pending', $first['status']);
        self::assertSame($first, $this->send($bytes, 'Demo', 200));
        (new ProcessImport($first['id']))->handle();
        foreach (['Demo','demo'] as $key) {
            self::assertSame(0, Artisan::call('prompts:import', [
                'project'=>$this->project, 'file'=>$this->path, '--key'=>$key]));
            self::assertSame($bytes, file_get_contents($this->path));
        }
        $rows = DB::table('prompt_imports')->where('project_id', $this->project)->get();
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            self::assertSame(['ready',3,2,strlen($bytes)], [$row->status,$row->imported_count,$row->skipped_count,$row->byte_offset]);
            self::assertSame([1=>' A ',3=>'0',5=>' A '], DB::table('prompts')->where('import_id',$row->id)
                ->orderBy('line_number')->pluck('content','line_number')->all());
        }
        self::assertSame('idempotency_conflict', $this->send('other', 'Demo', 409)['code']);
    }

    /**
     * Состариваем активную копию и бесхозный файл. Пробная очистка сохраняет сироту, обычная удаляет
     * только её. CLI не перехватывает импорт. За два прохода диспетчер публикует одно задание в
     * Queue::fake, после обработки копия удалена.
     */
    public function testDeliveryAndCleanup(): void
    {
        Illuminate\Support\Facades\Queue::fake();
        $row = $this->send("ok\n", 'active', 202);
        $path = DB::table('prompt_imports')->find($row['id'])->path;
        $orphan = dirname($path).'/'.bin2hex(random_bytes(16)).'.part';
        touch($orphan, time()-9000);
        touch($path, time()-9000);
        Artisan::call('imports:clean', ['--dry-run'=>true]);
        self::assertFileExists($orphan);
        Artisan::call('imports:clean');
        self::assertFileDoesNotExist($orphan);
        self::assertFileExists($path);
        self::assertSame(2, Artisan::call('prompts:import', [
            'project'=>$this->project, 'file'=>$this->path, '--key'=>'active']));
        Artisan::call('work:dispatch', ['--once'=>true]);
        Artisan::call('work:dispatch', ['--once'=>true]);
        Illuminate\Support\Facades\Queue::assertPushed(ProcessImport::class, 1);
        (new ProcessImport($row['id']))->handle();
        self::assertFileDoesNotExist($path);
    }

    /**
     * Проверяем обе позиции ID и регистрацию без вызова контроллера.
     * Для отсутствующей записи ожидаем missing после SQL, для переполнения — 404 до SQL.
     */
    public function testRange(): void
    {
        $routes = app('router')->getRoutes();
        $valid = ['1', '999999999999999999', '1000000000000000000', '9223372036854775806', '9223372036854775807'];
        $invalid = ['0', '01', '-1', '1a', '9223372036854775808', '9999999999999999999', '10000000000000000000'];

        DB::enableQueryLog();
        foreach (array_merge($valid, $invalid) as $id) {
            foreach (['imports', 'runs'] as $resource) {
                $paths = [['POST', "$id/$resource"], ['GET', "$id/$resource"], ['GET', "$id/$resource/1"], ['GET', "1/$resource/$id"]];
                if ($resource === 'runs') {
                    $paths[] = ['GET', "$id/runs/1/report"];
                    $paths[] = ['GET', "1/runs/$id/report"];
                }
                foreach ($paths as [$method, $path]) {
                    try {
                        $routes->match(Request::create('/api/projects/'.$path, $method));
                        $matched = true;
                    } catch (Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
                        $matched = false;
                    }
                    self::assertSame(in_array($id, $valid, true), $matched, "$method $path");
                }
            }
        }

        $base = "/api/projects/$this->project/imports/";
        $request = Request::create($base.'9223372036854775808', server: ['HTTP_ACCEPT'=>'application/json']);
        $overflow = $this->http->handle($request);
        self::assertSame(404, $overflow->getStatusCode());
        self::assertObjectNotHasProperty('code', json_decode($overflow->getContent(), flags: JSON_THROW_ON_ERROR));
        self::assertSame([], DB::getQueryLog());
        $missing = $this->http->handle(Request::create($base.'9223372036854775807'));
        $this->checkError($missing, 'imports/{import}', 'get', 404, 'missing');
        self::assertNotEmpty(DB::getQueryLog());
    }

    /**
     * Для HTTP и CLI сверяем код и номер строки. Пустой файл, неверный UTF-8, NUL, лишний BOM и
     * одиночный CR отклоняются. С CRLF и без него принимаем 16 383 и 16 384 байта UTF-8,
     * отклоняем 16 385. При ошибке на строке 502 остаётся первая пачка. Повтор POST сохраняет статус.
     */
    public function testContent(): void
    {
        $cases = [['','empty',null], [" \n\t",'empty',null], ["a\n\xff",'encoding',2],
            ["\0",'nul',1], ["\n\u{feff}",'bom',2], ["a\rb",'separator',1],
            [str_repeat("a\n\n",250)."lost\nbad\0",'nul',502], [str_repeat('x',1000000),'too_long',1]];
        foreach ([16383 => null, 16384 => null, 16385 => 'too_long'] as $size => $error) {
            $text = str_repeat("\u{00e9}", intdiv($size, 2)).str_repeat('x', $size % 2);
            self::assertSame($size, strlen($text));
            foreach (["\r\n",''] as $end) {
                $cases[] = ["\u{feff}".$text.$end, $error, $error === null ? null : 1];
            }
        }
        foreach ($cases as $i=>[$bytes,$code,$line]) {
            $row = $this->send($bytes, "http$i", 202);
            (new ProcessImport($row['id']))->handle();
            $response = $this->http->handle(Request::create($row['status_url']));
            self::assertSame(200, $response->getStatusCode());
            $data = json_decode($response->getContent(),true)['data'];
            self::assertSame($code?'failed':'ready', $data['status']);
            self::assertSame($code, $data['error']['code'] ?? null);
            self::assertSame($line, $data['error']['line'] ?? null);
            self::assertSame($data['status'], $this->send($bytes,"http$i",200)['status']);
            self::assertSame($code?1:0, Artisan::call('prompts:import', [
                'project'=>$this->project, 'file'=>$this->path, '--key'=>"cli$i"]));
            $cli = DB::table('prompt_imports')->where('project_id',$this->project)->where('idempotency_key',"cli$i")->first();
            self::assertSame([$code,$line], [$cli->error_code,$cli->error_line]);
            if ($line === 502) {
                self::assertSame([250,250], [$data['imported_count'],$data['skipped_count']]);
                self::assertSame(250, DB::table('prompts')->where('import_id',$row['id'])->count());
            }
        }
    }

    /**
     * Удаляем служебную копию и сдвигаем время в PostgreSQL. Немедленная повторная доставка не
     * удваивает счётчик. После третьего сбоя импорт получает ошибку storage.
     */
    public function testStorageFailure(): void
    {
        $row = $this->send('ok','retry',202);
        $query = DB::table('prompt_imports')->where('id',$row['id']);
        unlink($query->first()->path);
        $job = new ProcessImport($row['id']);
        for ($i=1; $i<=3; $i++) {
            (clone $query)->update(['updated_at'=>now()->subMinute()]);
            $job->handle();
            $job->handle();
            self::assertSame($i, (clone $query)->first()->failures);
        }
        self::assertSame('storage', $query->first()->error_code);
    }

    /**
     * Подмена очереди отклоняет push после фиксации захвата. Диспетчер сообщает о сбое, в БД остаётся
     * будущий срок. После его истечения тот же ID снова попадает в очередь.
     */
    public function testLostPublication(): void
    {
        $row = $this->send("ok\n", 'lost', 202);
        Illuminate\Support\Facades\Queue::swap(new class {
            /** Очередь доступна до захвата. */
            public function size(): int { return 0; }

            /** После захвата соединение потеряно. */
            public function push(ProcessImport $job): never { throw new RuntimeException(); }
        });
        self::assertSame(1, Artisan::call('work:dispatch', ['--once'=>true]));
        self::assertTrue(DB::scalar('select next_dispatch_at > now() from prompt_imports where id=?', [$row['id']]));
        DB::table('prompt_imports')->where('id', $row['id'])->update(['next_dispatch_at'=>now()->subMinute()]);
        Illuminate\Support\Facades\Queue::fake();
        Artisan::call('work:dispatch', ['--once'=>true]);
        Illuminate\Support\Facades\Queue::assertPushed(ProcessImport::class, fn ($job) => $job->id === $row['id']);
        (new ProcessImport($row['id']))->handle();
    }

    /**
     * Пустой ключ, пробел, перевод строки, превышение 128 символов и запрос без файла дают 422 без
     * регистрации. Ключ предельной длины проходит, чужой проект получает missing.
     */
    public function testValidation(): void
    {
        foreach (['','bad key',"a\n",str_repeat('a',129)] as $key) {
            $this->send('ok',$key,422);
        }
        $url = "/api/projects/$this->project/imports";
        self::assertSame(422, $this->http->handle(Request::create($url,'POST'))->getStatusCode());
        self::assertSame(0, DB::table('prompt_imports')->where('project_id',$this->project)->count());
        $item = $this->send('ok',str_repeat('A',128),202);
        $other = DB::scalar('insert into projects default values returning id');
        $foreign = Request::create("/api/projects/$other/imports/".$item['id']);
        $this->checkError($this->http->handle($foreign), 'imports/{import}', 'get', 404, 'missing');
        (new ProcessImport($item['id']))->handle();
    }

    /**
     * Подставляем коды PHP для превышения размера и ошибки записи. Ожидаем 413 и 503 по схеме без
     * заполнения диска. С исправным файлом у отсутствующего проекта получаем 404.
     */
    public function testUploadErrors(): void
    {
        foreach ([UPLOAD_ERR_INI_SIZE=>[413,'large'], UPLOAD_ERR_CANT_WRITE=>[503,'storage']] as $error => [$status,$code]) {
            $file = new UploadedFile($this->path, 'demo.txt', error:$error, test:true);
            $request = Request::create("/api/projects/$this->project/imports", 'POST', files:['file'=>$file]);
            $this->checkError($this->http->handle($request), 'imports', 'post', $status, $code);
        }
        $this->project = PHP_INT_MAX;
        $this->send('ok','Demo',404);
    }

    /**
     * Завышаем Content-Length без передачи большого тела. Даже GET состояния и готовности должен
     * вернуть ту же ошибку 413, что и POST, до работы контроллера.
     */
    public function testGlobalSizeLimit(): void
    {
        $base = "/api/projects/$this->project";
        foreach (['GET'=>['/api/ready',"$base/imports/1","$base/runs/1"],
            'POST'=>['/api/projects',"$base/imports","$base/runs"]] as $method => $paths) {
            foreach ($paths as $path) {
                $request = Request::create($path, $method, server:['CONTENT_LENGTH'=>PHP_INT_MAX]);
                // Сравниваем с ответом общего обработчика, документированным для импорта.
                $this->checkError($this->http->handle($request), 'imports', 'post', 413, 'large');
            }
        }
    }

    /**
     * После INSERT прерываем пачку исключением. Строки, смещение и счётчики прогресса откатываются
     * вместе. После паузы две доставки дают один результат из двух строк и одного пропуска.
     */
    public function testRetryAfterRollback(): void
    {
        $row = $this->send("a\n\nb", 'rollback', 202);
        $interrupt = true;
        DB::listen(function ($event) use (&$interrupt) {
            if ($interrupt && str_starts_with($event->sql, 'insert into "prompts"')) {
                $interrupt = false;
                throw new RuntimeException();
            }
        });
        $job = new ProcessImport($row['id']);
        $job->handle();
        $before = DB::table('prompt_imports')->find($row['id']);
        self::assertSame([1,0,0,0], [$before->failures,$before->byte_offset,$before->imported_count,$before->skipped_count]);
        self::assertSame(0, DB::table('prompts')->where('import_id',$row['id'])->count());
        DB::table('prompt_imports')->where('id',$row['id'])->update(['updated_at'=>now()->subMinute()]);
        $job->handle();
        $job->handle();
        $after = DB::table('prompt_imports')->find($row['id']);
        self::assertSame(['ready',0,4,2,1], [$after->status,$after->failures,$after->byte_offset,$after->imported_count,$after->skipped_count]);
    }
}
