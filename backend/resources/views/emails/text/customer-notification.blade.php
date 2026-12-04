@php($brandName = $brand['name'] ?? 'Special Delicacies')
{{ $brandName }} — {{ $notification->title }}

Hello{{ $greetingName ? ' ' . $greetingName : '' }},

{{ $notification->body ?: 'There is an update on your ' . $brandName . ' account.' }}
@if ($notification->subject_reference)

Reference: {{ $notification->subject_reference }}
@endif
Category: {{ $categoryLabel }}
@if ($actionUrl)

View in your account:
{!! $actionUrl !!}
@endif

This message reflects the latest recorded state of your {{ strtolower($categoryLabel) }} with {{ $brandName }}.

This is an automated message from {{ $brandName }}. Please do not reply.
