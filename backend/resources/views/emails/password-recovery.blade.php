@extends('emails.layouts.branded', ['title' => 'Reset your password'])

@section('preheader', 'Use your one-time code to choose a new password. It expires in ' . $expiresInMinutes . ' minutes.')

@section('eyebrow', 'Account Security')

@section('heading', 'Reset your password')

@section('intro')
    <p style="margin:0 0 6px;">Hello,</p>
    <p style="margin:0;">We received a request to reset the password for your {{ $brand['name'] }} account. Use the button below, or the one-time code, to choose a new password.</p>
@endsection

@section('content')
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;margin:24px 0 0;background-color:#FBF4EC;border:1px dashed {{ $brand['accent'] ?? '#BD7048' }};border-radius:12px;">
        <tr>
            <td align="center" style="padding:22px 18px;">
                <p style="margin:0 0 8px;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:11px;font-weight:600;letter-spacing:0.14em;text-transform:uppercase;color:#8A7A6D;">Your one-time code</p>
                <p style="margin:0;font-family:'JetBrains Mono','SFMono-Regular',Consolas,monospace;font-size:34px;line-height:40px;font-weight:700;letter-spacing:10px;color:#1F1916;">{{ $code }}</p>
                <p style="margin:8px 0 0;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:12px;line-height:18px;color:#685C53;">Expires in {{ $expiresInMinutes }} minutes · single use</p>
            </td>
        </tr>
    </table>

    @if ($resetUrl)
        @include('emails.partials.button', ['url' => $resetUrl, 'label' => 'Reset Password Now'])

        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="sd-inner" style="width:100%;margin:20px 0 0;background-color:#FFFFFF;border:1px solid #E8DED3;border-radius:12px;">
            <tr>
                <td style="padding:14px 16px;">
                    <p style="margin:0 0 6px;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:12px;font-weight:600;line-height:18px;color:#685C53;">Or open the secure password recovery link below:</p>
                    <a href="{{ $resetUrl }}" style="font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:12px;line-height:18px;color:#685C53;text-decoration:underline;word-break:break-all;">{{ $resetUrl }}</a>
                </td>
            </tr>
        </table>
    @endif

    @include('emails.partials.details', ['rows' => [
        ['Purpose', 'Password recovery'],
        ['Expires', 'In ' . $expiresInMinutes . ' minutes'],
        ['Request reference', $reference],
    ]])

    @include('emails.partials.notice', [
        'title' => 'Didn’t request this password reset?',
        'text' => 'You can safely ignore this message. Your ' . $brand['name'] . ' account and saved payment methods remain secure. Staff will never ask you for this code.',
        'tone' => 'security',
    ])

    <p style="margin:20px 0 0;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:13px;line-height:20px;color:#685C53;">
        This code and link can be used only once. If you receive repeated messages you did not request, contact the restaurant administrator.
    </p>
@endsection
