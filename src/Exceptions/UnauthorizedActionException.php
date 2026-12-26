<?php

namespace ESolution\ApprovalFlow\Exceptions;

use ElgiborSolution\Support\Http\ApiResponse;
use ElgiborSolution\Support\Http\PackageRoutes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Thrown when the current actor is not authorized to perform an action.
 *
 * This exception is self-rendering: Laravel will automatically
 * use the render() method to produce a proper JSON response.
 */
class UnauthorizedActionException extends RuntimeException
{
    protected int $statusCode;

    public function __construct(string $message = 'Unauthorized action', int $statusCode = 403, ?\Throwable $previous = null)
    {
        $this->statusCode = $statusCode;
        parent::__construct($message, 0, $previous);
    }

    /**
     * Render the exception into an HTTP response.
     */
    public function render(Request $request): JsonResponse
    {
        // Envelope only on the package's own routes; services called from app routes keep the legacy body.
        if (ApiResponse::enabled() && PackageRoutes::packageOf($request) !== null) {
            return ApiResponse::error($this->getMessage(), $this->statusCode);
        }

        return response()->json([
            'error' => 'Unauthorized',
            'message' => $this->getMessage(),
        ], $this->statusCode);
    }
}
