<?php

return [
    'mode'=>env('RUN_MODE', 'offline'),
    'provider'=>env('RUN_PROVIDER', 'openai'),
    'model'=>env('RUN_MODEL', 'offline-v1'),
    'max_tokens'=>filter_var(env('RUN_MAX_TOKENS',512),FILTER_VALIDATE_INT),
    'connect_seconds'=>filter_var(env('RUN_CONNECT_SECONDS',3),FILTER_VALIDATE_INT),
    'timeout_seconds'=>filter_var(env('RUN_TIMEOUT_SECONDS',20),FILTER_VALIDATE_INT),
    'stub_mode'=>env('STUB_MODE','demo'),
    'keys'=>['openai'=>env('OPENAI_API_KEY'),'gemini'=>env('GEMINI_API_KEY')],
];
