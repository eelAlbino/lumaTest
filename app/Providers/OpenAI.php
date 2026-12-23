<?php

namespace App\Providers;

use Illuminate\Http\Client\Response;

/** Responses API без истории и инструментов. */
final class OpenAI implements Provider
{
    private const BILLING = ['credit_balance_exhausted','project_spend_limit_exceeded',
        'organization_spend_limit_exceeded','api_key_spend_limit_exceeded',
        'organization_usage_limit_exceeded','insufficient_quota','billing_hard_limit_reached'];

    /** Передаём только промпт и настройки генерации. */
    public function send(object $input): Result
    {
        return Transport::post($input,'https://api.openai.com/v1/responses',
            ['Authorization'=>'Bearer '.config('runs.keys.openai')],
            ['model'=>$input->model,'input'=>$input->content,'max_output_tokens'=>$input->max_tokens,'store'=>false],
            $this->parse(...));
    }

    /** Служебные элементы output пропускаем, границы сообщений сохраняем. */
    private function parse(Response $response, Result $result): Result
    {
        $data = $response->object();
        $result->requestId = Result::identifier($response->header('x-request-id'));
        $result->responseId = Result::identifier($data->id ?? null);
        $result->model = Result::identifier($data->model ?? null);
        $result->counters($data->usage ?? null,['input_tokens','output_tokens','total_tokens']);
        foreach (['input_tokens_details'=>'cached_tokens','output_tokens_details'=>'reasoning_tokens'] as $group=>$key) {
            $count = $data->usage->$group->$key ?? null;
            if (is_int($count) && $count>=0) {
                $result->usage[$group][$key] = $count;
            }
        }
        if (!$response->successful()) {
            foreach ([$data->error->code ?? null,$data->error->type ?? null] as $code) {
                if (in_array($code,self::BILLING,true)) {
                    return $result->fail('billing_quota');
                }
            }
            return $result->fail(Transport::error($result->status));
        }
        if (!is_string($data->status ?? null)) {
            return $result->fail('malformed');
        }
        if ($data->status==='incomplete') {
            return $result->fail(match ($data->incomplete_details->reason ?? null) {
                'max_output_tokens'=>'truncated', 'content_filter'=>'filtered', default=>'incomplete',
            });
        }
        if ($data->status!=='completed') {
            return $result->fail('unsupported');
        }
        if (!is_array($data->output ?? null)) {
            return $result->fail('malformed');
        }
        foreach ($data->output as $item) {
            if (!is_string($item->type ?? null)) {
                return $result->fail('malformed');
            }
            if ($item->type!=='message') {
                continue;
            }
            if (($item->role ?? null)!=='assistant' || !is_array($item->content ?? null)) {
                return $result->fail('malformed');
            }
            $text = '';
            foreach ($item->content as $part) {
                if (($part->type ?? null)==='refusal') {
                    return $result->fail('refusal');
                }
                if (($part->type ?? null)!=='output_text') {
                    return $result->fail('unsupported');
                }
                if (!is_string($part->text ?? null)) {
                    return $result->fail('malformed');
                }
                $text .= $part->text;
                foreach (is_array($part->annotations ?? null) ? $part->annotations : [] as $annotation) {
                    if (($annotation->type ?? null)==='url_citation') {
                        $result->cite('url_citation',$annotation->url ?? null);
                    }
                }
            }
            $result->messages[] = $text;
        }
        return $result->complete();
    }
}
