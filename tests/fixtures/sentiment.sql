-- Только для пустой одноразовой базы. Идентификаторы начинаются с единицы.
INSERT INTO projects DEFAULT VALUES;
INSERT INTO prompt_imports(project_id,idempotency_key,sha256,size_bytes,path,status,next_dispatch_at)
VALUES(1,'probe',repeat('0',64),0,'probe','ready',now());
INSERT INTO prompts(import_id,line_number,content) SELECT 1,i,'probe' FROM generate_series(1,:total) i;
INSERT INTO runs(project_id,import_id,idempotency_key,mode,expected) VALUES(1,1,'probe','offline',:total*2);
INSERT INTO quota_groups(scope) VALUES('probe');
INSERT INTO run_providers(run_id,position,provider,model,synthetic,timeout_seconds,scope)
VALUES(1,1,'stub','demo',true,1,'probe');
INSERT INTO run_requests(run_id,import_id,prompt_id,provider,status)
SELECT 1,1,id,'stub','succeeded' FROM prompts;
INSERT INTO answers(run_request_id,content,synthetic,messages,sources)
SELECT id,'probe-'||id,true,jsonb_build_array('probe-'||id),'[]' FROM run_requests WHERE id<=:initial;
