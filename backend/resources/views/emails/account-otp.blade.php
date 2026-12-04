@extends('emails.layouts.branded', ['title' => 'Your verification code'])

@section('preheader', 'Your one-time code expires in ' . $expiresInMinutes . ' minutes.')

@section('eyebrow', 'Account Security')

@section('heading', 'Confirm your email address')

@section('intro')
    <p style="margin:0 0 6px;">Hello,</p>
    <p style="margin:0;">Use this one-time code to {{ $purpose }}. It can be used once and expires in {{ $expiresInMinutes }} minutes.</p>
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

    @include('emails.partials.notice', [
        'title' => 'Never share this code',
        'text' => $brand['name'] . ' staff will never ask you for this code. If someone requests it, do not share it — it gives access to your account.',
        'tone' => 'security',
    ])

    <p style="margin:22px 0 0;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:13px;line-height:20px;color:#685C53;">
        If you did not request this code, you can safely ignore this message — nothing on your account changes.
    </p>
@endsection
