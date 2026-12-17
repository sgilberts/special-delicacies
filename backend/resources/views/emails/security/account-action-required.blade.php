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
        'text' => 'Change your password, review your two-factor authentication and remove any passkey you do not recognise. Then sign out every other device from your login devices page.',
        'tone' => 'security',
    ])

    @foreach ($actions as $action)
        @include('emails.partials.button', ['url' => $action['url'] ?? null, 'label' => $action['label'] ?? 'Secure my account'])
    @endforeach
@endsection
