<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

class DigestController extends Controller
{
    /** The switch in the user menu. */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate(['enabled' => ['required', 'boolean']]);
        $request->user()->forceFill(['weekly_digest' => $validated['enabled']])->save();

        return response()->json(['weeklyDigest' => $request->user()->weekly_digest]);
    }

    /**
     * The link in the mail. It only asks: mail scanners open links to check them, and a GET that
     * unsubscribed would turn the digest off before the user read it.
     */
    public function show(User $user): Response
    {
        return Inertia::render('Unsubscribe', ['email' => $user->email, 'unsubscribed' => ! $user->weekly_digest]);
    }

    /** The button on that page posts to the same signed URL. */
    public function destroy(User $user): HttpResponse
    {
        $user->forceFill(['weekly_digest' => false])->save();

        return response()->noContent();
    }
}
