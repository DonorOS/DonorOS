<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Your invitation</title>
</head>
<body style="margin: 0; padding: 0; background: #faf9f7; color: #1c1b18; font-family: -apple-system, 'Segoe UI', Helvetica, Arial, sans-serif; font-size: 16px; line-height: 1.55;">
    <div style="max-width: 560px; margin: 0 auto; padding: 32px 24px;">
        <div style="background: #ffffff; border: 1px solid #e4e1da; border-radius: 6px; padding: 32px;">
            <p style="margin: 0 0 4px; font-size: 20px; font-weight: 600;">{{ $organization }}</p>
            <p style="margin: 0 0 24px; color: #67625a; font-size: 13px;">An invitation to DonorOS</p>

            <p style="margin: 0 0 16px;">Hello {{ $name }},</p>

            <p style="margin: 0 0 16px;">You have been given an account in {{ $organization }}'s donor workspace, as {{ $role->getLabel() }}. Choose a password to start using it.</p>

            <p style="margin: 24px 0;">
                <a href="{{ $url }}" style="display: inline-block; background: #1b4d3e; color: #ffffff; text-decoration: none; font-weight: 600; padding: 12px 20px; border-radius: 4px;">Choose your password</a>
            </p>

            <p style="margin: 0; color: #67625a; font-size: 13px;">The link works until {{ $expires->format('F j, Y') }}. If it has stopped working, ask an admin to send the invitation again.</p>
        </div>
    </div>
</body>
</html>
