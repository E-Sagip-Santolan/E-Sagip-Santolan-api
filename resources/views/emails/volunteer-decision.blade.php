<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>E-Sagip Volunteer Application Update</title>
</head>
<body style="font-family: Arial, sans-serif; color: #1f2937; line-height: 1.6; max-width: 560px; margin: 0 auto; padding: 24px;">
    @if ($decision === 'approved')
        <h2 style="color: #15803d; margin-bottom: 12px;">Your Volunteer Account Is Approved</h2>
        <p>Hello {{ $volunteer->name }},</p>
        <p>Good news! Your Barangay Santolan E-Sagip volunteer registration has been verified and approved by BDRRMC.</p>
        <p>You can now open the E-Sagip mobile app to browse open recovery operations, review safety reminders, and join tasks.</p>
    @else
        <h2 style="color: #b91c1c; margin-bottom: 12px;">Your Volunteer Application Needs Updates</h2>
        <p>Hello {{ $volunteer->name }},</p>
        <p>Your Barangay Santolan E-Sagip registration was not approved yet. Please review the items below and resubmit your updated details in the app:</p>
        @if (count($bullets) > 0)
            <ul style="background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: 14px 28px; margin: 14px 0; color: #7f1d1d;">
                @foreach ($bullets as $item)
                    <li style="margin: 6px 0;">{{ $item }}</li>
                @endforeach
            </ul>
        @endif
        <p><strong>How to resubmit:</strong> Open the E-Sagip app, sign in with your account, tap <strong>Fix &amp; Resubmit</strong>, correct the items listed above, and submit again for BDRRMC review.</p>
    @endif
    <p style="color: #6b7280; font-size: 13px;">Barangay Santolan BDRRMC — E-Sagip Volunteer Management System</p>
</body>
</html>
