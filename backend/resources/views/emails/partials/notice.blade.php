@php
    $tone = $tone ?? 'muted';
    $accent = $brand['accent'] ?? '#BD7048';
    $border = $tone === 'security' ? '#E8DED3' : '#E8DED3';
    $background = $tone === 'security' ? '#FBF4EC' : '#FFFFFF';
@endphp
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;margin:22px 0 0;background-color:{{ $background }};border:1px solid {{ $border }};border-radius:12px;">
    <tr>
        <td style="padding:16px 18px;border-left:3px solid {{ $accent }};border-radius:12px;">
            @if (! empty($title))
                <p class="sd-text" style="margin:0 0 4px;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:13px;font-weight:700;line-height:19px;color:#1F1916;">{{ $title }}</p>
            @endif
            <p class="sd-muted" style="margin:0;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:13px;line-height:20px;color:#685C53;">{{ $text }}</p>
        </td>
    </tr>
</table>
