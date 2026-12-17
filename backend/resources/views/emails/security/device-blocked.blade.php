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
        'title' => 'What a block does',
        'text' => 'The block applies to your account only. The device’s active sessions were ended, and a future sign-in from that device is refused until you lift the block. Clearing browser data creates a new, unrecognised device and does not prove it is the same person.',
        'tone' => 'security',
    ])

    @foreach ($actions as $action)
        @include('emails.partials.button', ['url' => $action['url'] ?? null, 'label' => $action['label'] ?? 'Review blocked devices'])
    @endforeach
@endsection
