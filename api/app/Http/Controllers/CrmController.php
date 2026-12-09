<?php

namespace App\Http\Controllers;

use App\Crm\ContactPhones;
use App\Identity\WorkforceAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class CrmController
{
    public function __construct(private WorkforceAccess $access, private ContactPhones $phones) {}

    public function contacts(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $input = $request->validate(['q' => ['nullable', 'string', 'max:150'], 'page' => ['integer', 'min:1', 'max:1000000']]);
        $query = DB::table('crm_contacts')->join('branches', 'branches.id', '=', 'crm_contacts.branch_id')
            ->whereIn('crm_contacts.id', $this->access->leads($actor)->select('crm_leads.contact_id'))
            ->when(isset($input['q']), fn ($query) => $query->whereLike('crm_contacts.name', '%'.($input['q'] ?? '').'%'))
            ->orderBy('crm_contacts.name')->orderBy('crm_contacts.id');
        $page = $query->paginate(25, ['crm_contacts.id', 'crm_contacts.name', 'crm_contacts.branch_id', 'branches.name as branch']);

        return response()->json(['data' => $page->items(), 'meta' => $this->meta($page)]);
    }

    public function contact(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request);
        $request->validate(['page' => ['integer', 'min:1', 'max:1000000']]);
        $query = $this->access->leads($actor)->where('crm_contacts.id', $id);
        $contact = (clone $query)->firstOrFail(['crm_contacts.id', 'crm_contacts.name', 'crm_contacts.branch_id', 'branches.name as branch']);
        $page = $query->orderByDesc('crm_leads.created_at')->orderByDesc('crm_leads.id')
            ->paginate(25, ['crm_leads.id', 'crm_leads.title', 'crm_leads.created_at']);

        return response()->json(['data' => (array) $contact + ['leads' => collect($page->items())->map(fn ($row) => [
            'id' => $row->id, 'title' => $row->title, 'created_at' => Carbon::parse($row->created_at, 'UTC')->toISOString(),
        ]), 'meta' => $this->meta($page)]]);
    }

    public function lead(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request);
        $request->validate(['page' => ['integer', 'min:1', 'max:1000000']]);
        $lead = $this->access->leads($actor)->where('crm_leads.id', $id)
            ->firstOrFail(['crm_leads.id', 'crm_leads.title', 'crm_contacts.id as contact_id', 'crm_contacts.name as contact_name',
                'branches.name as branch', 'crm_leads.owner_name as owner']);
        $page = DB::table('crm_lead_events')->where('lead_id', $id)->orderByDesc('occurred_at')->orderByDesc('id')
            ->paginate(25, ['id', 'kind', 'actor_name', 'note', 'occurred_at']);

        return response()->json(['data' => (array) $lead + ['timeline' => collect($page->items())->map(fn ($row) => [
            'id' => $row->id, 'kind' => $row->kind, 'actor_name' => $row->actor_name,
            'note' => $row->note, 'occurred_at' => Carbon::parse($row->occurred_at, 'UTC')->toISOString(),
        ]), 'meta' => $this->meta($page)]]);
    }

    public function owners(Request $request): JsonResponse
    {
        $actor = $this->actor($request, 'crm.intake');
        $input = $request->validate(['branch_id' => ['required', 'string', 'max:48'], 'q' => ['nullable', 'string', 'max:150'],
            'page' => ['integer', 'min:1', 'max:1000000']]);
        $branch = $this->access->branches($actor)->where('id', $input['branch_id'])->firstOrFail();
        $page = $this->eligibleOwners($branch->id)->when(isset($input['q']), fn ($query) => $query->whereLike('users.name', '%'.($input['q'] ?? '').'%'))
            ->orderBy('users.name')->orderBy('employees.id')->paginate(25, ['employees.id', 'users.name']);

        return response()->json(['data' => $page->items(), 'meta' => $this->meta($page)]);
    }

    public function intake(Request $request): JsonResponse
    {
        $this->actor($request, 'crm.intake');
        $input = $request->validate([
            'request_id' => ['required', 'uuid'], 'title' => ['required', 'string', 'max:180'],
            'branch_id' => ['required', 'string', 'max:48'], 'owner_id' => ['nullable', 'string', 'max:48'],
            'contact_id' => ['nullable', 'ulid', 'prohibits:name,phone,country'],
            'name' => ['required_without:contact_id', 'string', 'max:150'],
            'phone' => ['required_without:contact_id', 'string', 'max:40', 'regex:/^[+0-9(). \-]+$/D'],
            'country' => ['required_without:contact_id', 'string', 'size:2'],
        ]);
        $result = DB::transaction(function () use ($request, $input): array {
            $actor = $this->access->authorize($this->access->lockActor($request->user()), 'crm.intake');
            $branch = $this->access->branches($actor)->where('id', $input['branch_id'])->firstOrFail()->id;
            $number = isset($input['contact_id']) ? null : $this->phones->normalize($input['phone'], $input['country']);
            $ownerId = $input['owner_id'] ?? null;
            $priorId = DB::table('crm_leads')->where('created_by', $actor->id)->where('request_id', $input['request_id'])->value('id');
            if ($priorId !== null) {
                $prior = $this->access->leads($actor)->where('crm_leads.id', $priorId)
                    ->firstOrFail(['crm_leads.id', 'crm_leads.title', 'crm_leads.owner_id', 'crm_contacts.id as contact_id', 'crm_contacts.name',
                        'crm_contacts.branch_id', 'crm_contacts.encrypted_phone']);
                $sameContact = $number === null ? $prior->contact_id === $input['contact_id']
                    : $prior->name === $input['name'] && $this->phones->matches($prior->encrypted_phone, $number);
                abort_unless($sameContact && $prior->branch_id === $branch && $prior->title === $input['title'] && $prior->owner_id === $ownerId, 409);

                return ['id' => $prior->id, 'contact_id' => $prior->contact_id];
            }
            $owner = $ownerId === null ? null : $this->eligibleOwners($branch)->where('employees.id', $ownerId)->firstOrFail(['employees.team_id', 'users.name']);
            if ($number === null) {
                $contact = DB::table('crm_contacts')->where('id', $input['contact_id'])->where('branch_id', $branch)->firstOrFail()->id;
            } else {
                $contact = (string) Str::ulid();
                DB::table('crm_contacts')->insert(['id' => $contact, 'name' => $input['name'], 'branch_id' => $branch]
                    + $this->phones->storage($actor->organization_id, $number));
            }
            $id = (string) Str::ulid();
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            DB::table('crm_leads')->insert(['id' => $id, 'contact_id' => $contact, 'title' => $input['title'],
                'created_by' => $actor->id, 'request_id' => $input['request_id'], 'owner_id' => $ownerId,
                'team_id' => $owner?->team_id, 'owner_name' => $owner?->name, 'created_at' => $now]);
            DB::table('crm_lead_events')->insert(['id' => (string) Str::ulid(), 'lead_id' => $id, 'kind' => 'lead.created',
                'actor_id' => $actor->id, 'actor_name' => $request->user()->name, 'occurred_at' => $now]);

            return ['id' => $id, 'contact_id' => $contact];
        }, 3);

        return response()->json(['data' => $result], 201);
    }

    public function note(Request $request, string $id): JsonResponse
    {
        DB::transaction(function () use ($request, $id): void {
            $actor = $this->access->authorize($this->access->lockActor($request->user()), 'crm.intake');
            $this->access->leads($actor)->where('crm_leads.id', $id)->firstOrFail(['crm_leads.id']);
            $input = $request->validate(['note' => ['required', 'string', 'max:2000'], 'request_id' => ['required', 'uuid']]);
            $prior = DB::table('crm_lead_events')->where('actor_id', $actor->id)->where('request_id', $input['request_id'])->first();
            if ($prior) {
                abort_unless($prior->lead_id === $id && $prior->actor_id === $actor->id && $prior->note === $input['note'], 409);

                return;
            }
            DB::table('crm_lead_events')->insert(['id' => (string) Str::ulid(), 'request_id' => $input['request_id'], 'lead_id' => $id, 'actor_id' => $actor->id,
                'actor_name' => $request->user()->name, 'kind' => 'note.added', 'note' => $input['note'],
                'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
        }, 3);

        return response()->json(['data' => ['saved' => true]]);
    }

    private function eligibleOwners(string $branch): Builder
    {
        return DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id')
            ->where('employees.branch_id', $branch)->where('employees.active', true)->whereNotNull('users.email_verified_at')
            ->whereIn('employees.role', ['employee', 'team_leader']);
    }

    private function actor(Request $request, string $permission = 'crm.read'): stdClass
    {
        return $this->access->authorize($request->attributes->get('workforce.employee'), $permission);
    }

    private function meta(LengthAwarePaginator $page): array
    {
        return ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()];
    }
}
