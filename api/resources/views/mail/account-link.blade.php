<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $invitation ? 'Your MY CONNECT invitation' : 'Reset your MY CONNECT password' }}</title>
</head>
<body style="margin:0;padding:0;background:#f4f5f7;font-family:'Segoe UI',Helvetica,Arial,sans-serif;color:#1f2430;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f7;padding:24px 12px;">
  <tr>
    <td align="center">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:620px;background:#ffffff;border:1px solid #e3e6ec;border-radius:10px;overflow:hidden;">
        <tr>
          <td style="background:#12172b;padding:22px 28px;color:#ffffff;">
            <div style="font-size:12px;letter-spacing:2px;color:#9aa6c4;">MY CONNECT</div>
            <div style="font-size:19px;font-weight:600;margin-top:6px;">
              {{ $invitation ? 'Workspace invitation' : 'Password reset request' }}
            </div>
          </td>
        </tr>
        <tr>
          <td style="padding:28px;">
            <p style="margin:0 0 16px;font-size:15px;line-height:1.6;">Hello {{ $recipientName }},</p>

@if ($invitation)
            <p style="margin:0 0 20px;font-size:15px;line-height:1.6;">
              You are invited to join <strong>{{ $organization }}</strong> in MY CONNECT as
              <strong>{{ $roleLabel }}</strong>. Use the button below to set your password and open your account.
            </p>

            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e3e6ec;border-radius:8px;margin:0 0 24px;">
              <tr>
                <td style="padding:14px 18px;font-size:14px;line-height:1.7;">
                  <strong>Your access details</strong><br>
                  Employee ID: <strong>{{ $employeeId }}</strong><br>
                  Role: <strong>{{ $roleLabel }}</strong><br>
                  Workspace: {{ $organization }}<br>
@if ($branch)
                  Branch: {{ $branch }}<br>
@endif
@if ($team)
                  Team: {{ $team }}<br>
@endif
                  Scope: {{ $scope }}
                </td>
              </tr>
            </table>

            <p style="margin:0 0 8px;font-size:15px;line-height:1.6;"><strong>Your role</strong></p>
            <p style="margin:0 0 18px;font-size:14px;line-height:1.6;color:#3b4252;">{{ $roleSummary }}</p>

            <p style="margin:0 0 8px;font-size:15px;line-height:1.6;"><strong>What you can do</strong></p>
            <ul style="margin:0 0 24px;padding-left:20px;font-size:14px;line-height:1.7;color:#3b4252;">
@foreach ($abilities as $ability)
              <li>{{ $ability }}</li>
@endforeach
            </ul>
@else
            <p style="margin:0 0 20px;font-size:15px;line-height:1.6;">
              We received a request to reset the MY CONNECT password for your account.
              Use the button below to choose a new password.
            </p>
@endif

            <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 24px;">
              <tr>
                <td style="background:#2f5bea;border-radius:6px;">
                  <a href="{{ $actionUrl }}" style="display:inline-block;padding:13px 26px;color:#ffffff;font-size:15px;font-weight:600;text-decoration:none;">
                    {{ $invitation ? 'Set my password' : 'Choose a new password' }}
                  </a>
                </td>
              </tr>
            </table>

            <p style="margin:0 0 6px;font-size:13px;line-height:1.6;color:#5b6478;">
              If the button does not work, copy this link into your browser:
            </p>
            <p style="margin:0 0 24px;font-size:12px;line-height:1.6;word-break:break-all;">
              <a href="{{ $actionUrl }}" style="color:#2f5bea;">{{ $actionUrl }}</a>
            </p>

            <p style="margin:0 0 6px;font-size:15px;line-height:1.6;"><strong>Next steps</strong></p>
            <ol style="margin:0 0 24px;padding-left:20px;font-size:14px;line-height:1.7;color:#3b4252;">
              <li>Open the link.</li>
              <li>Set a password with at least {{ $minimumPasswordLength }} characters.</li>
@if ($requiresMfa)
              <li>Set up two-step sign-in with your authenticator app.</li>
@endif
              <li>Sign in to MY CONNECT.</li>
            </ol>

@if ($expiresAt)
            <p style="margin:0 0 20px;font-size:14px;line-height:1.6;color:#5b6478;">
              This link expires on {{ $expiresAt }} ({{ $hours > 1 ? $hours.' hours' : $minutes.' minutes' }} after it was sent).
              It works one time only.
            </p>
@else
            <p style="margin:0 0 20px;font-size:14px;line-height:1.6;color:#5b6478;">
              This link works one time only.
            </p>
@endif

            <p style="margin:0;font-size:13px;line-height:1.6;color:#5b6478;">
              If you did not expect this mail, ignore it or contact your administrator.
@if ($supportEmail)
              Support: <a href="mailto:{{ $supportEmail }}" style="color:#2f5bea;">{{ $supportEmail }}</a>
@endif
            </p>
          </td>
        </tr>
        <tr>
          <td style="background:#f7f8fa;padding:16px 28px;font-size:12px;line-height:1.6;color:#7b8496;border-top:1px solid #e3e6ec;">
            This is an automated message from MY CONNECT. Please do not reply to it.
          </td>
        </tr>
      </table>
    </td>
  </tr>
</table>
</body>
</html>
