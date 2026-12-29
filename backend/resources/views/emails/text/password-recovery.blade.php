@php($brandName = $brand['name'] ?? app(\App\Services\RestaurantBranding::class)->name())
{{ $brandName }} — reset your password

Hello,

We received a request to reset the password for your {{ $brandName }} account.

Your one-time code:

    {{ $code }}

It expires in {{ $expiresInMinutes }} minutes and can be used once.
@if ($resetUrl)

Reset your password:
{!! $resetUrl !!}
@endif

Request reference: {{ $reference }}

Didn't request this password reset? You can safely ignore this message. Your account and saved payment methods remain secure. {{ $brandName }} staff will never ask you for this code.

This is an automated message from {{ $brandName }}. Please do not reply.
