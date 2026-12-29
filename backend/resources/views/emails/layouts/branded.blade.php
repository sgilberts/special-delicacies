@php
    $brand = $brand ?? [];
    $brandName = $brand['name'] ?? app(\App\Services\RestaurantBranding::class)->name();
    $brandLogo = $brand['logo_url'] ?? null;
    $logoShowsName = (bool) ($brand['logo_shows_name'] ?? false);
    $accent = $brand['accent'] ?? '#BD7048';
    $onAccent = $brand['on_accent'] ?? '#1F1916';
    $brandPhone = $brand['phone'] ?? null;
    $brandEmail = $brand['email'] ?? null;
    $brandAddress = $brand['address'] ?? null;
    $brandCity = $brand['city'] ?? null;
    $brandWebsite = $brand['website'] ?? null;
    $fontBody = "'Inter','Segoe UI',Helvetica,Arial,sans-serif";
    $fontHeadline = "'Plus Jakarta Sans','Segoe UI',Helvetica,Arial,sans-serif";
    $footerPlace = trim(implode(' · ', array_filter([$brandName, $brandCity])));
    $footerContact = trim(implode(' · ', array_filter([$brandAddress, $brandPhone])));
@endphp
<!doctype html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="color-scheme" content="light dark">
    <meta name="supported-color-schemes" content="light dark">
    <title>@yield('title', $brandName)</title>
    <style>
        body { margin: 0; padding: 0; width: 100% !important; }
        table { border-collapse: collapse; }
        img { border: 0; outline: none; text-decoration: none; -ms-interpolation-mode: bicubic; }
        a { text-decoration: none; }
        @media (max-width: 620px) {
            .sd-shell { padding: 16px 10px !important; }
            .sd-card { width: 100% !important; }
            .sd-pad { padding-left: 20px !important; padding-right: 20px !important; }
            .sd-heading { font-size: 24px !important; line-height: 31px !important; }
            .sd-cta { display: block !important; text-align: center !important; }
            .sd-stack { display: block !important; width: 100% !important; text-align: left !important; padding-top: 8px !important; }
        }
        @media (prefers-color-scheme: dark) {
            .sd-body-bg { background-color: #14110F !important; }
            .sd-card { background-color: #1D1815 !important; border-color: #362D27 !important; }
            .sd-inner { background-color: #28211D !important; border-color: #362D27 !important; }
            .sd-text { color: #F5F0EA !important; }
            .sd-muted { color: #B4A89E !important; }
            .sd-footer { background-color: #28211D !important; border-color: #362D27 !important; }
            .sd-rule { border-color: #362D27 !important; }
        }
    </style>
</head>
<body class="sd-body-bg" style="margin:0;padding:0;background-color:#FAF7F2;">
    <div style="display:none;font-size:1px;color:#FAF7F2;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;">@yield('preheader')</div>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="sd-body-bg" bgcolor="#FAF7F2" style="background-color:#FAF7F2;">
        <tr>
            <td align="center" class="sd-shell" style="padding:32px 16px;">
                <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" class="sd-card" bgcolor="#FFFFFF" style="width:600px;max-width:600px;background-color:#FFFFFF;border:1px solid #E8DED3;border-radius:20px;overflow:hidden;">
                    <tr>
                        <td class="sd-pad" style="padding:26px 32px 20px;border-bottom:1px solid #E8DED3;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    <td style="vertical-align:middle;">
                                        @if ($brandLogo && $logoShowsName)
                                            <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                                                <tr>
                                                    <td style="vertical-align:middle;padding-right:10px;">
                                                        <img src="{{ $brandLogo }}" alt="{{ $brandName }} logo" width="40" height="40" style="display:block;width:40px;height:40px;border-radius:10px;">
                                                    </td>
                                                    <td style="vertical-align:middle;">
                                                        <span class="sd-text" style="display:inline-block;font-family:{{ $fontHeadline }};font-size:18px;font-weight:800;letter-spacing:-0.2px;color:#1F1916;">{{ $brandName }}</span>
                                                    </td>
                                                </tr>
                                            </table>
                                        @elseif ($brandLogo)
                                            <img src="{{ $brandLogo }}" alt="{{ $brandName }}" height="44" style="display:block;height:44px;width:auto;max-width:190px;">
                                        @else
                                            <span class="sd-text" style="display:inline-block;font-family:{{ $fontHeadline }};font-size:18px;font-weight:800;letter-spacing:-0.2px;color:#1F1916;">{{ $brandName }}</span>
                                        @endif
                                    </td>
                                    <td align="right" style="vertical-align:middle;">
                                        <span style="display:inline-block;padding:5px 11px;border:1px solid {{ $accent }};border-radius:999px;font-family:{{ $fontBody }};font-size:11px;font-weight:600;letter-spacing:0.08em;text-transform:uppercase;color:{{ $accent }};white-space:nowrap;">@yield('eyebrow', 'Account')</span>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td class="sd-pad" style="padding:32px;">
                            <h1 class="sd-heading sd-text" style="margin:0 0 14px;font-family:{{ $fontHeadline }};font-size:28px;line-height:35px;font-weight:700;letter-spacing:-0.4px;color:#1F1916;">@yield('heading')</h1>
                            <div class="sd-muted" style="font-family:{{ $fontBody }};font-size:15px;line-height:24px;color:#685C53;">@yield('intro')</div>
                            @yield('content')
                        </td>
                    </tr>
                    <tr>
                        <td class="sd-footer sd-pad" bgcolor="#F2ECE4" style="padding:22px 32px;background-color:#F2ECE4;border-top:1px solid #E8DED3;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    <td class="sd-stack" style="vertical-align:top;">
                                        <p class="sd-text" style="margin:0 0 4px;font-family:{{ $fontHeadline }};font-size:13px;font-weight:700;color:#1F1916;">{{ $footerPlace }}</p>
                                        @if ($footerContact !== '')
                                            <p class="sd-muted" style="margin:0;font-family:{{ $fontBody }};font-size:12px;line-height:18px;color:#685C53;">{{ $footerContact }}</p>
                                        @endif
                                    </td>
                                    <td class="sd-stack" align="right" style="vertical-align:top;">
                                        <p class="sd-muted" style="margin:0;font-family:{{ $fontBody }};font-size:12px;line-height:20px;color:#685C53;">
                                            @if ($brandWebsite)
                                                <a href="{{ $brandWebsite }}" style="color:#685C53;text-decoration:underline;">Website</a>
                                            @endif
                                            @if ($brandWebsite && $brandEmail)
                                                <span style="color:#C3B4A5;">·</span>
                                            @endif
                                            @if ($brandEmail)
                                                <a href="mailto:{{ $brandEmail }}" style="color:#685C53;text-decoration:underline;">Concierge Support</a>
                                            @endif
                                        </p>
                                    </td>
                                </tr>
                            </table>
                            <p class="sd-muted" style="margin:14px 0 0;padding-top:12px;border-top:1px solid #E8DED3;font-family:{{ $fontBody }};font-size:11px;line-height:17px;color:#8A7A6D;">
                                This is an automated message from {{ $brandName }}. Please do not reply to this address.
                            </p>
                        </td>
                    </tr>
                </table>
                <p class="sd-muted" style="margin:14px 0 0;font-family:{{ $fontBody }};font-size:11px;line-height:16px;color:#8A7A6D;text-align:center;">
                    {{ $brandName }}@if ($brandCity) · {{ $brandCity }}@endif
                </p>
            </td>
        </tr>
    </table>
</body>
</html>
