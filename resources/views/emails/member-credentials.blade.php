@php
    $brandName = config('iconic.brand.name');
    $primary = config('iconic.brand.primary_color');
    $heading = $isInvite ? 'Activate your account' : 'Reset your password';
    $button = $isInvite ? 'Set your password' : 'Reset password';
@endphp

<x-emails.layout
    :title="$heading"
    :heading="$heading"
    :preheader="$heading . ' — this link expires in ' . $expiresInMinutes . ' minutes.'"
>
    <p>Hello {{ $firstName }},</p>

    @if ($isInvite)
        <p>Your {{ $brandName }} account is ready. Click the button below to set your password, then sign in with your email address.</p>
    @else
        <p>An administrator has reset the password on your {{ $brandName }} account. Your old password no longer works. Click the button below to choose a new one.</p>
    @endif

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 0 0 24px;">
        <tr>
            <td align="center">
                <a href="{{ $url }}" style="display: inline-block; background-color: {{ $primary }}; color: #ffffff; font-size: 15px; font-weight: 600; text-decoration: none; padding: 14px 32px; border-radius: 8px;">{{ $button }}</a>
            </td>
        </tr>
    </table>

    <p>This link expires in {{ $expiresInMinutes }} minutes and can only be used once. If it has expired, use "Forgot password" on the sign-in page to get a new one.</p>

    <p style="font-size: 13px; color: #6b7280;">If the button does not work, copy and paste this link into your browser:<br>
        <a href="{{ $url }}" style="color: {{ $primary }}; word-break: break-all;">{{ $url }}</a>
    </p>
</x-emails.layout>
