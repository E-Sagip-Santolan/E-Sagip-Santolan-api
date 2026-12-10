<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Your E-Sagip BDRRMC Administrator Account</title>
</head>
<body style="font-family: Arial, sans-serif; color: #1f2937; line-height: 1.6; max-width: 560px; margin: 0 auto; padding: 24px;">
    <h2 style="color: #0f172a; margin-bottom: 12px;">Welcome to E-Sagip BDRRMC Admin Portal</h2>
    <p>Hello {{ $admin->name }},</p>
    <p>A Superadmin has provisioned your E-Sagip administrator account with the following credentials:</p>
    <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 18px; margin: 14px 0;">
        <p style="margin: 4px 0;"><strong>Email:</strong> {{ $admin->email }}</p>
        <p style="margin: 4px 0;"><strong>Temporary Password:</strong> <code style="font-size: 15px; color: #1d4ed8;">{{ $temporaryPassword }}</code></p>
        <p style="margin: 4px 0;"><strong>Role:</strong> {{ strtoupper($admin->role) }}</p>
    </div>
    <p><strong>Next Steps on First Sign-In:</strong></p>
    <ol style="padding-left: 20px;">
        <li>Sign in at the E-Sagip BDRRMC Admin Portal using your email and temporary password.</li>
        <li>Verify your email address using the <strong>6-digit OTP</strong> sent to your inbox.</li>
        <li>Set your own personal password when prompted.</li>
    </ol>
    <p style="color: #6b7280; font-size: 13px;">For security, do not share this temporary password with anyone.</p>
</body>
</html>
