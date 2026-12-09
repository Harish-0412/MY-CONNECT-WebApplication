<?php

namespace App\Crm;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class LeadWriter
{
    public function __construct(private ContactPhones $phones) {}

    public function contact(string $organization, string $branch, string $name, string $number): string
    {
        $id = (string) Str::ulid();
        DB::table('crm_contacts')->insert(['id' => $id, 'name' => $name, 'branch_id' => $branch]
            + $this->phones->storage($organization, $number));

        return $id;
    }

    /** Write a lead and its first timeline entry within the caller's organization transaction. */
    public function create(string $contact, string $title, string $actorId, string $actorName, string $requestId,
        array $attribution, ?string $ownerId = null, ?stdClass $owner = null, ?string $intakeHash = null): string
    {
        $id = (string) Str::ulid();
        $time = now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('crm_leads')->insert(['id' => $id, 'contact_id' => $contact, 'title' => $title,
            'created_by' => $actorId, 'request_id' => $requestId, 'owner_id' => $ownerId,
            'team_id' => $owner?->team_id, 'owner_name' => $owner?->name, 'created_at' => $time,
            'attribution' => json_encode($attribution, JSON_THROW_ON_ERROR), 'intake_catalog_hash' => $intakeHash]);
        DB::table('crm_lead_events')->insert(['id' => (string) Str::ulid(), 'lead_id' => $id, 'kind' => 'lead.created',
            'actor_id' => $actorId, 'actor_name' => $actorName, 'occurred_at' => $time]);

        return $id;
    }
}
