<?php

namespace App\Providers;

/** Общая проверка API и worker до открытия попытки. */
class Access
{
    /** Снимок не зависит от текущей модели. Ключ проверяем только для внешней позиции. */
    public function allows(object $s): bool
    {
        if ($s->mode!==config('runs.mode') || !in_array($s->mode,['offline','live'],true)
            || !in_array($s->provider,['openai','gemini','stub'],true)
            || !is_string($s->model) || !preg_match('/^[a-zA-Z0-9._-]{1,100}$/D',$s->model)
            || $s->synthetic!==($s->mode==='offline' || $s->provider==='stub')
            || ($s->provider==='stub' && $s->model!=='stub-v1')
            || !in_array($s->stub_mode,['demo','random'],true)
            || $s->connect_seconds<1 || $s->connect_seconds>$s->timeout_seconds
            || $s->timeout_seconds>30 || $s->max_tokens<1 || $s->max_tokens>65536) {
            return false;
        }
        if ($s->mode==='offline') {
            return true;
        }
        $key = config("runs.keys.$s->provider");
        return $this->liveEnabled() && ($s->provider==='stub'
            || (is_string($key) && preg_match('/^[!-~]+$/D',$key)));
    }

    /** До реализации квот разрешение существует только в тестовом контейнере с fake. */
    protected function liveEnabled(): bool
    {
        return false;
    }
}
