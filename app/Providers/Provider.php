<?php

namespace App\Providers;

/** Одна попытка по зафиксированному снимку, без повторов. */
interface Provider
{
    /** Вход из Delivery::begin после фиксации допуска. */
    public function send(object $input): Result;
}
