@props([
    'title' => null,
    'heading' => null,
    'preheader' => null,
])

@php
    $brand = config('iconic.brand');
    $brandName = $brand['name'];
    $primary = $brand['primary_color'];
    $pageTitle = $title ?? $brandName;
@endphp
<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="color-scheme" content="light dark">
    <meta name="supported-color-schemes" content="light dark">
    <title>{{ $pageTitle }}</title>
    <style>
        body { margin: 0; padding: 0; width: 100% !important; background-color: #f3f4f6; }
        table { border-collapse: collapse; }
        td { mso-table-lspace: 0pt; mso-table-rspace: 0pt; }
        img { border: 0; outline: none; text-decoration: none; -ms-interpolation-mode: bicubic; }
        a { color: {{ $primary }}; }
        .email-content p { margin: 0 0 16px; }
        .email-content p:last-child { margin-bottom: 0; }
        .email-preheader { display: none !important; font-size: 1px; line-height: 1px; max-height: 0; max-width: 0; opacity: 0; overflow: hidden; color: #f3f4f6; mso-hide: all; }
        @media only screen and (max-width: 620px) {
            .email-container { width: 100% !important; }
            .email-pad { padding-left: 24px !important; padding-right: 24px !important; }
        }
    </style>
</head>
<body style="margin: 0; padding: 0; background-color: #f3f4f6; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #374151;">

    @if ($preheader)
        <div class="email-preheader">{{ $preheader }}</div>
    @endif

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #f3f4f6;">
        <tr>
            <td align="center" style="padding: 32px 16px;">

                <table role="presentation" class="email-container" width="600" cellpadding="0" cellspacing="0" border="0" style="width: 600px; max-width: 600px; background-color: #ffffff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden;">

                    <tr>
                        <td class="email-pad" style="background-color: {{ $primary }}; padding: 24px 40px;">
                            <span style="display: block; font-size: 18px; font-weight: 700; letter-spacing: 0.3px; color: #ffffff;">{{ $brandName }}</span>
                            @if ($brand['tagline'])
                                <span style="display: block; margin-top: 4px; font-size: 12px; color: rgba(255, 255, 255, 0.85);">{{ $brand['tagline'] }}</span>
                            @endif
                        </td>
                    </tr>

                    <tr>
                        <td class="email-pad" style="padding: 40px;">
                            @if ($heading)
                                <h1 style="margin: 0 0 16px; font-size: 20px; line-height: 1.3; font-weight: 700; color: #111827;">{{ $heading }}</h1>
                            @endif

                            <div class="email-content" style="font-size: 15px; line-height: 1.65; color: #374151;">
                                {{ $slot }}
                            </div>
                        </td>
                    </tr>

                    <tr>
                        <td class="email-pad" style="padding: 24px 40px 32px; border-top: 1px solid #e5e7eb; background-color: #fafafa;">
                            <p style="margin: 0; font-size: 12px; line-height: 1.6; color: #6b7280;">
                                <strong style="color: #374151;">{{ $brandName }}</strong>
                                @if ($brand['address'])
                                    <br>{{ $brand['address'] }}
                                @endif
                                @if ($brand['support_email'])
                                    <br>Need help? Contact <a href="mailto:{{ $brand['support_email'] }}" style="color: {{ $primary }}; text-decoration: none;">{{ $brand['support_email'] }}</a>
                                @endif
                                @if ($brand['website'])
                                    <br><a href="{{ $brand['website'] }}" style="color: {{ $primary }}; text-decoration: none;">{{ $brand['website'] }}</a>
                                @endif
                            </p>
                            <p style="margin: 12px 0 0; font-size: 12px; line-height: 1.6; color: #9ca3af;">
                                &copy; {{ date('Y') }} {{ $brandName }}. All rights reserved.
                                <br>This is an automated message sent regarding activity on your account.
                            </p>
                        </td>
                    </tr>

                </table>

            </td>
        </tr>
    </table>
</body>
</html>
