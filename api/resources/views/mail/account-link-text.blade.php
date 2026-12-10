MY CONNECT
{{ $invitation ? 'Workspace invitation' : 'Password reset request' }}

Hello {{ $recipientName }},

@if ($invitation)
You are invited to join {{ $organization }} in MY CONNECT as {{ $roleLabel }}.
Use the link below to set your password and open your account.

Your access details
Employee ID: {{ $employeeId }}
Role: {{ $roleLabel }}
Workspace: {{ $organization }}
@if ($branch)
Branch: {{ $branch }}
@endif
@if ($team)
Team: {{ $team }}
@endif
Scope: {{ $scope }}

Your role
{{ $roleSummary }}

What you can do
@foreach ($abilities as $ability)
- {{ $ability }}
@endforeach

@else
We received a request to reset the MY CONNECT password for your account.
Use the link below to choose a new password.

@endif
Set your password
{{ $actionUrl }}

Next steps
1. Open the link.
2. Set a password with at least {{ $minimumPasswordLength }} characters.
@if ($requiresMfa)
3. Set up two-step sign-in with your authenticator app.
@endif
4. Sign in to MY CONNECT.

@if ($expiresAt)
This link expires on {{ $expiresAt }} ({{ $hours > 1 ? $hours.' hours' : $minutes.' minutes' }} after it was sent). It works one time only.
@else
This link works one time only.
@endif

If you did not expect this mail, ignore it or contact your administrator.
@if ($supportEmail)
Support: {{ $supportEmail }}
@endif

This is an automated message from MY CONNECT. Please do not reply to it.
