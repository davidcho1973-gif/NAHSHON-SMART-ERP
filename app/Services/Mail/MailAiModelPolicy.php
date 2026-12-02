<?php

namespace App\Services\Mail;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Carbon\Carbon;
use RuntimeException;

/** Only stable flagship Astra aliases are auto-promoted; dates/previews/specialized models are excluded. */
class MailAiModelPolicy
{
    public const BASELINE = 'gpt-6.2-astra';

    public function model(): string
    {
        $state = DB::table('mail_ai_model_policy')->where('purpose', 'mail')->first();
        if (! $state || Carbon::parse($state->checked_at)->lt(now()->subDay())) {
            $state = $this->refresh();
        }
        if (! $state?->model) {
            throw new RuntimeException('[AI_AUTH] 최신 GPT 모델의 사용 권한·크레딧·호환성을 확인하지 못했습니다. 모델 확인 결과를 확인해 주세요.');
        }
        return $state->model;
    }

    public function refresh(): ?object
    {
        return Cache::lock('mail-ai-model-refresh', 180)->block(1, function () {
            $state = DB::table('mail_ai_model_policy')->where('purpose', 'mail')->first();
            if ($state && Carbon::parse($state->checked_at)->gt(now()->subDay())) return $state;
            $candidate = null;
            $values = ['checked_at' => now()->toIso8601String(), 'status' => 'check_failed'];
            try {
                $key = (string) config('services.openai.api_key');
                if ($key === '') throw new RuntimeException('OpenAI key missing');
                $base = rtrim((string) config('services.openai.endpoint', 'https://api.openai.com'), '/');
                $models = Http::withToken($key)->timeout(30)->get($base.'/v1/models')->throw()->json('data', []);
                $candidates = array_values(array_filter(array_column($models, 'id'), fn ($id) => is_string($id)
                    && preg_match('/^gpt-(\d+(?:\.\d+)?)-astra$/D', $id)
                    && version_compare($this->version($id), $this->version(self::BASELINE), '>=')));
                usort($candidates, fn ($a, $b) => version_compare($this->version($b), $this->version($a)));
                $candidate = $candidates[0] ?? null;
                if (! $candidate) throw new RuntimeException('No supported flagship alias available');
                if ($candidate !== ($state->model ?? null)) {
                    // Public synthetic fixture only. No company document is sent to an unverified candidate.
                    $response = Http::withToken($key)->timeout(120)->post($base.'/v1/chat/completions', [
                        'model' => $candidate, 'store' => false, 'reasoning_effort' => 'low',
                        'messages' => [['role' => 'user', 'content' => 'Synthetic test: 36 half-inch valves and 6 three-quarter-inch valves. Return total quantity and the explicitly stated inspection date 2026-12-11.']],
                        'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'compatibility', 'strict' => true,
                            'schema' => ['type' => 'object', 'additionalProperties' => false,
                                'properties' => ['quantity' => ['type' => 'integer'], 'date' => ['type' => 'string']], 'required' => ['quantity', 'date']]]],
                    ])->throw();
                    $answer = json_decode((string) $response->json('choices.0.message.content'), true, 512, JSON_THROW_ON_ERROR);
                    if (($answer['quantity'] ?? null) !== 42 || ($answer['date'] ?? null) !== '2026-12-11'
                        || $response->json('choices.0.finish_reason') !== 'stop') throw new RuntimeException('Compatibility check failed');
                    $values += ['model' => $candidate, 'verified_at' => now()->toIso8601String()];
                }
                $values['status'] = 'verified';
            } catch (\Throwable $e) {
                // Preserve last verified model; do not expose provider bodies or choose a cheaper fallback silently.
                $values['status'] = $state?->model ? 'retained_previous' : 'check_failed';
            }
            $values['candidate'] = $candidate;
            DB::table('mail_ai_model_policy')->updateOrInsert(['purpose' => 'mail'], $values);
            return DB::table('mail_ai_model_policy')->where('purpose', 'mail')->first();
        });
    }

    private function version(string $id): string { return substr($id, 4, -6); }
}
