@php($brandName = $brand['name'] ?? app(\App\Services\RestaurantBranding::class)->name())
{{ $brandName }} — {{ $eventLabel }} ({{ $reservation->reference }})

{{ $audience === 'staff' ? 'Hello team,' : 'Hello ' . $reservation->contact_name . ',' }}

{{ $eventLabel }}.

Reference: {{ $reservation->reference }}
Date: {{ $reservation->starts_at?->format('D, d M Y H:i') }}@if ($reservation->ends_at) – {{ $reservation->ends_at->format('H:i') }}@endif
Party size: {{ $reservation->party_size }}
Status: {{ ucfirst(str_replace('_', ' ', (string) $reservation->status)) }}
@if ($detail)

{{ $detail }}
@endif
@if ($actionUrl)

{{ $audience === 'staff' ? 'Open in reservations' : 'View your reservation' }}:
{!! $actionUrl !!}
@endif

This is an automated message from {{ $brandName }}. Please do not reply.
