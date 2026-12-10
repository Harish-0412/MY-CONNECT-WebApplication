<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Invitation and password-reset mail.
 *
 * The mail tells the recipient their role and what the role can do,
 * so a new member knows what to expect before the first sign-in.
 */
final class AccountLinkMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $recipientEmail,
        public string $recipientName,
        public string $actionUrl,
        public bool $invitation,
        public ?string $employeeId = null,
        public ?string $role = null,
        public ?string $organization = null,
        public ?string $branch = null,
        public ?string $team = null,
        public ?string $expiresAt = null,
        public int $invitationMinutes = 1440,
        public int $minimumPasswordLength = 12,
        public bool $requiresMfa = false,
        public string $supportEmail = '',
    ) {
        $this->to($recipientEmail, $recipientName);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->invitation
                ? 'Your MY CONNECT invitation - ' . $this->roleLabel() . ' access'
                : 'Reset your MY CONNECT password',
            replyTo: $this->supportEmail === '' ? [] : [$this->supportEmail],
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.account-link',
            text: 'mail.account-link-text',
            with: $this->data(),
        );
    }

    private function data(): array
    {
        return [
            'recipientName' => $this->recipientName,
            'actionUrl' => $this->actionUrl,
            'invitation' => $this->invitation,
            'employeeId' => $this->employeeId,
            'roleLabel' => $this->roleLabel(),
            'roleSummary' => $this->roleSummary(),
            'scope' => $this->scope(),
            'abilities' => $this->abilities(),
            'organization' => $this->organization,
            'branch' => $this->branch,
            'team' => $this->team,
            'expiresAt' => $this->expiresAt,
            'hours' => intdiv($this->invitationMinutes, 60),
            'minutes' => $this->invitationMinutes,
            'minimumPasswordLength' => $this->minimumPasswordLength,
            'requiresMfa' => $this->requiresMfa,
            'supportEmail' => $this->supportEmail,
        ];
    }

    private function roleLabel(): string
    {
        return match ($this->role) {
            'super_admin' => 'Super Admin',
            'branch_admin' => 'Branch Admin',
            'team_leader' => 'Team Leader',
            'employee' => 'Employee',
            default => 'Member',
        };
    }

    private function roleSummary(): string
    {
        return match ($this->role) {
            'super_admin' => 'You own this workspace. You control the structure, the people and the audit trail.',
            'branch_admin' => 'You run one branch. You manage its teams, its people, its leads and its schedules.',
            'team_leader' => 'You lead one team. You assign leads, plan shifts and review call work.',
            'employee' => 'You work your own queue. You call contacts and close the leads assigned to you.',
            default => 'You have access to this workspace.',
        };
    }

    private function scope(): string
    {
        return match ($this->role) {
            'super_admin' => 'all branches of this workspace',
            'branch_admin' => 'one branch',
            'team_leader', 'employee' => 'one team',
            default => 'this workspace',
        };
    }

    /**
     * Plain sentences for the mail, built from the permission list of each role.
     *
     * @return list<string>
     */
    private function abilities(): array
    {
        $base = [
            'workspace.read' => 'Open your workspace dashboard.',
            'directory.read' => 'Read the staff directory.',
            'crm.read' => 'View the leads and contacts in your scope.',
            'notification.read' => 'Receive alerts and follow-up notices.',
            'schedule.read' => 'View duty schedules and shifts.',
            'telephony.read' => 'See call records and their outcomes.',
            'telephony.call' => 'Start outbound calls from your number.',
            'telephony.manual_dial' => 'Dial a number that is not in the CRM.',
        ];

        $extra = [
            'structure.read' => 'View the organization structure.',
            'organization.manage' => 'Change workspace settings.',
            'branches.manage' => 'Add, edit and remove branches.',
            'teams.manage' => 'Add, edit and remove teams.',
            'workforce.manage' => 'Invite, edit and deactivate people.',
            'governance.manage' => 'Run readiness and platform checks.',
            'governance.audit.read' => 'Read the administrator audit log.',
            'crm.intake' => 'Add new leads and contacts.',
            'crm.import' => 'Import leads from a spreadsheet.',
            'crm.assign' => 'Assign leads to your people.',
            'privacy.read' => 'View data privacy requests.',
            'privacy.manage' => 'Answer data privacy requests.',
            'notification.manage' => 'Create and manage notification rules.',
            'schedule.manage' => 'Plan shifts and escalation rules.',
            'workflow.override' => 'Override an automatic escalation.',
            'telephony.dispositions.resolve' => 'Resolve call outcomes that need a decision.',
            'telephony.tasks.manage' => 'Manage follow-up tasks from calls.',
        ];

        $role = [
            'super_admin' => ['structure.read', 'organization.manage', 'branches.manage', 'teams.manage',
                'workforce.manage', 'governance.manage', 'governance.audit.read', 'crm.intake',
                'crm.import', 'crm.assign', 'privacy.read', 'privacy.manage', 'notification.manage',
                'schedule.manage', 'workflow.override', 'telephony.dispositions.resolve',
                'telephony.tasks.manage'],
            'branch_admin' => ['structure.read', 'teams.manage', 'workforce.manage', 'crm.intake',
                'crm.import', 'crm.assign', 'privacy.read', 'privacy.manage', 'notification.manage',
                'schedule.manage', 'workflow.override', 'telephony.dispositions.resolve',
                'telephony.tasks.manage'],
            'team_leader' => ['structure.read', 'crm.assign', 'schedule.manage',
                'telephony.dispositions.resolve', 'telephony.tasks.manage'],
            'employee' => [],
        ][$this->role ?? ''] ?? [];

        $lines = [];
        foreach (array_keys($base) as $key) {
            $lines[] = $base[$key];
        }
        foreach ($role as $key) {
            if (isset($extra[$key])) {
                $lines[] = $extra[$key];
            }
        }

        return $lines;
    }
}
