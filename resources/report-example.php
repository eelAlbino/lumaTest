<?php

// Ручной пример из docs/report.md. Все ответы заглушки разобраны.
$primary = [
    'expected'=>8,'pending'=>1,'in_progress'=>0,'succeeded'=>5,'failed'=>1,'unknown'=>1,
    'analyzed'=>4,'unparsed'=>0,'parse_failed'=>1,'reparse_failed'=>0,'missing_answers'=>0,
    'errors'=>['total'=>2,'failed'=>1,'parse_failed'=>1],'is_partial'=>true,'has_gaps'=>true,
    'coverage'=>0.5,'parser_versions'=>['v1'=>4],'mixed_parser_versions'=>false,
];

return ['data'=>[
    'id'=>73,'project_id'=>42,'import_id'=>15,'mode'=>'live','status'=>'running',
    'brand'=>['id'=>101,'name'=>'Маяк'],
    'summary'=>['expected'=>16,'succeeded'=>13,'analyzed'=>12,'coverage'=>0.75,
        'parser_versions'=>['v1'=>4,'v2'=>8],'mixed_parser_versions'=>true]+$primary,
    'providers'=>[
        $primary+['provider'=>'openai','model'=>'demo','synthetic'=>false,'actual_models'=>[],
            'brand_hits'=>2,'visibility'=>0.5],
        ['provider'=>'stub','model'=>'stub-v1','synthetic'=>true,'actual_models'=>[],
            'expected'=>8,'pending'=>0,'in_progress'=>0,'succeeded'=>8,'failed'=>0,'unknown'=>0,
            'analyzed'=>8,'unparsed'=>0,'parse_failed'=>0,'reparse_failed'=>0,'missing_answers'=>0,
            'errors'=>['total'=>0,'failed'=>0,'parse_failed'=>0],'is_partial'=>false,'has_gaps'=>false,
            'coverage'=>1,'parser_versions'=>['v2'=>8],'mixed_parser_versions'=>false,'brand_hits'=>8,'visibility'=>1],
    ],
    'ranking_scope'=>['providers'=>['openai'],'synthetic'=>false,'expected'=>8,'analyzed'=>4,
        'coverage'=>0.5,'parser_versions'=>['v1'=>4],'mixed_parser_versions'=>false],
    'top_competitors'=>[
        ['id'=>102,'name'=>'А','answers'=>2,'visibility'=>0.5],
        ['id'=>103,'name'=>'Б','answers'=>1,'visibility'=>0.25],
    ],
    'top_domains'=>[
        ['host'=>'mayak.example','answers'=>2,'answer_share'=>0.5],
        ['host'=>'news.example','answers'=>2,'answer_share'=>0.5],
    ],
]];
