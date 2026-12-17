@extends('emails.layouts.branded', ['title' => $heading])

@section('preheader', $summary)

@section('eyebrow', 'Account Security')

@section('heading', $heading)

@section('intro')
    <p style="margin:0 0 6px;">Hello{{ $recipientName ? ' '.$recipientName : '' }},</p>
    <p style="margin:0;">{{ $summary }}</p>
@endsection

@section('content')
    @include('emails.partials.details', ['rows' => $details])

    @include('emails.partials.notice', [
        'title' => 'Recommended next steps',
        'text' => 'Change your password, review your two-factor authentication and passkeys, and block the device if you still see it in your login devices.',
        'tone' => 'security',
    ])

    @foreach ($actions as $action)
        @include('emails.partials.button', ['url' => $action['url'] ?? null, 'label' => $action['label'] ?? 'Secure my account'])
    @endforeach

    <p style="margin:22px 0 0;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:13px;line-height:20px;color:#685C53;">
        Your other sessions were left signed in so you can review them yourself. Only the reported session was revoked.
    </p>
@endsection
