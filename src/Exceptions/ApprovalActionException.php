<?php

namespace ESolution\ApprovalFlow\Exceptions;

use ElgiborSolution\Support\Contracts\ApiException;
use ElgiborSolution\Support\Http\ApiResponse;
use ElgiborSolution\Support\Http\PackageRoutes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A refused 2.1 workflow action with a stable code. Envelope on (package routes): the laravel-support
 * envelope with `code`; otherwise {"error": CODE, "message": ...}.
 */
class ApprovalActionException extends RuntimeException implements ApiException
{
    public function __construct(string $message, private readonly string $errorCode, private readonly int $status = 422, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** The task was already acted on, expired, or belongs to a finished round (concurrent or stale action). */
    public static function taskNotActionable(string $message = 'This task can no longer be acted on.'): self
    {
        return new self($message, 'APPROVAL_TASK_NOT_ACTIONABLE', 409);
    }

    /** The request changed concurrently, or is no longer in a state that allows the action. */
    public static function conflict(string $message = 'The request was changed concurrently; reload and retry.', ?\Throwable $previous = null): self
    {
        return new self($message, 'APPROVAL_CONFLICT', 409, $previous);
    }

    public static function returnNotAllowed(): self
    {
        return new self('This step does not allow returning the request for revision.', 'APPROVAL_RETURN_NOT_ALLOWED', 422);
    }

    public static function resubmitLimit(int $max): self
    {
        return new self("The request was already resubmitted {$max} time(s), the limit for this workflow.", 'APPROVAL_RESUBMIT_LIMIT', 422);
    }

    public static function notReturned(): self
    {
        return new self('Only a returned request can be resubmitted.', 'APPROVAL_NOT_RETURNED', 409);
    }

    public static function returnedUseResubmit(): self
    {
        return new self('This record has a request returned for revision; resubmit it instead.', 'APPROVAL_RETURNED', 409);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function render(Request $request): ?JsonResponse
    {
        if (ApiResponse::enabled() && PackageRoutes::packageOf($request) !== null) {
            return null; // laravel-support renders the envelope with the code
        }

        return response()->json(['error' => $this->errorCode, 'message' => $this->getMessage()], $this->status);
    }
}
