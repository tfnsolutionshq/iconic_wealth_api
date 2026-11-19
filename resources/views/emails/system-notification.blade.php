@php
    $preheader = $bodyMessage;
@endphp

<x-emails.layout
    :title="$heading"
    :heading="$heading"
    :preheader="$preheader"
>
    <p>Hello {{ $recipientName }},</p>

    <p>{{ $bodyMessage }}</p>

    @if (! empty($details))
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 0 0 24px; background-color: {{ config('iconic.brand.tint_color') }}; border: 1px solid #e5e7eb; border-radius: 10px;">
            @foreach ($details as $label => $value)
                <tr>
                    <td style="padding: 10px 16px; font-size: 13px; color: #6b7280; border-bottom: 1px solid #e5e7eb;">{{ $label }}</td>
                    <td align="right" style="padding: 10px 16px; font-size: 14px; font-weight: 600; color: #111827; border-bottom: 1px solid #e5e7eb;">{{ $value }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    <p>Log in to your {{ config('iconic.brand.name') }} account to view the full details.</p>
</x-emails.layout>
