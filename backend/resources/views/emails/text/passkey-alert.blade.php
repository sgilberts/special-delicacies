{{ $brand['name'] }}

{{ $heading }}

{{ $summary }}
@if ($device)
Passkey: {{ $device }}
@endif

{{ $occurredAt }}

{{ $brand['name'] }} only stores the public key of a passkey. Your fingerprint, face and device PIN are verified by your device and are never sent to us.

If you did not make this change, remove the passkey from your account security page and change your password immediately.
