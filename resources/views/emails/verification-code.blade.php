<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>E-Sagip Email Verification Code</title>
</head>
<body style="font-family: Arial, sans-serif; color: #1f2937; line-height: 1.6; max-width: 560px; margin: 0 auto; padding: 24px;">
    <h2 style="color: #0f172a; margin-bottom: 12px;">Verify your email address</h2>
    <p>Hello {{ $user->name }},</p>
    <p>Use this 6-digit verification code in the E-Sagip app to verify your email address:</p>
    <p style="font-size: 28px; font-weight: bold; letter-spacing: 6px; color: #1d4ed8; background: #eff6ff; padding: 14px 20px; border-radius: 8px; display: inline-block; margin: 12px 0;">
        {{ $code }}
    </p>
    <p>This code expires in {{ $expiresInMinutes }} minutes and allows up to 5 attempts.</p>
    <p style="color: #6b7280; font-size: 13px;">If you did not request this code, you can safely ignore this email.</p>
</body>
</html>
