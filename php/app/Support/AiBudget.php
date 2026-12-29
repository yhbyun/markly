<?php

namespace App\Support;

use App\Models\User;
use Laravel\Ai\Responses\Data\Usage;

/**
 * Each user may spend config('markly.ai.tokens_per_day') tokens in any 24 hours. The check
 * runs before a model call, so the run that crosses the line still finishes: the budget can
 * be overshot by one question or one analysis, never more.
 */
final class AiBudget
{
    public const MESSAGE = '최근 24시간 동안 쓸 수 있는 AI 사용량을 다 썼습니다. 나중에 다시 시도해주세요';

    public static function limit(): int
    {
        return (int) config('markly.ai.tokens_per_day');
    }

    /** Input plus output tokens of the user's runs in the last 24 hours. */
    public static function used(User $user): int
    {
        return (int) $user->aiUsages()
            ->where('created_at', '>', now()->subDay())
            ->selectRaw('coalesce(sum(input_tokens + output_tokens), 0) as total')
            ->value('total');
    }

    public static function exceeded(User $user): bool
    {
        return self::used($user) >= self::limit();
    }

    public static function record(User $user, string $feature, ?Usage $usage, ?string $model): void
    {
        $user->aiUsages()->create([
            'feature' => $feature,
            'model' => $model,
            'input_tokens' => $usage?->inputTokens ?? 0,
            'output_tokens' => $usage?->outputTokens ?? 0,
        ]);
    }

    /** @return array{used: int, limit: int} */
    public static function summary(User $user): array
    {
        return ['used' => self::used($user), 'limit' => self::limit()];
    }
}
