<?php

use App\Providers\OpenAI;
use App\Providers\Gemini;
use App\Providers\Stub;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\TestCase;

/** Только локальные ответы, без DNS и ключей провайдеров. */
final class ProvidersTest extends TestCase
{
    /** Каждый сценарий получает новый HTTP-клиент. */
    protected function setUp(): void
    {
        $app = require __DIR__.'/../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        config(['runs.keys.openai'=>'probe-key','runs.keys.gemini'=>'probe-key']);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        restore_exception_handler();
    }

    /** Снимок содержит лишний контекст для контроля утечек. */
    private function input(): object
    {
        return (object)['model'=>'test-1','content'=>'probe-prompt','brand'=>'private',
            'max_tokens'=>128,'connect_seconds'=>2,'timeout_seconds'=>20];
    }

    /**
     * На подменённых 429 текст всегда говорит о нехватке средств. Только структурный rate_limit_error
     * допускает обычное ожидание, остальные коды означают финансовое ограничение. Маркер ключа не
     * должен попасть в результат.
     */
    public function testBilling(): void
    {
        $sequence = Http::fakeSequence();
        foreach (['credit_balance_exhausted','rate_limit_error','project_spend_limit_exceeded',
            'organization_spend_limit_exceeded','api_key_spend_limit_exceeded',
            'organization_usage_limit_exceeded','insufficient_quota','billing_hard_limit_reached'] as $code) {
            $sequence->push(['error'=>['code'=>$code,'message'=>'insufficient_quota probe-key']],429);
            $result = (new OpenAI())->send($this->input());
            self::assertSame($code==='rate_limit_error' ? 'rate_limit' : 'billing_quota',$result->error);
            self::assertStringNotContainsString('probe-key',json_encode($result));
        }
        Http::assertSentCount(8);
    }

    /**
     * Оба адаптера получают независимые JSON-файлы через Http::fakeSequence. Проверяем по одному POST
     * с нужной авторизацией без поля бренда. В ответе сохраняются границы сообщений, нулевой счётчик,
     * ID, модель и каналы цитирования.
     */
    public function testWire(): void
    {
        $fake = Http::fakeSequence();
        foreach (['openai'=>new OpenAI(),'gemini'=>new Gemini()] as $name=>$adapter) {
            $fake->pushFile(__DIR__."/fixtures/$name.json",200,['x-request-id'=>'req_1']);
            $r = $adapter->send($this->input());
            self::assertNull($r->error);
            self::assertSame('actual',$r->model);
            self::assertSame('res_1',$r->responseId);
            self::assertSame('req_1',$r->requestId);
            self::assertSame(0,array_values($r->usage)[0]);
            self::assertSame($name==='openai' ? [' A B','0'] : ['0 B'],$r->messages);
            self::assertSame($name==='openai' ? ['url_citation'] : ['citation','grounding'],array_column($r->sources,'origin'));
        }
        Http::assertSentCount(2);
        [$a,$g] = Http::recorded()->pluck(0);
        self::assertSame('POST',$a->method());
        self::assertSame('POST',$g->method());
        self::assertSame('https://api.openai.com/v1/responses',$a->url());
        self::assertSame('https://generativelanguage.googleapis.com/v1beta/models/test-1:generateContent',$g->url());
        self::assertTrue($a->hasHeader('Authorization','Bearer probe-key'));
        self::assertTrue($g->hasHeader('x-goog-api-key','probe-key'));
        self::assertSame(['model'=>'test-1','input'=>'probe-prompt','max_output_tokens'=>128,'store'=>false],$a->data());
        self::assertSame(['contents'=>[['parts'=>[['text'=>'probe-prompt']]]],
            'generationConfig'=>['maxOutputTokens'=>128,'candidateCount'=>1]],$g->data());
    }

