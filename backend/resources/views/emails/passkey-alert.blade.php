@extends('emails.layouts.branded', ['title' => $heading])

@section('preheader', $summary)

@section('eyebrow', 'Account Security')

@section('heading', $heading)

@section('intro')
    <p style="margin:0 0 6px;">Hello,</p>
    <p style="margin:0;">{{ $summary }}</p>
@endsection

@section('content')
    @if ($device)
        <p style="margin:18px 0 0;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:13px;line-height:20px;color:#685C53;">
            Passkey: <strong>{{ $device }}</strong>
        </p>
    @endif

    <p style="margin:18px 0 0;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:12px;line-height:18px;color:#8A7A6D;">
        {{ $occurredAt }}
    </p>

    @include('emails.partials.notice', [
        'title' => 'Your biometrics stay on your device',
        'text' => $brand['name'] . ' only stores the public key of a passkey. Your fingerprint, face and device PIN are verified by your device and are never sent to us.',
        'tone' => 'security',
    ])

    <p style="margin:22px 0 0;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:13px;line-height:20px;color:#685C53;">
        If you did not make this change, remove the passkey from your account security page and change your password immediately.
    </p>
@endsection
