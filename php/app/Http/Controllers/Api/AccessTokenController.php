<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Personal access tokens for MCP clients. The plain token is shown once, in the create response;
 * the database keeps only its SHA-256 hash.
 */
class AccessTokenController extends Controller
{
    /** A user may keep this many tokens, one per client or machine. */
    public const MAX = 10;

    public function index(Request $request): JsonResponse
    {
        $tokens = $request->user()->tokens()->latest('id')->get()
            ->map(fn (PersonalAccessToken $token) => self::present($token));

        return response()->json($tokens);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:50']]);
        $user = $request->user();

        if ($user->tokens()->count() >= self::MAX) {
            return response()->json(['message' => '토큰은 '.self::MAX.'개까지 만들 수 있습니다. 쓰지 않는 토큰을 먼저 삭제해주세요'], 422);
        }

        $created = $user->createToken($data['name']);

        return response()->json([
            ...self::present($created->accessToken),
            'plainTextToken' => $created->plainTextToken,
        ], 201);
    }

    public function destroy(Request $request, int $token): Response
    {
        $request->user()->tokens()->whereKey($token)->firstOrFail()->delete();

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private static function present(PersonalAccessToken $token): array
    {
        return [
            'id' => $token->id,
            'name' => $token->name,
            'lastUsedAt' => $token->last_used_at?->toIso8601String(),
            'createdAt' => $token->created_at->toIso8601String(),
        ];
    }
}
