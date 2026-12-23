<?php

namespace App\Providers;

use Illuminate\Http\Client\Response;

/** Один кандидат generateContent без поиска. */
final class Gemini implements Provider
{
    /** Модель проверена до допуска, ключ передаётся только в заголовке. */
    public function send(object $input): Result
    {
        return Transport::post($input,
            "https://generativelanguage.googleapis.com/v1beta/models/$input->model:generateContent",
            ['x-goog-api-key'=>config('runs.keys.gemini')],
            ['contents'=>[['parts'=>[['text'=>$input->content]]]],
                'generationConfig'=>['maxOutputTokens'=>$input->max_tokens,'candidateCount'=>1]],
            $this->parse(...));
    }

    /** Проверяем блокировку входа даже при отсутствии candidates. */
    private function parse(Response $response, Result $result): Result
    {
        $data = $response->object();
        $result->requestId = Result::identifier($response->header('x-request-id'));
        $result->responseId = Result::identifier($data->responseId ?? null);
        $result->model = Result::identifier($data->modelVersion ?? null);
        $result->counters($data->usageMetadata ?? null,['promptTokenCount','candidatesTokenCount',
            'cachedContentTokenCount','thoughtsTokenCount','toolUsePromptTokenCount','totalTokenCount']);
        if (!$response->successful()) {
            foreach (is_array($data->error->details ?? null) ? $data->error->details : [] as $detail) {
                if (in_array($detail->reason ?? null,['BILLING_DISABLED','BILLING_NOT_ACTIVE','BILLING_QUOTA_EXCEEDED'],true)) {
                    return $result->fail('billing_quota');
                }
            }
            return $result->fail(Transport::error($result->status));
        }
        if (isset($data->promptFeedback->blockReason)) {
            return $result->fail('blocked');
        }
        if (!is_array($data->candidates ?? null) || count($data->candidates)!==1) {
            return $result->fail('malformed');
        }
        $candidate = $data->candidates[0];
        $reason = $candidate->finishReason ?? null;
        if ($reason!=='STOP') {
            return $result->fail(match ($reason) {
                null=>'malformed', 'MAX_TOKENS'=>'truncated',
                'SAFETY','RECITATION','BLOCKLIST','PROHIBITED_CONTENT','SPII','IMAGE_SAFETY'=>'filtered',
                default=>'unsupported',
            });
        }
        if (!is_array($candidate->content->parts ?? null)) {
            return $result->fail('malformed');
        }
        $text = '';
        foreach ($candidate->content->parts as $part) {
            if (($part->thought ?? false)===true) {
                continue;
            }
            if (!is_string($part->text ?? null) || ($part->thought ?? false)!==false) {
                return $result->fail('unsupported');
            }
            $text .= $part->text;
        }
        $result->messages[] = $text;
        $sources = $candidate->citationMetadata->citationSources ?? [];
        foreach (is_array($sources) ? $sources : [] as $source) {
            $result->cite('citation',$source->uri ?? null);
        }
        $chunks = $candidate->groundingMetadata->groundingChunks ?? [];
        foreach (is_array($chunks) ? $chunks : [] as $chunk) {
            $result->cite('grounding',$chunk->web->uri ?? null);
        }
        return $result->complete();
    }
}
