<x-emails.layout
    title="New Contact Form Submission"
    heading="New Contact Form Submission"
    preheader="You have received a new message from {{ $fullName }} regarding: {{ $topic }}"
>
    <p>You have received a new message through the contact form. Details are below.</p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 0 0 24px; background-color: {{ config('iconic.brand.tint_color') }}; border: 1px solid #e5e7eb; border-radius: 10px;">
        <tr>
            <td style="padding: 10px 16px; font-size: 13px; color: #6b7280; border-bottom: 1px solid #e5e7eb;">Full Name</td>
            <td align="right" style="padding: 10px 16px; font-size: 14px; font-weight: 600; color: #111827; border-bottom: 1px solid #e5e7eb;">{{ $fullName }}</td>
        </tr>
        <tr>
            <td style="padding: 10px 16px; font-size: 13px; color: #6b7280; border-bottom: 1px solid #e5e7eb;">Email</td>
            <td align="right" style="padding: 10px 16px; font-size: 14px; font-weight: 600; color: #111827; border-bottom: 1px solid #e5e7eb;">
                <a href="mailto:{{ $email }}" style="color: {{ config('iconic.brand.primary_color') }}; text-decoration: none;">{{ $email }}</a>
            </td>
        </tr>
        <tr>
            <td style="padding: 10px 16px; font-size: 13px; color: #6b7280; border-bottom: 1px solid #e5e7eb;">Phone Number</td>
            <td align="right" style="padding: 10px 16px; font-size: 14px; font-weight: 600; color: #111827; border-bottom: 1px solid #e5e7eb;">{{ $phoneNumber }}</td>
        </tr>
        <tr>
            <td style="padding: 10px 16px; font-size: 13px; color: #6b7280;">Topic</td>
            <td align="right" style="padding: 10px 16px; font-size: 14px; font-weight: 600; color: #111827;">{{ $topic }}</td>
        </tr>
    </table>

    <p style="font-size: 13px; font-weight: 600; color: #374151; margin-bottom: 8px;">Message</p>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 0 0 24px; background-color: {{ config('iconic.brand.tint_color') }}; border: 1px solid #e5e7eb; border-radius: 10px;">
        <tr>
            <td style="padding: 16px; font-size: 14px; line-height: 1.7; color: #374151;">{{ $bodyMessage }}</td>
        </tr>
    </table>

    <p style="font-size: 13px; color: #6b7280;">Reply directly to this email to respond to {{ $fullName }}.</p>
</x-emails.layout>
