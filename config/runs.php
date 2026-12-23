<?php

// Пустые и логические значения нельзя превращать в нулевой предел.
$number = static function ($value): ?int {
    return (is_string($value) || is_int($value)) && preg_match('/^(0|[1-9][0-9]{0,8})$/D',(string)$value)
        ? (int)$value : null;
};
$quotas = [];
foreach (['OPENAI','GEMINI','STUB'] as $name) {
    $quotas[strtolower($name)] = [
        'group'=>env($name.'_QUOTA_GROUP','default'),
        'rpm'=>$number(env($name.'_RPM',$name==='STUB' ? 60000 : 60)),
        'rpd'=>$number(env($name.'_RPD',100000)),
    ];
}

return [
    'enabled'=>env('LLM_LIVE_ENABLED',false)===true,
    'limit'=>$number(env('LLM_MAX_LIVE_REQUESTS_PER_RUN',100)),
    'quotas'=>$quotas,
    'mode'=>env('RUN_MODE', 'offline'),
    'provider'=>env('RUN_PROVIDER', 'openai'),
    'model'=>env('RUN_MODEL', 'offline-v1'),
    'max_tokens'=>filter_var(env('RUN_MAX_TOKENS',512),FILTER_VALIDATE_INT),
    'connect_seconds'=>filter_var(env('RUN_CONNECT_SECONDS',3),FILTER_VALIDATE_INT),
    'timeout_seconds'=>filter_var(env('RUN_TIMEOUT_SECONDS',20),FILTER_VALIDATE_INT),
    'stub_mode'=>env('STUB_MODE','demo'),
    'keys'=>['openai'=>env('OPENAI_API_KEY'),'gemini'=>env('GEMINI_API_KEY')],
];
