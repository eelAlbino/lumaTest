<?php

return [
    'mode'=>env('RUN_MODE', 'offline'),
    'provider'=>env('RUN_PROVIDER', 'openai'),
    'model'=>env('RUN_MODEL', 'offline-v1'),
];
