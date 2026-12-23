<?php

use App\Parser\ParseAnswer;
use App\Runs\RegisterRun;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/ChecksError.php';

/** PostgreSQL и ядро Laravel. Ответы заданы, факты строит штатный парсер. */
final class ReportTest extends TestCase
{
    use ChecksError;

    /** Возвращаем обработчики PHPUnit после загрузки Laravel. */
    protected function tearDown(): void
    {
        restore_error_handler();
        restore_exception_handler();
    }

    private $http;
    private int $project;
    private array $ids = [];

    /**
     * Контрольный live на фикстурах. После 500 и 200 остаётся один ответ, три 500 дают один отказ.
     * Имя, алиас и ссылка не умножают попадания. Ссылка только в метаданных даёт источник.
     * Проверяем исключение лидирующей заглушки и пустой рейтинг при отсутствии реальных ответов.
     * В offline обе позиции входят в рейтинг. Отличаем ноль попаданий от отсутствия разбора.
     * Проверяем ожидание, потерянный ответ, ошибки, unknown, оба исхода переразбора,
     * смешанные версии и завершение с потерями. Сверяем статус с GET каждого замера.
     * Повторное чтение после смены настроек сохраняет снимок, чужие и отсутствующие ID дают 404.
     * Транспорт не вызываем. Состояния попыток и версии задаём в БД, факты строит парсер.
     */
    public function testMatrix(): void
    {
        $app = require __DIR__.'/../bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $this->http = $app->make(Illuminate\Contracts\Http\Kernel::class);
        self::assertSame('luma_test', DB::scalar('select current_database()'));
        Http::preventStrayRequests();
        $input = json_decode(file_get_contents(__DIR__.'/fixtures/report/input.json'),true);
        $expected = json_decode(file_get_contents(__DIR__.'/fixtures/report/expected.json'),true);
        $this->project = DB::scalar('insert into projects default values returning id');
        foreach ($input['participants'] as $item) {
            $this->ids[$item['id']] = $this->participant($item);
        }
        $parser = new ParseAnswer();
        foreach ($input['cases'] as $case=>$plan) {
            $run = $this->register(count($plan['openai']));
            if ($plan['mode']==='live') {
                DB::update("update runs set mode='live' where id=?",[$run]);
                DB::update('update run_providers set synthetic=false where run_id=? and position=1',[$run]);
            }
            $requests = DB::select('select q.id,q.provider,p.line_number from run_requests q join prompts p on p.id=q.prompt_id where q.run_id=?',[$run]);
            foreach ($requests as $q) {
                $key = $plan[$q->provider][$q->line_number-1];
                $this->answer($q->id,$input['answers'][$key],$input['parsed'][$key] ?? [],$parser);
            }
            $url = "/api/projects/$this->project/runs/$run";
            $actual = $this->get($url.'/report');
            $progress = $this->get($url);
            self::assertSame($progress['status'],$actual['status']);
            foreach (['pending','in_progress','succeeded','failed','unknown','expected'] as $field) {
                self::assertSame($progress[$field],$actual['summary'][$field]);
            }
            $want = $expected[$case];
            foreach ($want['top_competitors'] as $i=>$entry) {
                $want['top_competitors'][$i]['id'] = $this->ids[$entry['id']];
            }
            foreach (['summary','ranking_scope'] as $field) {
                self::assertEquals($want[$field],array_intersect_key($actual[$field],$want[$field]),$case);
            }
            foreach ($want['providers'] as $i=>$fields) {
                foreach ($fields as $key=>$value) {
                    self::assertArrayHasKey($key,$actual['providers'][$i]);
                    self::assertSame($value,$actual['providers'][$i][$key],"$case $key");
                }
            }
            self::assertSame($want['top_competitors'],$actual['top_competitors'],$case);
            self::assertSame($want['top_domains'],$actual['top_domains'],$case);
            self::assertSame((int) ($case==='incomplete'),$actual['summary']['missing_answers']);
            if ($case==='control') {
                $control = $url.'/report';
                self::assertSame([['model'=>'demo','answers'=>1]],$actual['providers'][0]['actual_models']);
            }
        }
        config(['runs.provider'=>'gemini','runs.model'=>'changed']);
        self::assertSame('openai',$this->get($control)['providers'][0]['provider']);
        $other = DB::scalar('insert into projects default values returning id');
        foreach ([$other,PHP_INT_MAX] as $project) {
            $this->missing("/api/projects/$project/runs/$run/report");
        }
        $this->missing("/api/projects/$this->project/runs/".PHP_INT_MAX.'/report');
        $this->ties($control);
        Http::assertNothingSent();
    }

