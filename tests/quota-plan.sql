-- В luma_test после quota-lab добавляем 100 000 попыток одной группы.
-- Сравниваем планы поиска границ минуты и суток по буферам и числу строк.
-- План оценивается вручную. В конце откатываем синтетические записи.
\set ON_ERROR_STOP on
BEGIN;
INSERT INTO projects DEFAULT VALUES RETURNING id AS project \gset
INSERT INTO prompt_imports(project_id,idempotency_key,path,size_bytes,sha256,status,imported_count,next_dispatch_at)
VALUES (:project,'plan','plan'||:project,200000,'a','ready',100000,now()) RETURNING id AS source \gset
INSERT INTO prompts(import_id,line_number,content) SELECT :source,i,'A' FROM generate_series(1,100000) i;
INSERT INTO runs(project_id,import_id,idempotency_key,mode,expected)
VALUES (:project,:source,'plan','live',200000) RETURNING id AS run \gset
INSERT INTO quota_groups(scope) VALUES ('live:openai:plan');
INSERT INTO run_providers(run_id,position,provider,model,synthetic,timeout_seconds,scope)
VALUES (:run,1,'openai','plan',false,20,'live:openai:plan');
INSERT INTO run_requests(run_id,import_id,prompt_id,provider)
SELECT :run,:source,id,'openai' FROM prompts WHERE import_id=:source;
INSERT INTO run_attempts(run_request_id,attempt_no,scope,admitted_at)
SELECT id,1,'live:openai:plan',statement_timestamp()-row_number() OVER ()*interval '0.8 seconds'
FROM run_requests WHERE run_id=:run;
ANALYZE run_attempts;
SELECT scope FROM quota_groups WHERE scope='live:openai:plan' FOR UPDATE;
EXPLAIN (ANALYZE,BUFFERS)
SELECT greatest(interval '0',
    (SELECT admitted_at FROM run_attempts WHERE scope='live:openai:plan' AND admitted_at>statement_timestamp()-interval '60 seconds'
        ORDER BY admitted_at DESC OFFSET 59 LIMIT 1)+interval '60 seconds'-statement_timestamp(),
    (SELECT admitted_at FROM run_attempts WHERE scope='live:openai:plan' AND admitted_at>statement_timestamp()-interval '24 hours'
        ORDER BY admitted_at DESC OFFSET 99999 LIMIT 1)+interval '24 hours'-statement_timestamp());
ROLLBACK;
