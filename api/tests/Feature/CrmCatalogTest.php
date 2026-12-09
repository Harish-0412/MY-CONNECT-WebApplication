<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CrmCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        DB::table('users')->update(['email_verified_at' => now(), 'mfa_confirmed_at' => now()]);
        config(['crm.index_key' => base64_encode(random_bytes(32))]);
    }

    public function test_catalog_validation_and_lead_attribution_across_edits(): void
    {
        $this->signIn('anika');
        $first = $this->createItem('stage', 'New enquiry', ['initial' => true, 'next' => []]);
        $second = $this->createItem('stage', 'Qualified', ['initial' => false, 'next' => []]);
        $source = $this->createItem('source', 'Website');
        $field = $this->createItem('field', 'Units', ['type' => 'integer', 'required' => true]);
        $choice = $this->createItem('field', 'Priority', ['type' => 'choice', 'required' => false, 'choices' => ['Standard', 'Urgent']]);
        $date = $this->createItem('field', 'Due date', ['type' => 'date', 'required' => false]);
        $confirmed = $this->createItem('field', 'Confirmed', ['type' => 'boolean', 'required' => true]);
        $disposition = $this->createItem('disposition', 'Callback', ['note_required' => true]);
        $campaign = $this->createItem('campaign', 'Launch');
        $this->revise($first, 'New enquiry', ['initial' => true, 'next' => []], ['archived' => true], 422);
        $catalog = '/api/v1/crm/catalog?branch_id=bengaluru';
        $version = $this->getJson($catalog)->assertOk()->assertJsonPath('data.stage_targets', [$first])->json('data.version');
        $input = ['branch_id' => 'bengaluru', 'request_id' => (string) Str::uuid(), 'title' => 'First enquiry',
            'name' => 'Customer', 'phone' => '(202) 555-0123', 'country' => 'US', 'source_id' => $source,
            'stage_id' => $first, 'campaign_id' => $campaign, 'catalog_version' => $version];
        $this->postJson('/api/v1/crm/leads', $input)->assertUnprocessable()->assertJsonValidationErrors('custom_fields.'.$field, 'error.fields');
        $this->postJson('/api/v1/crm/leads', $input + ['custom_fields' => [$field => '3']])->assertUnprocessable();
        $this->postJson('/api/v1/crm/leads', $input + ['custom_fields' => [$field => 3, $confirmed => false, $date => '2026-02-30', $choice => 'Other']])
            ->assertUnprocessable()->assertJsonValidationErrors(['custom_fields.'.$choice, 'custom_fields.'.$date], 'error.fields');
        $values = [$field => 3, $confirmed => false, $date => '2026-12-09', $choice => 'Urgent'];
        $this->postJson('/api/v1/crm/leads', ['stage_id' => $second, 'custom_fields' => $values] + $input)
            ->assertUnprocessable()->assertJsonValidationErrors('stage_id', 'error.fields');
        $input['custom_fields'] = $values;
        $id = $this->postJson('/api/v1/crm/leads', $input)->assertCreated()->json('data.id');
        $lead = '/api/v1/crm/leads/'.$id;
        $this->patchJson($lead.'/attribution', ['revision' => 1, 'stage_id' => $second])->assertUnprocessable();
        $this->patchJson($lead.'/attribution', ['revision' => 1, 'disposition_id' => $disposition])->assertUnprocessable();
        $this->revise($source, 'Web form', []);
        $this->revise($first, 'Inbox', ['initial' => true, 'next' => [$second]]);
        $this->getJson($catalog.'&from_stage_id='.$first)->assertOk()->assertJsonPath('data.stage_targets', [$second]);
        $this->postJson('/api/v1/crm/leads', $input)->assertCreated()->assertJsonPath('data.id', $id);
        $this->postJson('/api/v1/crm/leads', ['request_id' => (string) Str::uuid()] + $input)->assertConflict();
        $this->patchJson($lead.'/attribution', ['revision' => 1, 'stage_id' => $second, 'disposition_id' => $disposition, 'note' => 'Tomorrow'])->assertOk();
        $this->revise($second, 'Reviewed', [], ['options' => ['initial' => false, 'next' => []], 'archived' => true]);
        $profile = $this->getJson($lead)->assertOk()
            ->assertJsonPath('data.attribution.source.label', 'Website')
            ->assertJsonPath('data.attribution.source.revision', 1)
            ->assertJsonPath('data.attribution.initial_stage.label', 'New enquiry')
            ->assertJsonPath('data.attribution.stage.label', 'Qualified')
            ->assertJsonPath('data.attribution.campaign.label', 'Launch')
            ->assertJsonPath('data.attribution.custom_fields.0.value', 3)
            ->assertJsonPath('data.timeline.0.attribution.disposition.label', 'Callback')
            ->assertJsonPath('data.timeline.0.note', 'Tomorrow');
        $this->assertIsObject(json_decode($profile->getContent())->data->attribution->source->options);
        $this->patchJson($lead.'/attribution', ['revision' => 1, 'disposition_id' => $disposition, 'note' => 'Stale'])->assertConflict();
    }

    public function test_branch_can_extend_its_settings_and_catalog_cannot_use_out_of_scope_ids(): void
    {
        $this->signIn('anika');
        $shared = $this->createItem('source', 'Shared source');
        $this->signIn('mira');
        $local = $this->createItem('source', 'Local event', [], 'bengaluru');
        $this->revise($shared, 'Override', [], [], 403);
        $this->revise($local, 'Local event renamed', []);
        $this->postJson('/api/v1/crm/catalog-settings', ['kind' => 'stage', 'branch_id' => 'bengaluru', 'label' => 'Local stage',
            'options' => ['initial' => true, 'next' => []]])->assertForbidden();
        $this->getJson('/api/v1/crm/catalog?branch_id=pune')->assertNotFound();
        $this->signIn('kabir');
        $this->getJson('/api/v1/crm/catalog?branch_id=pune')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $shared);
        $this->revise($local, 'Foreign edit', [], [], 404);
        $this->postJson('/api/v1/crm/leads', [
            'branch_id' => 'pune', 'request_id' => (string) Str::uuid(), 'title' => 'First enquiry',
            'name' => 'Customer', 'phone' => '(202) 555-0123', 'country' => 'US', 'source_id' => $local,
        ])->assertUnprocessable()->assertJsonValidationErrors('source_id', 'error.fields');
        $this->assertDatabaseCount('crm_contacts', 0);
    }

    private function createItem(string $kind, string $label, array $options = [], ?string $branch = null): string
    {
        return $this->postJson('/api/v1/crm/catalog-settings', ['kind' => $kind, 'label' => $label, 'options' => $options, 'branch_id' => $branch])
            ->assertCreated()->json('data.id');
    }

    private function revise(string $id, string $label, array $options, array $changes = [], int $status = 200): void
    {
        $this->patchJson('/api/v1/crm/catalog-settings/'.$id, $changes + [
            'label' => $label, 'options' => $options, 'archived' => false, 'revision' => 1,
        ])->assertStatus($status);
    }

    private function signIn(string $employee): void
    {
        $user = User::where('email', $employee.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version, 'identity.mfa' => true]);
    }
}
