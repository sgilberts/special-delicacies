@extends('emails.layouts.branded', ['title' => $notification->title])

@section('preheader', $notification->title . ($notification->subject_reference ? ' — ' . $notification->subject_reference : ''))

@section('eyebrow', $categoryLabel)

@section('heading', $notification->title)

@section('intro')
    <p style="margin:0 0 6px;">Hello{{ $greetingName ? ' ' . $greetingName : '' }},</p>
    <p style="margin:0;">{{ $notification->body ?: 'There is an update on your ' . $brand['name'] . ' account.' }}</p>
@endsection

@section('content')
    @include('emails.partials.details', ['rows' => [
        ['Reference', $notification->subject_reference],
        ['Category', $categoryLabel],
        ['Recorded', optional($notification->created_at)->format('D, d M Y H:i')],
    ]])

    @include('emails.partials.button', ['url' => $actionUrl, 'label' => 'View in your account'])

    <p style="margin:22px 0 0;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:13px;line-height:20px;color:#685C53;">
        This message reflects the latest recorded state of your {{ strtolower($categoryLabel) }} with {{ $brand['name'] }}.
        The same update is available in your notification centre.
    </p>
@endsection
