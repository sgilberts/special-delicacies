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
            Device: <strong>{{ $device }}</strong>
        </p>
    @endif

    <p style="margin:18px 0 0;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:12px;line-height:18px;color:#8A7A6D;">
        {{ $occurredAt }}
    </p>

    @include('emails.partials.notice', [
        'title' => 'Never share your codes',
        'text' => $brand['name'] . ' staff will never ask you for an authenticator code or a recovery code. If someone does, do not share it.',
        'tone' => 'security',
    ])

    <p style="margin:22px 0 0;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:13px;line-height:20px;color:#685C53;">
        If you did not make this change, contact us immediately and change your password.
    </p>
@endsection
