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

    @if ($locationUnavailable)
        @include('emails.partials.notice', [
            'title' => 'About the location',
            'text' => 'The approximate location could not be determined for this sign-in. We never guess a city or country.',
            'tone' => 'muted',
        ])
    @endif

    @foreach ($actions as $action)
        @include('emails.partials.button', ['url' => $action['url'] ?? null, 'label' => $action['label'] ?? 'Review your devices'])
    @endforeach

    <p style="margin:22px 0 0;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:13px;line-height:20px;color:#685C53;">
        Was this you? If you do not recognise this activity, review your login devices and change your password immediately.
    </p>
@endsection
