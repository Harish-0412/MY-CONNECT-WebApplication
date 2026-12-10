<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class FcmMessagingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        DB::table('users')->update(['email_verified_at' => now(), 'mfa_confirmed_at' => now()]);
        config(['identity.require_mfa' => false]);
    }

    private function signIn(string $employee): void
    {
        $user = User::where('email', $employee.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version, 'identity.mfa' => true]);
    }

    private function generateTestPrivateKey(): string
    {
        $config = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $resource = @openssl_pkey_new($config);
        $pem = '';
        if ($resource !== false) {
            openssl_pkey_export($resource, $pem);

            return $pem;
        }

        $cnf = tempnam(sys_get_temp_dir(), 'myconnect-ssl-');
        file_put_contents($cnf, "[req]\ndistinguished_name=dn\n[dn]\n");
        try {
            $resource = openssl_pkey_new($config + ['config' => $cnf]);
            $this->assertNotFalse($resource);
            openssl_pkey_export($resource, $pem, null, ['config' => $cnf]);
        } finally {
            @unlink($cnf);
        }

        return $pem;
    }

    public function test_all_roles_can_discover_and_message_colleagues_across_branches_and_reply_in_thread(): void
    {
        // Employee in Bengaluru can discover Super Admin, Branch Admins (both branches), Team Leaders, and Employees.
        $this->signIn('neha');
        $recipients = $this->getJson('/api/v1/notifications/recipients')->assertOk()->json('data');
        $ids = array_column($recipients, 'id');
        $this->assertContains('anika', $ids); // super_admin
        $this->assertContains('mira', $ids);  // branch_admin (Bengaluru)
        $this->assertContains('kabir', $ids); // branch_admin (Pune)
        $this->assertContains('arjun', $ids); // team_leader
        $this->assertNotContains('neha', $ids); // excludes self
        $this->assertNotContains('tara', $ids); // excludes offboarded employee

        // Employee sends a message to Super Admin and Pune Branch Admin.
        $sent = $this->postJson('/api/v1/notifications/messages', [
            'recipient_employee_ids' => ['anika', 'kabir'],
            'title' => 'Need approval on escalated lead',
            'body' => 'Please review customer escalation before 4 PM.',
        ])->assertCreated()->json('data');

        $this->assertSame(2, $sent['sent_count']);
        $threadKey = $sent['thread_key'];
        $anikaMessageId = $sent['notifications'][0]['id'];

        $this->getJson('/api/v1/notifications/sent')->assertOk()
            ->assertJsonPath('meta.total', 2);

        // Super Admin receives the message in inbox, marks read, and replies.
        $this->signIn('anika');
        $this->getJson('/api/v1/notifications?category=message')->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.sender_employee_id', 'neha')
            ->assertJsonPath('data.0.sender_role', 'employee');

        $this->patchJson("/api/v1/notifications/{$anikaMessageId}/read")->assertOk();

        $reply = $this->postJson('/api/v1/notifications/messages', [
            'recipient_employee_ids' => ['neha'],
            'title' => 'Re: Need approval on escalated lead',
            'body' => 'Approved. Proceed with the callback.',
            'reply_to_id' => $anikaMessageId,
            'thread_key' => $threadKey,
        ])->assertCreated()->json('data');

        $this->assertSame($threadKey, $reply['thread_key']);

        // Super Admin sees her copy + reply in the thread.
        $anikaThread = $this->getJson("/api/v1/notifications/threads/{$threadKey}")->assertOk()->json('data');
        $this->assertCount(2, $anikaThread);
        $this->assertSame('neha', $anikaThread[0]['sender_employee_id']);
        $this->assertSame('anika', $anikaThread[1]['sender_employee_id']);

        // Sender (Neha) sees both sent dispatches + Anika's reply in the thread.
        $this->signIn('neha');
        $thread = $this->getJson("/api/v1/notifications/threads/{$threadKey}")->assertOk()->json('data');
        $this->assertCount(3, $thread);
        $this->assertSame('anika', $thread[2]['sender_employee_id']);

        // Uninvolved employee cannot view someone else's private thread.
        $this->signIn('rohan');
        $this->getJson("/api/v1/notifications/threads/{$threadKey}")->assertNotFound();
    }

    public function test_fcm_token_registration_dispatches_http_v1_push_and_logs_fcm_channel(): void
    {
        $privateKeyPem = $this->generateTestPrivateKey();

        config([
            'firebase.project_id' => 'my-connect-test',
            'firebase.fcm.enabled' => true,
            'firebase.fcm.vapid_key' => 'test-vapid-public-key',
            'firebase.fcm.service_account_json' => json_encode([
                'client_email' => 'fcm-test@my-connect-test.iam.gserviceaccount.com',
                'private_key' => $privateKeyPem,
                'token_uri' => 'https://oauth2.googleapis.com/token',
            ], JSON_THROW_ON_ERROR),
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake-oauth-token', 'expires_in' => 3600], 200),
            'https://fcm.googleapis.com/v1/projects/my-connect-test/messages:send' => Http::response([
                'name' => 'projects/my-connect-test/messages/msg-123',
            ], 200),
        ]);

        $this->signIn('mira');
        $this->getJson('/api/v1/notifications/fcm/config')->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.server_configured', true)
            ->assertJsonPath('data.vapid_configured', true);

        $this->postJson('/api/v1/notifications/fcm/tokens', [
            'token' => str_repeat('a', 32),
            'platform' => 'web',
            'device_label' => 'Chrome Desktop',
        ])->assertCreated()->assertJsonPath('data.active_devices', 1);

        // Super Admin sends a message to Mira -> triggers both inbox and fcm delivery logs.
        $this->signIn('anika');
        $sent = $this->postJson('/api/v1/notifications/messages', [
            'recipient_employee_ids' => ['mira'],
            'title' => 'Branch audit update',
            'body' => 'Check the updated branch target.',
        ])->assertCreated()->json('data');

        $this->assertSame(1, $sent['fcm_dispatched']);
        $this->assertSame(1, $sent['fcm_delivered']);

        $notificationId = $sent['notifications'][0]['id'];
        $this->signIn('mira');
        $logs = $this->getJson("/api/v1/notifications/{$notificationId}/delivery-status")->assertOk()->json('data');
        $channels = array_column($logs, 'channel');
        $this->assertContains('inbox', $channels);
        $this->assertContains('fcm', $channels);

        $this->getJson('/api/v1/workflow/delivery-status')->assertOk()
            ->assertJsonPath('data.channels', ['inbox', 'fcm'])
            ->assertJsonPath('data.fcm.active_devices', 1);

        // Unregister token cleans up active device.
        $this->deleteJson('/api/v1/notifications/fcm/tokens')->assertOk()
            ->assertJsonPath('data.revoked', 1);
    }

    public function test_unregistered_fcm_token_is_automatically_revoked(): void
    {
        $privateKeyPem = $this->generateTestPrivateKey();

        config([
            'firebase.project_id' => 'my-connect-test',
            'firebase.fcm.enabled' => true,
            'firebase.fcm.service_account_json' => json_encode([
                'client_email' => 'fcm-test@my-connect-test.iam.gserviceaccount.com',
                'private_key' => $privateKeyPem,
                'token_uri' => 'https://oauth2.googleapis.com/token',
            ], JSON_THROW_ON_ERROR),
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake-oauth-token', 'expires_in' => 3600], 200),
            'https://fcm.googleapis.com/v1/projects/my-connect-test/messages:send' => Http::response([
                'error' => [
                    'code' => 404,
                    'message' => 'Requested entity was not found.',
                    'status' => 'NOT_FOUND',
                    'details' => [['errorCode' => 'UNREGISTERED']],
                ],
            ], 404),
        ]);

        $this->signIn('neha');
        $this->postJson('/api/v1/notifications/fcm/tokens', [
            'token' => str_repeat('b', 32),
            'platform' => 'android',
        ])->assertCreated();

        $this->signIn('arjun');
        $sent = $this->postJson('/api/v1/notifications/messages', [
            'recipient_employee_ids' => ['neha'],
            'title' => 'Ping',
            'body' => 'Check callback queue.',
        ])->assertCreated()->json('data');

        $this->assertSame(1, $sent['fcm_dispatched']);
        $this->assertSame(0, $sent['fcm_delivered']);

        $this->assertSame(
            0,
            DB::table('fcm_device_tokens')->where('employee_id', 'neha')->whereNull('revoked_at')->count(),
        );
    }
}
