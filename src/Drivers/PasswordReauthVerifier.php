<?php

namespace ESolution\ApprovalFlow\Drivers;

use ESolution\ApprovalFlow\Contracts\AuthVerifier;
use ESolution\ApprovalFlow\Models\ApprovalChallenge;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class PasswordReauthVerifier implements AuthVerifier
{
    public function createChallenge(string $actorType, string $actorId, string $payloadHash): array
    {
        $ttl = (int) config('approval-flow.challenge_ttl_seconds', 300);
        $maxAttempts = (int) config('approval-flow.challenge_max_attempts', 3);

        $challenge = ApprovalChallenge::create([
            'id' => Str::uuid()->toString(),
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'payload_hash' => $payloadHash,
            'max_attempts' => $maxAttempts,
            'expires_at' => now()->addSeconds($ttl),
        ]);

        return [
            'challenge_id' => $challenge->id,
            'expires_at' => $challenge->expires_at->toIso8601String(),
        ];
    }

    public function verify(string $challengeId, string $response): bool
    {
        $challenge = ApprovalChallenge::find($challengeId);

        if (! $challenge || ! $challenge->isValid()) {
            return false;
        }

        // Increment attempt counter
        $challenge->attempts++;
        $challenge->save();

        // Resolve the user and check password
        $userModel = config('auth.providers.users.model', 'App\\Models\\User');

        if (! class_exists($userModel)) {
            return false;
        }

        $user = $userModel::find($challenge->actor_id);

        if (! $user || ! Hash::check($response, $user->password)) {
            return false;
        }

        // Mark as used (single-use)
        $challenge->is_used = true;
        $challenge->used_at = now();
        $challenge->save();

        return true;
    }
}
