@php
    $accent = $brand['accent'] ?? '#BD7048';
    $onAccent = $brand['on_accent'] ?? '#1F1916';
@endphp
@if (! empty($url))
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:24px 0 0;">
    <tr>
        <td align="center" bgcolor="{{ $accent }}" style="border-radius:999px;background-color:{{ $accent }};">
            <a href="{{ $url }}" class="sd-cta" style="display:inline-block;padding:14px 28px;border-radius:999px;background-color:{{ $accent }};color:{{ $onAccent }};font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:14px;font-weight:700;line-height:20px;letter-spacing:0.01em;text-decoration:none;">{{ $label }}</a>
        </td>
    </tr>
</table>
@endif
