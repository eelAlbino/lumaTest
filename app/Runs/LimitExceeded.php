<?php

namespace App\Runs;

/** Отказ до записи замера. Оба значения измеряются в вызовах. */
final class LimitExceeded extends \RuntimeException
{
    public function __construct(public int $required, public int $limit) {}
}
