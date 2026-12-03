<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reset your Special Delicacies password</title>
</head>
<body style="margin:0;padding:0;background:#f6f2ec;font-family:'Segoe UI',Helvetica,Arial,sans-serif;color:#2b2118;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f6f2ec;padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #e7ddd0;">
                    <tr>
                        <td style="background:#7a3e1d;padding:24px 28px;">
                            <p style="margin:0;font-size:12px;letter-spacing:2px;text-transform:uppercase;color:#f2c9a8;font-weight:700;">Special Delicacies</p>
                            <h1 style="margin:6px 0 0;font-size:22px;line-height:28px;color:#ffffff;">Reset your password</h1>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:28px;">
                            <p style="margin:0 0 16px;font-size:15px;line-height:23px;">
                                We received a request to reset the password for your Special Delicacies account.
                                Use the one-time code below to continue.
                            </p>

                            <div style="margin:0 0 20px;padding:18px;border:1px dashed #c9a583;border-radius:12px;background:#fbf6f0;text-align:center;">
                                <p style="margin:0 0 6px;font-size:12px;letter-spacing:1.5px;text-transform:uppercase;color:#8a6a4f;font-weight:700;">Your one-time code</p>
                                <p style="margin:0;font-size:32px;letter-spacing:10px;font-weight:800;color:#7a3e1d;">{{ $code }}</p>
                            </div>

                            @if ($resetUrl)
                                <p style="margin:0 0 20px;text-align:center;">
                                    <a href="{{ $resetUrl }}" style="display:inline-block;padding:12px 24px;border-radius:999px;background:#7a3e1d;color:#ffffff;text-decoration:none;font-size:14px;font-weight:700;">Choose a new password</a>
                                </p>
                            @endif

                            <p style="margin:0 0 8px;font-size:13px;line-height:20px;color:#5b4a3a;">
                                <strong>Purpose:</strong> password recovery for your Special Delicacies account.<br>
                                <strong>Expires:</strong> in {{ $expiresInMinutes }} minutes.<br>
                                <strong>Request reference:</strong> {{ $reference }}
                            </p>

                            <p style="margin:16px 0 0;padding:12px 14px;border-radius:10px;background:#fdf3e7;border:1px solid #f0d8bd;font-size:13px;line-height:20px;color:#7a3e1d;">
                                <strong>Security notice:</strong> Special Delicacies staff will never ask you for this code.
                                Do not share it with anyone. It can be used only once.
                            </p>

                            <p style="margin:18px 0 0;font-size:13px;line-height:20px;color:#5b4a3a;">
                                If you did not request a password reset, you can safely ignore this email — your
                                password will not change. If you receive repeated messages you did not request,
                                contact the restaurant administrator.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:18px 28px;background:#fbf6f0;border-top:1px solid #e7ddd0;">
                            <p style="margin:0;font-size:11px;line-height:17px;color:#8a6a4f;">
                                This is an automated security message from Special Delicacies. Please do not reply.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
