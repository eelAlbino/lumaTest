<?php

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;

/** Полный HTTP-стек Laravel в процессе PHPUnit и отдельная PostgreSQL без подмен. */
final class ProjectsTest extends TestCase
{
    private Kernel $http;
    private array $examples;

    /** Защищаем рабочую БД от очистки при запуске вне тестового окружения. */
    protected function setUp(): void
    {
        $app = require __DIR__.'/../bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        self::assertSame('luma_test', DB::scalar('select current_database()'));
        DB::statement('TRUNCATE answer_mentions, answer_sources, answers, run_attempts, run_requests, run_providers, runs, prompts, prompt_imports, brand_names, project_brands, projects');
        $this->http = $app->make(Kernel::class);
        $this->examples = require resource_path('project-examples.php');
    }

    /** Убираем обработчики Laravel перед следующим запуском приложения. */
    protected function tearDown(): void
    {
        restore_error_handler();
        restore_exception_handler();
    }

    /** Проверяем статус до разбора тела, чтобы видеть отсутствие маршрута. */
    private function post(array $input, int $status = 201): array
    {
        $request = Request::create('/api/projects', 'POST', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], content: json_encode($input, JSON_THROW_ON_ERROR));
        $response = $this->http->handle($request);
        self::assertSame($status, $response->getStatusCode(), $response->getContent());

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Сравниваем с независимым примером, заменяя только сгенерированные идентификаторы. */
    public function testCreate(): void
    {
        $actual = $this->post($this->examples['create']);
        $expected = $this->examples['created'];
        foreach (['data.id', 'data.brand.id', 'data.competitors.0.id', 'data.competitors.1.id'] as $path) {
            $id = data_get($actual, $path);
            self::assertIsInt($id);
            self::assertGreaterThan(0, $id);
            data_set($expected, $path, $id);
        }
        self::assertSame($expected, $actual);
        $rows = DB::table('brand_names')->orderBy('id')->get();
        self::assertSame([true, false, false, true, true], $rows->pluck('is_primary')->all());
        self::assertSame($expected['data']['brand']['aliases'], $rows->slice(1, 2)->pluck('display_name')->all());
        self::assertSame($expected['data']['brand']['domain'], DB::table('project_brands')
            ->where('id', $expected['data']['brand']['id'])->where('role', 'brand')->value('domain'));
    }

    /** Второе поле указывает на конфликт с брендом. Проект не должен появиться. */
    public function testCollision(): void
    {
        self::assertSame($this->examples['invalid'], $this->post($this->examples['collision'], 422));
        self::assertSame(0, DB::table('projects')->count());
    }

    /** Проверяем типы исходного JSON, защищённые поля, границы и коллизии. */
    public function testInvalidFields(): void
    {
        $base = $this->examples['create'];
        foreach ([
            'brand' => [null, [], 42],
            'brand.domain' => [null, '', 1, "\0a.ru", "a.ru\0", 'https://a.ru', 'user@a.ru', 'a.ru/a',
                'a.ru:80', 'a..ru', 'a.ru..', 'www.ru', 'a.-ru', 'a-.ru', 'a_b.ru', '127.1', '0x.1', "a.ru.\u{ad}.", "a.\u{ad}.ru", '0x7f.01',
                '999.999.999.999', '127.0.0.1', '[::1]', 'www.0xA.2.3.', 'www.１２７。１', 'xn--.ru',
                str_repeat('a', 64).'.ru', str_repeat(str_repeat('b', 63).'.', 3).str_repeat('z', 62)],
            'brand.name' => [false, null, [], " \t", "\0a", "a\0", str_repeat('a', 151)],
            'brand.aliases' => [null, (object) [], 'bad', array_map('strval', range(1, 21))],
            'brand.aliases.0' => [$base['brand']['name'], null, 2, "a\0b"],
            'brand.aliases.1' => [$base['brand']['aliases'][0]],
            'competitors' => [null, (object) [], (object) $base['competitors'], array_map(fn ($n) => ['name' => (string) $n], range(1, 51))],
            'competitors.0' => [null, [], 'invalid'],
            'competitors.0.name' => [$base['brand']['name'], $base['brand']['aliases'][1]],
            'competitors.0.domain' => ['WWW.sever-veter.ru.', false, ''],
            'competitors.1.aliases.0' => [$base['competitors'][0]['name']],
        ] as $path => $values) {
            foreach ($values as $value) {
                $input = $base;
                data_set($input, $path, $value);
                $errors = $this->post($input, 422)['errors'];
                self::assertArrayHasKey($path, $errors, json_encode([$path, $value, $errors]));
            }
        }

        foreach (['', 'brand.', 'competitors.0.'] as $prefix) {
            foreach (['role', 'id', 'project_id', 'other'] as $field) {
                $input = $base;
                data_set($input, $prefix.$field, 'brand');
                self::assertArrayHasKey($prefix.$field, $this->post($input, 422)['errors']);
            }
        }
        foreach (['brand.name', 'brand.domain', 'competitors', 'competitors.0.name'] as $path) {
            $input = $base;
            data_forget($input, $path);
            self::assertArrayHasKey($path, $this->post($input, 422)['errors']);
        }
        self::assertSame(0, DB::table('projects')->count());
    }

