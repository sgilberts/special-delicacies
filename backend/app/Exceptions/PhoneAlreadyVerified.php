<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The submitted number is verified on a different account.
 *
 * The response carries a stable code for the interface and nothing about the
 * account that holds the number.
 */
class PhoneAlreadyVerified extends RuntimeException
{
    public const CODE = 'phone_already_verified';

    private const MESSAGE = 'This phone number is already registered and verified on another account.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public function report(): bool
    {
        return false;
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => self::CODE,
            'message' => self::MESSAGE,
            'errors' => ['phone' => [self::MESSAGE]],
        ], 422);
    }
}
