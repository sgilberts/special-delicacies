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
        'title' => 'Approximate location only',
        'text' => 'The location shown is derived from the network address of the connection. It is approximate and is not the device’s exact physical position. A VPN, corporate network or mobile carrier can report a different place from where you are standing.',
        'tone' => 'muted',
    ])

    @foreach ($actions as $action)
        @include('emails.partials.button', ['url' => $action['url'] ?? null, 'label' => $action['label'] ?? 'Review this sign-in'])
    @endforeach

    <p style="margin:22px 0 0;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:13px;line-height:20px;color:#685C53;">
        If this was you, confirm it so we stop asking. If it was not, report it and the session will be revoked immediately.
    </p>
@endsection