    /** NFC и пробелы не различают участников, а разделители сохраняют смысл. */
    public function testUnicode(): void
    {
        $input = [
            'brand' => ['name' => " E\u{301}\u{a0}  X ", 'domain' => 'www.WWW.bücher.de.', 'aliases' => ['EX', 'E-X']],
            'competitors' => [['name' => 'A'], ['name' => 'B', 'domain' => null]],
        ];
        $brand = $this->post($input)['data']['brand'];
        self::assertSame('É X', $brand['name']);
        self::assertSame('xn--bcher-kva.de', $brand['domain']);
        $input['competitors'][0]['domain'] = 'XN--BCHER-KVA.de';
        self::assertArrayHasKey('competitors.0.domain', $this->post($input, 422)['errors']);
        $input['competitors'][0] = ['name' => 'é x'];
        self::assertArrayHasKey('competitors.0.name', $this->post($input, 422)['errors']);
    }

    /** Каждая запись получает свой проект даже при совпадении всего словаря. */
    public function testBrandOnly(): void
    {
        $input = ['brand' => ['name' => 'A', 'domain' => 'a.example'], 'competitors' => []];
        $first = $this->post($input)['data'];
        self::assertSame([], $first['competitors']);
        self::assertNotSame($first['id'], $this->post($input)['data']['id']);
    }

    /** На пределе один запрос на проект, по одному на участника и один на весь словарь. */
    public function testLimits(): void
    {
        $input = ['competitors' => []];
        foreach (range(0, 50) as $i) {
            $member = [
                'name' => str_pad((string) $i, 150, 'x'),
                'aliases' => array_map(fn ($n) => "$i-$n", range(1, 20)),
            ];
            if (!$i) {
                $member['domain'] = str_repeat(str_repeat('b', 63).'.', 3).str_repeat('z', 61);
                $input['brand'] = $member;
            } else {
                $input['competitors'][] = $member;
            }
        }
        DB::enableQueryLog();
        $this->post($input);
        self::assertCount(53, DB::getQueryLog());
        self::assertSame(51, DB::table('project_brands')->count());
        self::assertSame(1071, DB::table('brand_names')->count());
    }


    /** Отдельные прямые записи без внешней транзакции. Проверяем причину отказа PostgreSQL. */
    public function testDatabaseConstraints(): void
    {
        $first = $this->post($this->examples['create'])['data'];
        $second = $this->post($this->examples['create'])['data'];
        $brand = ['project_id' => $first['id'], 'role' => 'brand', 'domain' => 'other.example'];
        $name = [
            'project_id' => $first['id'], 'brand_id' => $first['brand']['id'],
            'display_name' => 'A', 'name_key' => 'a', 'is_primary' => true,
        ];
        $key = DB::table('brand_names')->where('brand_id', $first['brand']['id'])->value('name_key');
        foreach ([
            ['23505', 'project_brands', $brand],
            ['23505', 'project_brands', ['role' => 'competitor', 'domain' => $first['brand']['domain']] + $brand],
            ['23514', 'project_brands', ['role' => 'admin'] + $brand],
            ['23514', 'project_brands', ['domain' => null] + $brand],
            ['23514', 'project_brands', ['domain' => ' '] + $brand],
            ['23505', 'brand_names', $name],
            ['23505', 'brand_names', ['name_key' => $key, 'is_primary' => false] + $name],
            ['23503', 'brand_names', ['project_id' => $second['id'], 'is_primary' => false] + $name],
            ['23514', 'brand_names', ['display_name' => '', 'is_primary' => false] + $name],
            ['23514', 'brand_names', ['name_key' => '', 'is_primary' => false] + $name],
        ] as [$state, $table, $row]) {
            try {
                DB::table($table)->insert($row);
                self::fail($state);
            } catch (Illuminate\Database\QueryException $e) {
                self::assertSame($state, $e->getCode());
            }
        }
    }

    /** Сбой после последней успешной вставки, до commit. Проверяем фактический откат и HTTP 500. */
    public function testRollback(): void
    {
        $inserted = false;
        DB::listen(function ($query) use (&$inserted) {
            if (str_starts_with($query->sql, 'insert into "brand_names"')) {
                $inserted = true;
                throw new RuntimeException('rollback-test');
            }
        });
        $this->post($this->examples['create'], 500);
        self::assertTrue($inserted);
        foreach (['brand_names', 'project_brands', 'projects'] as $table) {
            self::assertSame(0, DB::table($table)->count());
        }
    }

}
