<?php

namespace ESolution\ApprovalFlow\Contracts;

interface AuthVerifier
{
    /**
     * Create a challenge for instant approval authentication.
     *
     * @param  string  $actorType  The type of the actor (e.g., 'user')
     * @param  string  $actorId  The ID of the actor
     * @param  string  $payloadHash  Hash of the approval payload for binding
     * @return array{challenge_id: string, expires_at: string}
     */
    public function createChallenge(string $actorType, string $actorId, string $payloadHash): array;

    /**
     * Verify a challenge response for instant approval.
     *
     * @param  string  $challengeId  The challenge identifier
     * @param  string  $response  The authentication response (e.g., password)
     * @param  string  $actorType  Must match the actor the challenge was created for
     * @param  string  $actorId  Must match the actor the challenge was created for
     * @param  string  $payloadHash  Must match the payload hash the challenge was created for
     * @return bool True if verification succeeds
     */
    public function verify(string $challengeId, string $response, string $actorType, string $actorId, string $payloadHash): bool;
}
