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

    public function verify(string $challengeId, string $response, string $actorType, string $actorId, string $payloadHash): bool
    {
        // Atomic: count the attempt only on a live challenge bound to this actor + payload, within the limit.
        $claimed = ApprovalChallenge::where('id', $challengeId)
            ->where('actor_type', $actorType)
            ->where('actor_id', $actorId)
            ->where('payload_hash', $payloadHash)
            ->where('is_used', false)
            ->where('expires_at', '>', now())
            ->whereColumn('attempts', '<', 'max_attempts')
            ->increment('attempts');

        if ($claimed === 0) {
            return false;
        }

        $userModel = config('auth.providers.users.model', 'App\\Models\\User');
        $user = class_exists($userModel) ? $userModel::find($actorId) : null;

        if (! $user || ! Hash::check($response, $user->password)) {
            return false;
        }

        // Single-use, also under concurrency
        return ApprovalChallenge::where('id', $challengeId)
            ->where('is_used', false)
            ->update(['is_used' => true, 'used_at' => now()]) === 1;
    }
}
