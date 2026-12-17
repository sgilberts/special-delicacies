{{ $brand['name'] }}

{{ $heading }}

Hello{{ $recipientName ? ' '.$recipientName : '' }},

{{ $summary }}
@foreach ($details as $row)
@if (isset($row[1]) && trim((string) $row[1]) !== '')
{{ $row[0] }}: {{ $row[1] }}
@endif
@endforeach
@if ($locationUnavailable)

The approximate location could not be determined for this sign-in. We never guess a city or country.
@endif
@if (! empty($notice))
{{ $notice['title'] ?? 'Please note' }}
{{ $notice['text'] ?? '' }}
@endif
@foreach ($actions as $action)
{{ $action['label'] ?? 'Review your login devices' }}: {{ $action['url'] ?? '' }}
@endforeach

This is an automated security message from {{ $brand['name'] }}. If you do not recognise this activity, review your login devices and change your password immediately.
