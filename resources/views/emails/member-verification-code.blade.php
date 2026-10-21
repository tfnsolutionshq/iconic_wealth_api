@php
    $preheader = 'Your ' . config('iconic.brand.name') . ' verification code expires in ' . $expiresInMinutes . ' minutes.';
@endphp

<x-emails.layout
    title="Verify your email"
    heading="Verify your email"
    :preheader="$preheader"
>
    <p>Hello {{ $firstName }},</p>

    <p>Use the code below to verify your email address and continue your {{ config('iconic.brand.name') }} registration:</p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 0 0 24px;">
        <tr>
            <td align="center" style="background-color: {{ config('iconic.brand.tint_color') }}; border: 1px solid #e5e7eb; border-radius: 10px; padding: 20px;">
                <span style="font-family: 'Courier New', Courier, monospace; font-size: 32px; font-weight: 700; letter-spacing: 8px; color: {{ config('iconic.brand.primary_color') }};">{{ $code }}</span>
            </td>
        </tr>
    </table>

    <p>Enter this code to complete the next step of your registration. It expires in {{ $expiresInMinutes }} minutes.</p>

    <p>If you did not request this code, you can safely ignore this email.</p>
</x-emails.layout>
