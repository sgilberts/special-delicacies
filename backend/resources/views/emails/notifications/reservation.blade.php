@extends('emails.layouts.branded', ['title' => $eventLabel])

@section('preheader', $eventLabel . ' — ' . $reservation->reference)

@section('eyebrow', 'Reservation')

@section('heading', $eventLabel)

@section('intro')
    <p style="margin:0 0 6px;">{{ $audience === 'staff' ? 'Hello team,' : 'Hello ' . $reservation->contact_name . ',' }}</p>
    <p style="margin:0;">
        @if ($audience === 'staff')
            Reservation {{ $reservation->reference }} for {{ $reservation->contact_name }} is now {{ str_replace('_', ' ', (string) $reservation->status) }}.
        @else
            Your reservation with {{ $brand['name'] }} is now {{ str_replace('_', ' ', (string) $reservation->status) }}. The details below reflect your booking as it stands in our records.
        @endif
    </p>
@endsection

@section('content')
    @include('emails.partials.details', ['rows' => [
        ['Reference', $reservation->reference],
        ['Date', trim(($reservation->starts_at?->format('D, d M Y H:i') ?? '') . ($reservation->ends_at ? ' – ' . $reservation->ends_at->format('H:i') : ''))],
        ['Party size', $reservation->party_size ? $reservation->party_size . ' guests' : null],
        ['Status', ucfirst(str_replace('_', ' ', (string) $reservation->status))],
    ]])

    @if ($detail)
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="sd-inner" style="width:100%;margin:18px 0 0;background-color:#F2ECE4;border:1px solid #E8DED3;border-radius:12px;">
            <tr>
                <td style="padding:14px 16px;">
                    <p class="sd-muted" style="margin:0;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:13px;line-height:20px;color:#685C53;">{{ $detail }}</p>
                </td>
            </tr>
        </table>
    @endif

    @include('emails.partials.button', ['url' => $actionUrl, 'label' => $audience === 'staff' ? 'Open in reservations' : 'View your reservation'])

    <p style="margin:22px 0 0;font-family:'Inter','Segoe UI',Helvetica,Arial,sans-serif;font-size:13px;line-height:20px;color:#685C53;">
        @if ($audience === 'staff')
            This notification was sent to the restaurant team because a reservation changed state.
        @else
            Need to change something? Reply to this booking through the concierge or call {{ $brand['phone'] ?: 'the restaurant' }}.
        @endif
    </p>
@endsection
