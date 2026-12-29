@php($brandName = $brand['name'] ?? app(\App\Services\RestaurantBranding::class)->name())
{{ $brandName }} — {{ $notification->title }}

Hello{{ $greetingName ? ' ' . $greetingName : '' }},

{{ $notification->body ?: 'There is an update on your ' . $brandName . ' account.' }}
@if ($notification->subject_reference)

Reference: {{ $notification->subject_reference }}
@endif
Category: {{ $categoryLabel }}
@if ($actionUrl)

{{ $actionLabel }}:
{!! $actionUrl !!}
@endif

This message reflects the latest recorded state of your {{ strtolower($categoryLabel) }} with {{ $brandName }}.

This is an automated message from {{ $brandName }}. Please do not reply.
