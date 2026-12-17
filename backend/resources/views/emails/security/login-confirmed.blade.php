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

    @foreach ($actions as $action)
        @include('emails.partials.button', ['url' => $action['url'] ?? null, 'label' => $action['label'] ?? 'Review your login devices'])
    @endforeach

    <p style="margin:22px 0 0;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:13px;line-height:20px;color:#685C53;">
        Confirming a sign-in records your response in your security history. It does not make an unfamiliar device permanently trusted and it does not change your password, two-factor or passkey settings.
    </p>
@endsection