    /**
     * Подменяем повреждённый JSON, пустой текст, отказ после фрагмента, блокировку входа, фильтрацию и
     * усечение. Ошибка не должна отдавать частичный текст или терять доступные токены. Строка «0»
     * остаётся ответом.
     */
    public function testInvalid(): void
    {
        $fake = Http::fakeSequence();
        $a = new OpenAI();
        $g = new Gemini();
        $part = fn($text)=>['type'=>'output_text','text'=>$text];
        $output = fn(...$parts)=>['status'=>'completed','output'=>[['type'=>'message','role'=>'assistant','content'=>$parts]]];
        foreach ([
            [$a,'{','malformed'],[$g,[],'malformed'],[$a,[],'malformed'],
            [$a,$output($part("x\0")),'malformed'],[$a,$output($part(' ')),'empty'],
            [$a,$output($part('x'),['type'=>'refusal']),'refusal'],
            [$a,['status'=>'incomplete'],'incomplete'],
            [$a,['status'=>'incomplete','incomplete_details'=>['reason'=>'content_filter']],'filtered'],
            [$a,['status'=>'incomplete','incomplete_details'=>['reason'=>'max_output_tokens']],'truncated'],
            [$g,['promptFeedback'=>['blockReason'=>'SAFETY']],'blocked'],
            [$g,['candidates'=>[['finishReason'=>'SAFETY']]],'filtered'],
            [$g,['candidates'=>[['finishReason'=>'MAX_TOKENS']]],'truncated'],
            [$g,['candidates'=>[['finishReason'=>'OTHER']]],'unsupported'],
            [$g,['candidates'=>[['finishReason'=>'STOP']]],'malformed'],
        ] as [$adapter,$body,$error]) {
            if (is_array($body)) {
                $body += ['usage'=>['output_tokens'=>2],'usageMetadata'=>['totalTokenCount'=>2]];
            }
            $fake->push($body);
            $result = $adapter->send($this->input());
            self::assertSame($error,$result->error);
            self::assertSame([],$result->messages);
            self::assertSame(is_array($body) ? [2] : [],array_values($result->usage ?? []));
        }
        $fake->push($output($part('0')));
        self::assertSame(['0'],$a->send($this->input())->messages);
    }

    /**
     * Подменяем ответы Gemini. Различаем ошибки клиента, авторизации, модели, лимита и сервера.
     * Редирект не вызывает второй запрос. Retry-After принимаем в секундах и как HTTP-дату, мусор
     * игнорируем.
     */
    public function testStatuses(): void
    {
        $fake = Http::fakeSequence();
        $adapter = new Gemini();
        foreach ([400=>'bad_request',401=>'authentication',403=>'access_denied',404=>'model_not_found',
            302=>'redirect',429=>'rate_limit',500=>'server_error',502=>'server_error',503=>'server_error',504=>'server_error'] as $status=>$error) {
            $fake->push(['error'=>['status'=>'RESOURCE_EXHAUSTED']],$status,
                ['Location'=>'https://example.org','Retry-After'=>'invalid']);
            $result = $adapter->send($this->input());
            self::assertSame($error,$result->error);
            self::assertNull($result->retrySeconds);
            self::assertNull($result->usage);
        }
        $fake->push([],429,['Retry-After'=>'2'])->push([],429,['Retry-After'=>gmdate(DATE_RFC7231,time()+60)]);
        self::assertSame(2,$adapter->send($this->input())->retrySeconds);
        self::assertGreaterThan(55,$adapter->send($this->input())->retrySeconds);
        Http::assertSentCount(12);
    }

    /**
     * Имитируем обрыв соединения с OpenAI. Нет подтверждения, что запрос не обработан, поэтому
     * категория результата должна быть unknown.
     */
    public function testTimeout(): void
    {
        Http::fake(Http::failedConnection('timeout probe-key'));
        self::assertSame('unknown',(new OpenAI())->send($this->input())->category());
    }

