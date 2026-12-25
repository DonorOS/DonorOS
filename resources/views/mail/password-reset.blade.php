<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Choose a new password</title>
</head>
<body style="margin: 0; padding: 0; background: #f6f7f5; color: #111111; font-family: -apple-system, 'Segoe UI', Helvetica, Arial, sans-serif; font-size: 16px; line-height: 1.55;">
    <div style="max-width: 560px; margin: 0 auto; padding: 32px 24px;">
        <div style="background: #ffffff; border: 1px solid #e3e7e4; border-radius: 16px; padding: 32px;">
            <p style="margin: 0 0 4px; font-size: 20px; font-weight: 600;">{{ $organization }}</p>
            <p style="margin: 0 0 24px; color: #5c6661; font-size: 13px;">Your DonorOS account</p>

            <p style="margin: 0 0 16px;">Hello {{ $name }},</p>

            <p style="margin: 0 0 16px;">Someone asked to choose a new password for your account in {{ $organization }}'s donor workspace. If that was you, use the button below.</p>

            <p style="margin: 24px 0;">
                <a href="{{ $url }}" style="display: inline-block; background: #1b4d3e; color: #ffffff; text-decoration: none; font-weight: 600; padding: 12px 20px; border-radius: 10px;">Choose a new password</a>
            </p>

            <p style="margin: 0; color: #5c6661; font-size: 13px;">The link works for {{ $minutes }} minutes, and once. If you did not ask for it, nothing has changed and you can ignore this message.</p>
        </div>
    </div>
</body>
</html>
