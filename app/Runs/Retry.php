<?php

namespace App\Runs;

/** Чистое решение для уже классифицированного ответа. Задержки в миллисекундах. */
final readonly class Retry
{
    public int $delay;
    public int $pause;
    public bool $again;
    public ?string $block;

    /** Счётчики до текущей ошибки. Для слишком длинного заголовка нужна ручная проверка. */
    public function __construct(?string $error, ?int $seconds, int $rates, int $servers, int $jitter)
    {
        $rate = $error==='rate_limit';
        $server = $error==='server_error';
        $this->block = match (true) {
            in_array($error,['billing_quota','authentication'],true) => $error,
            ($rate || $server) && $seconds===-1 => 'retry_after_overflow',
            default => null,
        };
        // Чередование 429 и 5xx не обнуляет счётчики. Таймаут не подтверждает
        // отказ провайдера, поэтому повтор мог бы оплатить одну генерацию дважды.
        $this->again = !$this->block && (($rate && $rates<7) || ($server && $servers<2));
        $minimum = $rate ? max(1,$seconds ?? min(300,5 * 2**$rates)) : max($servers ? 20 : 5,$seconds ?? 0);
        $this->delay = ($rate || $server) && !$this->block ? $minimum*1000+$jitter : 0;
        $this->pause = $rate ? $this->delay : 0;
    }

    /** null — нет применимого срока, -1 — срок за пределами поддерживаемых дат. */
    public static function seconds(?string $value, int $now): ?int
    {
        if (!$value && $value!=='0') {
            return null;
        }
        if (ctype_digit($value)) {
            $digits = ltrim($value,'0');
            return strlen($digits)>12 || (int)$digits>253402300796-$now ? -1 : (int)$digits;
        }
        $date = \DateTimeImmutable::createFromFormat(DATE_RFC7231,$value,new \DateTimeZone('UTC'));
        $delta = $date ? $date->getTimestamp()-$now : 0;
        return $delta>0 && $date->format(DATE_RFC7231)===$value ? $delta : null;
    }
}
