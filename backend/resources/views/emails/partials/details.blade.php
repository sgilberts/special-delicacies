@php
    $rows = array_values(array_filter($rows ?? [], fn ($row) => isset($row[1]) && trim((string) $row[1]) !== ''));
@endphp
@if (count($rows) > 0)
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="sd-inner" bgcolor="#F2ECE4" style="width:100%;margin:22px 0 0;background-color:#F2ECE4;border:1px solid #E8DED3;border-radius:12px;">
    <tr>
        <td style="padding:8px 18px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                @foreach ($rows as $row)
                    <tr>
                        <td class="sd-muted" style="padding:11px 0;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:13px;line-height:19px;color:#685C53;vertical-align:top;{{ $loop->last ? '' : 'border-bottom:1px solid #E8DED3;' }}">{{ $row[0] }}</td>
                        <td class="sd-text" align="right" style="padding:11px 0 11px 12px;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:13px;line-height:19px;font-weight:600;color:#1F1916;vertical-align:top;{{ $loop->last ? '' : 'border-bottom:1px solid #E8DED3;' }}">{{ $row[1] }}</td>
                    </tr>
                @endforeach
            </table>
        </td>
    </tr>
</table>
@endif
