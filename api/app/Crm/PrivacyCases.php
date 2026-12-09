<?php

namespace App\Crm;

use App\Identity\WorkforceAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class PrivacyCases
{
    public const KINDS = ['access', 'correction', 'erasure', 'opt_out', 'withdrawal'];

    public const CHANNELS = ['call', 'sms', 'email', 'whatsapp'];

    public const PURPOSES = ['marketing', 'service', 'research'];

    public const STATES = ['granted', 'withdrawn', 'opted_out'];

    public const TRANSITIONS = [
        'received' => ['verifying', 'rejected'],
        'verifying' => ['approved', 'rejected'],
        'approved' => ['fulfilled', 'rejected'],
        'rejected' => [],
        'fulfilled' => [],
    ];

    public function __construct(private WorkforceAccess $access, private ContactPhones $phones) {}

    public function open(stdClass $actor, array $input): array
    {
        return DB::transaction(function () use ($actor, $input): array {
            DB::table('organizations')->where('id', $actor->organization_id)->lockForUpdate()->first();
            $branch = DB::table('branches')->where('organization_id', $actor->organization_id)
                ->whereIn('id', $this->access->branches($actor)->pluck('id'))
                ->where('id', $input['branch_id'])->first();
            abort_unless($branch, 404);
            $contact = null;
            $index = null;
            if (isset($input['contact_id'])) {
                $contact = DB::table('crm_contacts')->where('branch_id', $branch->id)
                    ->where('id', $input['contact_id'])->first(['id', 'name', 'phone_index_id']);
                abort_unless($contact, 404);
                $index = $contact->phone_index_id;
            } elseif (isset($input['phone'])) {
                $number = $this->phones->normalize($input['phone'], strtoupper($input['country'] ?? ''));
                $index = $this->phones->lookup($actor->organization_id, $number);
                if ($index !== null) {
                    $matches = DB::table('crm_contacts')->where('branch_id', $branch->id)
                        ->where('phone_index_id', $index)->whereNull('erased_at')->get(['id', 'name']);
                    $contact = $matches->count() === 1 ? $matches->first() : null;
                }
            }
            $now = now('UTC');
            $id = (string) Str::ulid();
            DB::table('crm_privacy_requests')->insert([
                'id' => $id, 'organization_id' => $actor->organization_id, 'branch_id' => $branch->id,
                'reference' => 'PR-'.strtoupper(substr((string) Str::ulid(), -20)),
                'kind' => $input['kind'], 'channel' => $input['channel'],
                'contact_id' => $contact?->id, 'subject_name' => $contact?->name ?? ($input['subject_name'] ?? null),
                'phone_index_id' => $index, 'status' => 'received', 'details' => $input['details'] ?? null,
                'revision' => 1, 'created_by' => $actor->id,
                'sla_due_at' => $now->copy()->addDays((int) config('crm.privacy_sla_days'))->format('Y-m-d H:i:s'),
                'created_at' => $now->format('Y-m-d H:i:s.u'), 'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
            $this->event($id, $actor, 'request.received', 'Request recorded for review.');

            return $this->show($actor, $id);
        }, 3);
    }

    public function list(stdClass $actor, array $input): LengthAwarePaginator
    {
        return $this->query($actor)
            ->when(isset($input['status']), fn (Builder $query) => $query->where('crm_privacy_requests.status', $input['status']))
            ->when(isset($input['kind']), fn (Builder $query) => $query->where('crm_privacy_requests.kind', $input['kind']))
            ->orderBy('crm_privacy_requests.sla_due_at')->orderBy('crm_privacy_requests.id')
            ->paginate(25, ['crm_privacy_requests.id', 'crm_privacy_requests.reference', 'crm_privacy_requests.kind',
                'crm_privacy_requests.channel', 'crm_privacy_requests.status', 'crm_privacy_requests.subject_name',
                'crm_privacy_requests.contact_id', 'crm_privacy_requests.sla_due_at',
                'crm_privacy_requests.created_at', 'branches.name as branch']);
    }

    public function show(stdClass $actor, string $id): array
    {
        $row = $this->query($actor)->where('crm_privacy_requests.id', $id)
            ->first(['crm_privacy_requests.*', 'branches.name as branch']);
        abort_unless($row, 404);
        $events = DB::table('crm_privacy_events')->where('request_id', $id)->orderBy('occurred_at')->orderBy('id')
            ->get(['id', 'actor_name', 'kind', 'note', 'occurred_at']);

        return [
            'id' => $row->id, 'reference' => $row->reference, 'kind' => $row->kind, 'channel' => $row->channel,
            'status' => $row->status, 'details' => $row->details, 'decision_reason' => $row->decision_reason,
            'subject_name' => $row->subject_name, 'contact_id' => $row->contact_id, 'branch' => $row->branch,
            'branch_id' => $row->branch_id, 'revision' => (int) $row->revision,
            'sla_due_at' => $row->sla_due_at, 'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
            'fulfilled_at' => $row->fulfilled_at,
            'suppressed' => $row->phone_index_id !== null && DB::table('crm_suppressions')
                ->where('organization_id', $row->organization_id)->where('phone_index_id', $row->phone_index_id)->exists(),
            'events' => $events->map(fn ($event) => ['id' => $event->id, 'actor_name' => $event->actor_name,
                'kind' => $event->kind, 'note' => $event->note, 'occurred_at' => $event->occurred_at])->all(),
        ];
    }

    public function transition(stdClass $actor, string $id, array $input): array
    {
        return DB::transaction(function () use ($actor, $id, $input): array {
            $row = $this->locked($actor, $id);
            abort_unless((int) $row->revision === (int) $input['revision'], 409);
            $next = $input['status'];
            if (! in_array($next, self::TRANSITIONS[$row->status] ?? [], true)) {
                throw ValidationException::withMessages([
                    'status' => 'A request in '.str_replace('_', ' ', $row->status).' cannot move to '.str_replace('_', ' ', $next).'.',
                ]);
            }
            if ($next === 'rejected' && trim($input['reason'] ?? '') === '') {
                throw ValidationException::withMessages(['reason' => 'Explain why this request is rejected.']);
            }
            DB::table('crm_privacy_requests')->where('id', $id)->update([
                'status' => $next, 'decision_reason' => $input['reason'] ?? $row->decision_reason,
                'decided_by' => $next === 'verifying' ? $row->decided_by : $actor->id,
                'revision' => $row->revision + 1, 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
            $this->event($id, $actor, 'request.'.$next, $input['reason'] ?? null);

            return $this->show($actor, $id);
        }, 3);
    }

    public function fulfil(stdClass $actor, string $id, array $input): array
    {
        return DB::transaction(function () use ($actor, $id, $input): array {
            $row = $this->locked($actor, $id);
            abort_unless((int) $row->revision === (int) $input['revision'], 409);
            if ($row->status !== 'approved') {
                throw ValidationException::withMessages(['status' => 'Approve this request before you fulfil it.']);
            }
            $now = now('UTC');
            $hold = (bool) ($input['retention_hold'] ?? false);
            $note = trim($input['reason'] ?? '');
            if ($hold && $note === '') {
                throw ValidationException::withMessages(['reason' => 'Explain why records are kept under a hold.']);
            }
            $supersede = in_array($row->kind, ['opt_out', 'withdrawal', 'erasure'], true);
            if ($supersede && $row->phone_index_id === null) {
                throw ValidationException::withMessages([
                    'kind' => 'This request is not linked to a branch contact. Link the contact before you suppress the number.',
                ]);
            }
            if ($supersede && ! $hold) {
                DB::table('crm_suppressions')->updateOrInsert(
                    ['organization_id' => $row->organization_id, 'phone_index_id' => $row->phone_index_id],
                    ['id' => (string) Str::ulid(), 'reason' => $row->kind, 'source' => 'privacy_request',
                        'request_id' => $row->id, 'created_at' => $now->format('Y-m-d H:i:s.u')]
                );
                if ($row->kind === 'erasure' && $row->contact_id !== null) {
                    DB::table('crm_contacts')->where('id', $row->contact_id)->update([
                        'name' => 'Erased contact', 'erased_at' => $now->format('Y-m-d H:i:s.u'),
                    ]);
                    DB::table('crm_contact_preferences')->where('contact_id', $row->contact_id)
                        ->update(['state' => 'opted_out', 'effective_at' => $now->format('Y-m-d H:i:s.u')]);
                }
                if (in_array($row->kind, ['opt_out', 'withdrawal'], true) && $row->contact_id !== null) {
                    DB::table('crm_contact_preferences')->where('contact_id', $row->contact_id)
                        ->update(['state' => 'opted_out', 'effective_at' => $now->format('Y-m-d H:i:s.u')]);
                }
            }
            DB::table('crm_privacy_requests')->where('id', $id)->update([
                'status' => 'fulfilled', 'decision_reason' => $note === '' ? $row->decision_reason : $note,
                'decided_by' => $actor->id, 'revision' => $row->revision + 1, 'fulfilled_at' => $now->format('Y-m-d H:i:s.u'),
                'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
            $this->event($id, $actor, 'request.fulfilled', $hold
                ? 'Records kept under a lawful hold. '.(string) $note
                : ($supersede ? 'Contact number suppressed. '.(string) $note : $note));

            return $this->show($actor, $id);
        }, 3);
    }

    public function preferences(stdClass $actor, string $contact): array
    {
        $row = $this->contact($actor, $contact);
        $items = DB::table('crm_contact_preferences')->where('contact_id', $contact)->orderBy('channel')->orderBy('purpose')
            ->get(['id', 'channel', 'purpose', 'state', 'source', 'evidence', 'effective_at', 'expires_at']);

        $index = DB::table('crm_contacts')->where('id', $contact)->value('phone_index_id');

        return ['contact_id' => $row->id, 'name' => $row->name, 'erased' => $row->erased_at !== null,
            'suppressed' => $index !== null && DB::table('crm_suppressions')->where('organization_id', $actor->organization_id)
                ->where('phone_index_id', $index)->exists(),
            'items' => $items->map(fn ($item) => ['id' => $item->id, 'channel' => $item->channel,
                'purpose' => $item->purpose, 'state' => $item->state, 'source' => $item->source,
                'evidence' => $item->evidence, 'effective_at' => $item->effective_at,
                'expires_at' => $item->expires_at])->all()];
    }

    public function savePreference(stdClass $actor, string $contact, array $input): array
    {
        return DB::transaction(function () use ($actor, $contact, $input): array {
            $this->contact($actor, $contact);
            $now = now('UTC');
            DB::table('crm_contact_preferences')->updateOrInsert(
                ['contact_id' => $contact, 'channel' => $input['channel'], 'purpose' => $input['purpose']],
                ['id' => (string) Str::ulid(), 'state' => $input['state'], 'source' => $input['source'],
                    'evidence' => $input['evidence'] ?? null,
                    'effective_at' => $now->format('Y-m-d H:i:s.u'),
                    'expires_at' => $input['expires_at'] ?? null],
            );

            return $this->preferences($actor, $contact);
        }, 3);
    }

    // Tier 3 call admission uses this interface. The reason stays internal.
    public function suppressed(string $organization, string $number): ?string
    {
        $index = $this->phones->lookup($organization, $number);

        return $index === null ? null : DB::table('crm_suppressions')
            ->where('organization_id', $organization)->where('phone_index_id', $index)->value('reason');
    }

    private function contact(stdClass $actor, string $contact): object
    {
        $row = $this->access->leads($actor)->where('crm_contacts.id', $contact)
            ->first(['crm_contacts.id', 'crm_contacts.name', 'crm_contacts.erased_at']);
        abort_unless($row, 404);

        return $row;
    }

    private function locked(stdClass $actor, string $id): object
    {
        DB::table('organizations')->where('id', $actor->organization_id)->lockForUpdate()->first();
        $row = $this->query($actor)->where('crm_privacy_requests.id', $id)
            ->lockForUpdate()->first(['crm_privacy_requests.*']);
        abort_unless($row, 404);

        return $row;
    }

    private function query(stdClass $actor): Builder
    {
        return DB::table('crm_privacy_requests')->join('branches', 'branches.id', '=', 'crm_privacy_requests.branch_id')
            ->where('crm_privacy_requests.organization_id', $actor->organization_id)
            ->whereIn('crm_privacy_requests.branch_id', $this->access->branches($actor)->pluck('id'));
    }

    private function event(string $request, stdClass $actor, string $kind, ?string $note): void
    {
        DB::table('crm_privacy_events')->insert(['id' => (string) Str::ulid(), 'request_id' => $request,
            'actor_id' => $actor->id, 'actor_name' => $actor->name ?? 'Administrator', 'kind' => $kind,
            'note' => $note === null ? null : mb_substr($note, 0, 2000),
            'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
    }
}
