@php($brandName = $brand['name'] ?? app(\App\Services\RestaurantBranding::class)->name())
{{ $brandName }} — your verification code

Hello,

Use this one-time code to {{ $purpose }}:

    {{ $code }}

It expires in {{ $expiresInMinutes }} minutes and can be used once.

Never share this code. {{ $brandName }} staff will never ask you for it.

If you did not request this code, you can safely ignore this message.

This is an automated message from {{ $brandName }}. Please do not reply.
@if (! empty($brand['website']))
{!! $brand['website'] !!}
@endif