    /**
     * Фиксируем случайные числа и заменяем ожидание проверкой миллисекунд. Проверяем границы успеха,
     * 429 с паузой и 500, затем девять непустых ответов demo без HTTP.
     */
    public function testStub(): void
    {
        $rolls = [91,90,96,100,95,1];
        $stub = new Stub(function ($min,$max) use (&$rolls) {
            return $max===100 ? array_shift($rolls) : $min;
        },fn($ms)=>self::assertSame(100,$ms));
        $input = (object)['stub_mode'=>'random','line_number'=>1,'project_id'=>null];
        foreach ([429,null,500,500,429,null] as $status) {
            $r = $stub->send($input);
            self::assertSame($status,$r->status);
            self::assertSame($status===429 ? 2 : null,$r->retrySeconds);
        }
        $input->stub_mode = 'demo';
        foreach (range(1,9) as $line) {
            $input->line_number = $line;
            self::assertNotEmpty($stub->send($input)->messages);
        }
        Http::assertNothingSent();
    }

    /**
     * До настройки HTTP-подмен проверяем флаг Laravel, запрещающий случайный выход в сеть. Реальный
     * запрос для проверки не нужен.
     */
    public function testStray(): void
    {
        self::assertTrue(Http::preventingStrayRequests());
    }

    /**
     * Разрешаем live только в тестовом объекте. После смены провайдера снимку OpenAI всё ещё нужен
     * собственный ключ. С ключом допуск есть, с пустой моделью снова запрещён.
     */
    public function testMissingKey(): void
    {
        $gate = new class extends \App\Providers\Access {
            protected function liveEnabled(): bool
            {
                return true;
            }
        };
        config(['runs.mode'=>'live','runs.provider'=>'gemini','runs.keys.openai'=>'']);
        $s = $this->input();
        $s->provider = 'openai';
        $s->mode = 'live';
        $s->stub_mode = 'demo';
        $s->synthetic = false;
        self::assertFalse($gate->allows($s));
        config(['runs.keys.openai'=>'probe-key']);
        self::assertTrue($gate->allows($s));
        $s->model = '';
        self::assertFalse($gate->allows($s));
    }

    /**
     * Создаём словарь в PostgreSQL и вызываем demo вразнобой. Номер строки выбирает имя, алиас, домен
     * или конкурента. В сценарии только с конкурентом бренд не должен появиться.
     */
    public function testDictionary(): void
    {
        self::assertSame('luma_test',\Illuminate\Support\Facades\DB::scalar('select current_database()'));
        $name = fn($value)=>['display_name'=>$value,'name_key'=>strtolower($value)];
        $project = (new \App\Projects\CreateProject())([
            ['domain'=>'example.org','names'=>[$name('Acme'),$name('AC')]],
            ['domain'=>null,'names'=>[$name('Other')]],
        ]);
        $stub = new Stub();
        foreach ([8=>'https://example.org',4=>'Other',1=>'Acme',2=>'AC',3=>'example.org',5=>'Other',9=>'Acme'] as $line=>$expected) {
            $r = $stub->send((object)['project_id'=>$project['id'],'stub_mode'=>'demo','line_number'=>$line]);
            self::assertStringContainsString($expected,$r->messages[0]);
            if ($line===4) {
                self::assertStringNotContainsString('Acme',$r->messages[0]);
            }
        }
    }

    /**
     * В подменённом неполном ответе есть кешированные токены и токены рассуждения. Сохраняем
     * детализацию, включая ноль, без повторного прибавления к общему числу.
     */
    public function testUsageDetails(): void
    {
        Http::fakeSequence()->push(['status'=>'incomplete','usage'=>[
            'input_tokens_details'=>['cached_tokens'=>0],'output_tokens_details'=>['reasoning_tokens'=>8],
            'total_tokens'=>10,
        ]]);
        $r = (new OpenAI())->send($this->input());
        self::assertSame(8,$r->usage['output_tokens_details']['reasoning_tokens']);
        self::assertSame(0,$r->usage['input_tokens_details']['cached_tokens']);
        self::assertSame(10,$r->usage['total_tokens']);
    }
}
