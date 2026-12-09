<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class BranchCrmTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        DB::table('users')->update(['email_verified_at' => now(), 'mfa_confirmed_at' => now()]);
        config(['crm.index_key' => base64_encode(random_bytes(32))]);
    }

    private function signIn(string $employee): void
    {
        $user = User::where('email', $employee.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version, 'identity.mfa' => true]);
    }

    private function enquiry(array $values = []): array
    {
        return $values + ['name' => 'Casey', 'phone' => '(202) 555-0123', 'country' => 'US', 'title' => 'First enquiry',
            'branch_id' => 'bengaluru', 'owner_id' => 'neha', 'request_id' => (string) Str::uuid()];
    }

    public function test_branch_contacts_share_only_private_index_and_key_rotation_is_repeatable(): void
    {
        $this->signIn('anika');
        $input = $this->enquiry();
        $first = $this->postJson('/api/v1/crm/leads', $input)->assertCreated()->json('data');
        $this->postJson('/api/v1/crm/leads', $input)->assertCreated()->assertJsonPath('data', $first);
        $this->postJson('/api/v1/crm/leads', ['title' => 'Changed'] + $input)->assertConflict();
        $second = $this->postJson('/api/v1/crm/leads', $this->enquiry(['name' => 'Another person', 'phone' => '+1 202 555 0123']))->assertCreated()->json('data');
        $remote = $this->postJson('/api/v1/crm/leads', $this->enquiry(['branch_id' => 'pune', 'owner_id' => 'sana']))->assertCreated()->json('data');
        $this->assertNotSame($first['contact_id'], $remote['contact_id']);
        $this->assertNotSame($first['contact_id'], $second['contact_id']);
        $this->assertDatabaseCount('crm_phone_index', 1);
        $this->assertDatabaseCount('crm_contacts', 3);
        $records = DB::table('crm_contacts')->get();
        $this->assertCount(3, $records->pluck('encrypted_phone')->unique());
        $this->assertSame('+12025550123', Crypt::decryptString($records->first()->encrypted_phone));
        $old = DB::table('crm_phone_index')->sole();
        $this->assertStringNotContainsString('5550123', json_encode($old));
        $this->signIn('mira');
        $list = $this->getJson('/api/v1/crm/contacts')->assertOk()->assertJsonPath('meta.total', 2)->json('data');
        $this->assertEqualsCanonicalizing(['id', 'name', 'branch', 'branch_id'], array_keys($list[0]));
        $this->getJson('/api/v1/crm/contacts/'.$remote['contact_id'])->assertNotFound();
        $this->getJson('/api/v1/crm/leads/'.$remote['id'])->assertNotFound();
        $this->postJson('/api/v1/crm/leads', ['contact_id' => $remote['contact_id'], 'branch_id' => 'bengaluru',
            'title' => 'Invalid scope', 'request_id' => (string) Str::uuid()])->assertNotFound();
        config(['crm.index_key' => base64_encode(random_bytes(32)), 'crm.index_version' => 2]);
        $this->artisan('crm:reindex-phones my-connect')->expectsOutput('Updated 3 branch contacts.')->assertSuccessful();
        $this->artisan('crm:reindex-phones my-connect')->expectsOutput('Updated 0 branch contacts.')->assertSuccessful();
        $new = DB::table('crm_phone_index')->sole();
        $this->assertNotSame($old->digest, $new->digest);
        $this->assertSame(2, $new->key_version);
        $this->assertEquals([$new->id], DB::table('crm_contacts')->distinct()->pluck('phone_index_id')->all());
        DB::table('organizations')->insert(['id' => 'elsewhere', 'name' => 'Remote', 'timezone' => 'UTC']);
        DB::table('branches')->insert(['id' => 'elsewhere-b', 'organization_id' => 'elsewhere', 'name' => 'Remote']);
        $other = User::factory()->create(['email' => 'remote@example.test', 'email_verified_at' => now(), 'mfa_confirmed_at' => now()]);
        DB::table('employees')->insert(['id' => 'remote', 'user_id' => $other->id, 'organization_id' => 'elsewhere', 'role' => 'super_admin', 'active' => true]);
        $this->signIn('remote');
        $this->postJson('/api/v1/crm/leads', $this->enquiry(['branch_id' => 'elsewhere-b', 'owner_id' => null]))->assertCreated();
        $this->assertNotSame($new->digest, DB::table('crm_phone_index')->where('organization_id', 'elsewhere')->value('digest'));
        $this->getJson('/api/v1/crm/contacts/'.$first['contact_id'])->assertNotFound();
    }

    public function test_repeat_enquiries_scope_nested_leads_and_notes_to_the_assignee(): void
    {
        $this->signIn('mira');
        $first = $this->postJson('/api/v1/crm/leads', $this->enquiry())->assertCreated()->json('data');
        $next = $this->postJson('/api/v1/crm/leads', ['contact_id' => $first['contact_id'], 'branch_id' => 'bengaluru',
            'owner_id' => 'rohan', 'title' => 'Follow-up enquiry', 'request_id' => (string) Str::uuid()])->assertCreated()->json('data');
        $note = ['note' => 'Requested a follow-up.', 'request_id' => (string) Str::uuid()];
        $this->postJson('/api/v1/crm/leads/'.$next['id'].'/notes', $note)->assertOk();
        $this->postJson('/api/v1/crm/leads/'.$next['id'].'/notes', $note)->assertOk();
        $this->getJson('/api/v1/crm/leads/'.$next['id'])->assertOk()->assertJsonPath('data.meta.total', 2)->assertJsonPath('data.timeline.0.note', $note['note']);
        $this->getJson('/api/v1/crm/contacts/'.$first['contact_id'])->assertOk()->assertJsonPath('data.meta.total', 2);
        $this->postJson('/api/v1/crm/leads', $this->enquiry(['owner_id' => 'sana']))->assertNotFound();
        $this->postJson('/api/v1/crm/leads', $this->enquiry(['owner_id' => 'tara']))->assertNotFound();
        $this->postJson('/api/v1/crm/leads', $this->enquiry(['phone' => '0']))->assertUnprocessable();
        $this->postJson('/api/v1/crm/leads', $this->enquiry(['country' => 'XX']))->assertUnprocessable();
        $this->getJson('/api/v1/crm/owners?branch_id=pune')->assertNotFound();
        foreach (['arjun', 'neha'] as $reader) {
            $this->signIn($reader);
            $this->getJson('/api/v1/crm/contacts?q=Casey')->assertOk()->assertJsonPath('meta.total', 1);
            $this->getJson('/api/v1/crm/contacts/'.$first['contact_id'])->assertOk()->assertJsonPath('data.meta.total', 1)
                ->assertJsonPath('data.leads.0.id', $first['id']);
            $this->getJson('/api/v1/crm/leads/'.$next['id'])->assertNotFound();
            $this->postJson('/api/v1/crm/leads/'.$first['id'].'/notes', $note)->assertForbidden();
        }
        $this->signIn('kabir');
        $this->getJson('/api/v1/crm/contacts?q=Casey')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/crm/contacts/'.$first['contact_id'])->assertNotFound();
    }

    public function test_dashboard_counts_scoped_enquiries_on_the_organization_calendar(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 19:00:00', 'UTC'));
        $this->signIn('anika');
        $visible = $this->postJson('/api/v1/crm/leads', $this->enquiry())->assertCreated()->json('data');
        $this->postJson('/api/v1/crm/leads', $this->enquiry(['branch_id' => 'pune', 'owner_id' => 'sana']))->assertCreated();
        $this->postJson('/api/v1/crm/leads', ['contact_id' => $visible['contact_id'], 'branch_id' => 'bengaluru',
            'owner_id' => 'rohan', 'title' => 'Follow-up enquiry', 'request_id' => (string) Str::uuid()])->assertCreated();

        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('data.people.total', 11)
            ->assertJsonPath('data.people.offboarded', 1)->assertJsonPath('data.structure.teams', 4)
            ->assertJsonPath('data.enquiries.contacts', 2)->assertJsonPath('data.enquiries.total', 3)
            ->assertJsonPath('data.enquiries.activity.13', ['date' => '2026-12-10', 'count' => 3]);

        $this->signIn('mira');
        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('data.people.total', 5)
            ->assertJsonPath('data.structure.branches', 1)->assertJsonPath('data.enquiries.contacts', 1)
            ->assertJsonPath('data.enquiries.total', 2)->assertJsonCount(2, 'data.enquiries.recent');

        $this->signIn('neha');
        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('data.people.total', 1)
            ->assertJsonPath('data.structure', null)->assertJsonPath('data.enquiries.total', 1)
            ->assertJsonCount(1, 'data.enquiries.recent')->assertJsonPath('data.enquiries.recent.0.id', $visible['id'])
            ->assertJsonPath('data.enquiries.activity.13.count', 1);
        $this->travelBack();
    }
}
