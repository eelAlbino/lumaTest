<?php

use App\Runs\Retry;
use PHPUnit\Framework\TestCase;

/** Фиксированные часы и разброс. Без сети, БД и ожидания. */
final class RetryTest extends TestCase
{
    /**
     * Фиксируем часы и разброс. Для Retry-After различаем секунды, будущую дату, мусор и переполнение.
     * Проверяем независимые пределы 429 и 5xx, нижнюю границу задержки и отсутствие повторов для
     * сетевой ошибки, отказа, исчерпания средств и успеха.
     */
    public function testIntervals(): void
    {
        foreach (['0'=>0,'0001'=>1,'bad'=>null,'Sun, 06 Nov 1994 08:49:37 GMT'=>37,
            'Sun, 06 Nov 1994 08:48:37 GMT'=>null,'99999999999999999999'=>-1] as $header=>$seconds) {
            self::assertSame($seconds,Retry::seconds((string)$header,784111740));
        }
        foreach ([5,10,20,40,80,160,300,300] as $i=>$seconds) {
            $r = new Retry('rate_limit',null,$i,2,123);
            self::assertSame($seconds*1000+123,$r->pause);
            self::assertSame($i<7,$r->again);
        }
        foreach ([5,20,20] as $i=>$seconds) {
            $r = new Retry('server_error',1,7,$i,0);
            self::assertSame($seconds*1000,$r->delay);
            self::assertSame($i<2,$r->again);
        }
        self::assertSame(1000,(new Retry('rate_limit',0,0,0,0))->delay);
        self::assertSame(900000,(new Retry('server_error',900,0,0,0))->delay);
        foreach (['network','timeout','billing_quota','refusal','malformed',null] as $error) {
            self::assertFalse((new Retry($error,null,0,0,0))->again);
        }
    }
}
