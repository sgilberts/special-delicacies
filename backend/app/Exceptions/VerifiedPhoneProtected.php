<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** An administrator tried to replace a number its holder has verified. */
class VerifiedPhoneProtected extends RuntimeException
{
    private function __construct(
        string $message,
        private readonly string $reasonCode,
        private readonly string $field,
        private readonly int $status,
    ) {
        parent::__construct($message);
    }

    public static function forbidden(): self
    {
        return new self('The account holder has verified this phone number. Only they, or a colleague with permission to override it, can change it.', 'phone_override_forbidden', 'phone', 403);
    }

    public static function reasonRequired(): self
    {
        return new self('This phone number is verified. Record why it is being changed; the new number must then be verified by the account holder.', 'phone_override_reason_required', 'phone_change_reason', 422);
    }

    public function report(): bool
    {
        return false;
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => $this->reasonCode,
            'message' => $this->getMessage(),
            'errors' => [$this->field => [$this->getMessage()]],
        ], $this->status);
    }
}