    /** Проверяем отсечение после сортировки при обратном порядке ID. */
    private function ties(string $url): void
    {
        $id = DB::table('answer_mentions')->where('brand_id',$this->ids[102])->min('run_request_id');
        foreach (range(11,1) as $i) {
            $name = sprintf('demo%02d',$i);
            $brand = $this->participant(['role'=>'competitor','name'=>$name]);
            DB::table('answer_mentions')->insert(['run_request_id'=>$id,'brand_id'=>$brand,'host'=>'demo.example']);
            DB::table('answer_sources')->insert(['run_request_id'=>$id,'host'=>$name.'.example','url'=>'https://'.$name.'.example','origin'=>'text']);
        }
        $report = $this->get($url);
        self::assertCount(10,$report['top_domains']);
        self::assertCount(10,$report['top_competitors']);
        self::assertSame('demo08.example',$report['top_domains'][9]['host']);
        self::assertSame('demo09',$report['top_competitors'][9]['name']);
    }

    /** Создаём словарь с алиасами, ID БД независимы от номеров примера. */
    private function participant(array $item): int
    {
        $id = DB::table('project_brands')->insertGetId(['project_id'=>$this->project,'role'=>$item['role'],'domain'=>$item['domain'] ?? null]);
        foreach ([$item['name'],...($item['aliases'] ?? [])] as $i=>$name) {
            DB::table('brand_names')->insert(['project_id'=>$this->project,'brand_id'=>$id,'is_primary'=>$i===0,
                'display_name'=>$name,'name_key'=>App\Projects\Dictionary::key($name)]);
        }
        return $id;
    }

    /** Реальная регистрация одинаковых строк без загрузки файла. */
    private function register(int $size): int
    {
        $import = DB::scalar("insert into prompt_imports(project_id,idempotency_key,path,size_bytes,sha256,status,imported_count,next_dispatch_at)
            values (?,?,?,3,'a','ready',?,now()) returning id",[$this->project,uniqid(),uniqid(),$size]);
        DB::insert("insert into prompts(import_id,line_number,content) select ?,i,'same' from generate_series(1,?::int) i",[$import,$size]);
        return (new RegisterRun())($this->project,$import,uniqid())[0];
    }

    /** Версии из фикстуры и ошибки переразбора задаём после записи фактов текущим парсером. */
    private function answer(int $id,array $item,array $parse,ParseAnswer $parser): void
    {
        $state = $item['state'] ?? 'succeeded';
        $attempts = $item['attempts'] ?? [];
        $active = $state==='in_flight';
        DB::table('run_requests')->where('id',$id)->update(['status'=>$state,'attempt_no'=>max(1,count($attempts)),
            'owner'=>$active ? (string) Illuminate\Support\Str::uuid() : null,'lease_until'=>$active ? now() : null,
            'first_reserved_at'=>$state==='pending' ? null : now()]);
        foreach ($attempts as $i=>$status) {
            DB::table('run_attempts')->insert(['run_request_id'=>$id,'attempt_no'=>$i+1,'http_status'=>$status,
                'actual_model'=>$status===200 ? 'demo' : null]);
        }
        if (!isset($item['text'])) {
            return;
        }
        $sources = array_map(fn ($url)=>compact('url'),$item['metadata'] ?? []);
        DB::table('answers')->insert(['run_request_id'=>$id,'content'=>$item['text'],'synthetic'=>true,
            'messages'=>json_encode([$item['text']]),'sources'=>json_encode($sources)]);
        if (isset($parse['version'])) {
            $parser->afterCommit($id);
            DB::update('update answers set parser_version=? where run_request_id=?',[(int) substr($parse['version'],1),$id]);
        }
        if (isset($parse['error'])) {
            DB::update("update answers set parse_error='parse_failed' where run_request_id=?",[$id]);
        }
    }

    /** Получаем публичную форму без обращения к сети. */
    private function get(string $url): array
    {
        $response = $this->http->handle(Request::create($url));
        self::assertSame(200,$response->getStatusCode());
        return json_decode($response->getContent(),true)['data'];
    }

    /** Одна схема для чужого и отсутствующего ресурса. */
    private function missing(string $url): void
    {
        $this->checkError($this->http->handle(Request::create($url)),'runs/{run}/report','get',404,'missing');
    }
}
