<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;

/** Проверяем контракт установленного драйвера с PostgreSQL без запуска worker. */
final class FailedJobsTest extends TestCase
{
    /**
     * Передаём драйверу исключение об исчерпании попыток. По UUID должны читаться очередь, тело,
     * причина и время отказа. Откатываем запись даже при ошибке проверки.
     */
    public function testFailedDeliveryCanBeFoundByUuid(): void
    {
        $app = require __DIR__.'/../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        self::assertSame('luma_test', DB::scalar('select current_database()'));
        $driver = $app->make('queue.failer');
        self::assertInstanceOf(DatabaseUuidFailedJobProvider::class, $driver);
        $payload = json_encode(['uuid' => (string) Str::uuid()], JSON_THROW_ON_ERROR);
        $uuid = json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['uuid'];
        $start = time();
        DB::beginTransaction();
        try {
            $error = new MaxAttemptsExceededException('probe');
            self::assertSame($uuid, $driver->log('redis', 'probe', $payload, $error));
            $row = $driver->find($uuid);
            self::assertSame($uuid, $row->id);
            self::assertSame('redis', $row->connection);
            self::assertSame('probe', $row->queue);
            self::assertSame($payload, $row->payload);
            self::assertStringContainsString(MaxAttemptsExceededException::class.': probe', $row->exception);
            self::assertGreaterThanOrEqual($start, strtotime($row->failed_at));
            self::assertLessThanOrEqual(time(), strtotime($row->failed_at));
        } finally {
            DB::rollBack();
        }
    }

    /** Возвращаем PHPUnit обработчики, заменённые при загрузке Laravel. */
    protected function tearDown(): void
    {
        restore_error_handler();
        restore_exception_handler();
    }
}
