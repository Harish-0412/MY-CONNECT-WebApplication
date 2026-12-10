<?php

namespace App\Notifications;

use App\Mail\AccountLinkMail;
use Illuminate\Notifications\Notification;

// Sent during the request, not through a queue, so an invitation arrives even
// when the deployment has no queue worker.
final class AccountLink extends Notification
{
    public function __construct(
        private string $token,
        private bool $invitation,
        private ?array $assignment = null,
        private ?string $frontendUrl = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): AccountLinkMail
    {
        $path = $this->invitation ? 'activate' : 'reset-password';
        $params = ['token' => $this->token];
        if (! $this->invitation) {
            $params['email'] = $notifiable->email;
        }

        $minutes = (int) config('identity.invitation_minutes');
        $expiresAt = now('UTC')->addMinutes($minutes)->format('d M Y, H:i \U\T\C');
        $baseUrl = rtrim((string) ($this->frontendUrl ?: config('identity.frontend_url') ?: config('app.url')), '/');

        return new AccountLinkMail(
            recipientEmail: $notifiable->email,
            recipientName: $notifiable->name,
            actionUrl: $baseUrl.'/'.$path.'#'.http_build_query($params, '', '&', PHP_QUERY_RFC3986),
            invitation: $this->invitation,
            employeeId: $this->assignment['employee_id'] ?? null,
            role: $this->assignment['role'] ?? null,
            organization: $this->assignment['organization'] ?? null,
            branch: $this->assignment['branch'] ?? null,
            team: $this->assignment['team'] ?? null,
            expiresAt: $this->invitation ? $expiresAt : null,
            invitationMinutes: $minutes,
            minimumPasswordLength: (int) config('identity.minimum_password_length'),
            requiresMfa: $this->invitation && config('identity.require_mfa')
                && in_array($this->assignment['role'] ?? '', ['super_admin', 'branch_admin'], true),
            supportEmail: (string) config('mail.from.address'),
        );
    }
}
