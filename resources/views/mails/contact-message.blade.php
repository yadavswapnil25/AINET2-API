@extends('.mails.layouts.base')

@php
    $title = 'New message from the website';
@endphp

@section('content')
<table style="width: 100%; font-family: Arial, sans-serif; color: #374151;">
    <tr>
        <td>
            <h2 style="margin-bottom: 16px; color: #0f172a;">New message from the Contact Us page</h2>

            <p style="margin: 0 0 12px;">
                Reply to this email to answer {{ $contact['name'] }} directly.
            </p>

            <table style="width: 100%; border-collapse: collapse; margin: 24px 0; border: 1px solid #e2e8f0; overflow: hidden;">
                <thead>
                    <tr>
                        <td colspan="2" style="padding: 12px 16px; background-color: #0f172a; color: #ffffff; font-weight: 700; font-size: 14px; letter-spacing: 0.5px;">
                            Sender
                        </td>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td style="padding: 10px 16px; background-color: #f8fafc; width: 30%; font-weight: 600; color: #475569;">Name</td>
                        <td style="padding: 10px 16px; background-color: #f8fafc; color: #0f172a; font-weight: 600;">{{ $contact['name'] }}</td>
                    </tr>
                    <tr>
                        <td style="padding: 10px 16px; background-color: #ffffff; font-weight: 600; color: #475569;">Email</td>
                        <td style="padding: 10px 16px; background-color: #ffffff; color: #0f172a;">
                            <a href="mailto:{{ $contact['email'] }}" style="color: #1d4ed8;">{{ $contact['email'] }}</a>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 10px 16px; background-color: #f8fafc; font-weight: 600; color: #475569;">Mobile</td>
                        <td style="padding: 10px 16px; background-color: #f8fafc; color: #0f172a;">
                            <a href="tel:{{ $contact['mobile'] }}" style="color: #1d4ed8;">{{ $contact['mobile'] }}</a>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 10px 16px; background-color: #ffffff; font-weight: 600; color: #475569;">Received</td>
                        <td style="padding: 10px 16px; background-color: #ffffff; color: #0f172a;">{{ $contact['received_at'] }}</td>
                    </tr>
                </tbody>
            </table>

            <table style="width: 100%; border-collapse: collapse; margin: 0 0 24px 0; border: 1px solid #e2e8f0;">
                <thead>
                    <tr>
                        <td style="padding: 12px 16px; background-color: #1d4ed8; color: #ffffff; font-weight: 700; font-size: 14px; letter-spacing: 0.5px;">
                            Message
                        </td>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td style="padding: 16px; color: #0f172a; line-height: 1.6;">{!! nl2br(e($contact['message'])) !!}</td>
                    </tr>
                </tbody>
            </table>

            <p style="margin: 0; color: #64748b; font-size: 13px;">
                All messages are also listed in the admin portal under Contact Messages.
            </p>
        </td>
    </tr>
</table>
@endsection
