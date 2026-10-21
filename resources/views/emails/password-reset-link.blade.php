@php
    $brandName = config('iconic.brand.name');
    $primary = config('iconic.brand.primary_color');
    $preheader = 'Reset your ' . $brandName . ' password. This link expires in ' . $expiresInMinutes . ' minutes.';
@endphp

<x-emails.layout
    title="Reset your password"
    heading="Reset your password"
    :preheader="$preheader"
>
    <p>Hello {{ $firstName }},</p>

    <p>We received a request to reset the password for your {{ $brandName }} account. Click the button below to choose a new password.</p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 0 0 24px;">
        <tr>
            <td align="center">
                <a href="{{ $resetUrl }}" style="display: inline-block; background-color: {{ $primary }}; color: #ffffff; font-size: 15px; font-weight: 600; text-decoration: none; padding: 14px 32px; border-radius: 8px;">Reset password</a>
            </td>
        </tr>
    </table>

    <p>This link expires in {{ $expiresInMinutes }} minutes and can only be used once.</p>

    <p>If you did not request a password reset, no action is needed and your password will remain unchanged.</p>

    <p style="font-size: 13px; color: #6b7280;">If the button does not work, copy and paste this link into your browser:<br>
        <a href="{{ $resetUrl }}" style="color: {{ $primary }}; word-break: break-all;">{{ $resetUrl }}</a>
    </p>
</x-emails.layout>
