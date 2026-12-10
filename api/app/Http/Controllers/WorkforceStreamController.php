<?php

namespace App\Http\Controllers;

use App\Identity\BrowserIdentity;
use App\Identity\WorkforceAccess;
use App\Identity\WorkforceEvents;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class WorkforceStreamController
{
    public function __construct(
        private WorkforceAccess $access,
        private WorkforceEvents $events,
        private BrowserIdentity $identity,
    ) {}

    public function __invoke(Request $request): StreamedResponse
    {
        $employee = $request->attributes->get('workforce.employee');
        $user = $request->user();
        $session = $request->session();
        $sessionId = $session->getId();
        $mfa = $session->get('identity.mfa') === true;
        $binding = [$employee->organization_id, $employee->id, $user->session_version];
        [$cursor, $notifCursor] = $this->resumeCursors($request->header('Last-Event-ID'), $binding);

        return response()->stream(function () use ($user, $session, $sessionId, $mfa, $binding, $cursor, $notifCursor): void {
            $ends = hrtime(true) + max(5, config('identity.stream_seconds')) * 1_000_000_000;
            $poll = max(100, config('identity.stream_poll_ms')) * 1000;
            $started = false;
            $lastWrite = 0;

            while (! connection_aborted() && hrtime(true) < $ends) {
                if ($this->identity->revoked($sessionId) || ! $session->getHandler()->read($sessionId)
                    || ($user->firebase_uid !== null && $session->get('identity.firebase_expires_at', 0) <= now()->timestamp)) {
                    $this->frame('access-revoked', []);

                    return;
                }

                // The shared user lock orders authorization and frame emission against version changes.
                $authorized = DB::transaction(function () use ($user, $sessionId, $mfa, $binding, &$cursor, &$notifCursor, &$started, &$lastWrite): bool {
                    $current = User::whereKey($user->id)->sharedLock()->first();
                    if (! $current || $current->session_version !== $user->session_version || $current->email_verified_at === null
                        || $this->identity->revoked($sessionId)) {
                        return false;
                    }
                    $employee = $this->access->employee($current);
                    if (! $employee?->active || ! $this->access->validScope($employee)
                        || $employee->organization_id !== $binding[0] || $employee->id !== $binding[1]
                        || ($this->access->requiresMfa($employee) && (! $mfa || $current->mfa_confirmed_at === null))) {
                        return false;
                    }
                    $cursor ??= (int) $this->events->visibleTo($employee)->max('id');
                    $notifCursor ??= (int) DB::table('notifications')
                        ->where('organization_id', $employee->organization_id)
                        ->where('recipient_employee_id', $employee->id)
                        ->max('id');
                    if (! $started) {
                        $this->frame('ready', [], $this->cursor($binding, $cursor, $notifCursor));
                        $lastWrite = hrtime(true);
                        $started = true;
                    }
                    $changes = $this->events->visibleTo($employee)->where('id', '>', $cursor)->orderBy('id')->limit(20)
                        ->get(['id', 'type', 'employee_id', 'occurred_at']);
                    foreach ($changes as $change) {
                        $cursor = (int) $change->id;
                        $this->frame('workforce-change', [
                            'type' => $change->type, 'employee_id' => $change->employee_id,
                            'occurred_at' => Carbon::parse($change->occurred_at, 'UTC')->toISOString(),
                        ], $this->cursor($binding, $cursor, $notifCursor));
                        $lastWrite = hrtime(true);
                    }

                    $notifications = DB::table('notifications as n')
                        ->leftJoin('employees as se', 'se.id', '=', 'n.sender_employee_id')
                        ->leftJoin('users as su', 'su.id', '=', 'se.user_id')
                        ->where('n.organization_id', $employee->organization_id)
                        ->where('n.recipient_employee_id', $employee->id)
                        ->where('n.id', '>', $notifCursor)
                        ->whereIn('n.status', ['pending', 'delivered'])
                        ->orderBy('n.id')
                        ->limit(20)
                        ->get([
                            'n.id',
                            'n.notification_key',
                            'n.category',
                            'n.title',
                            'n.body',
                            'n.action_url',
                            'n.sender_employee_id',
                            'n.thread_key',
                            'su.name as sender_name',
                            'se.role as sender_role',
                        ]);

                    foreach ($notifications as $notification) {
                        $notifCursor = (int) $notification->id;
                        $this->frame('notification-received', [
                            'id' => $notification->notification_key,
                            'category' => $notification->category,
                            'title' => $notification->title,
                            'body' => Str::limit($notification->body, 180, '…'),
                            'action_url' => $notification->action_url,
                            'sender_employee_id' => $notification->sender_employee_id,
                            'sender_name' => $notification->sender_name,
                            'sender_role' => $notification->sender_role,
                            'thread_key' => $notification->thread_key,
                        ], $this->cursor($binding, $cursor, $notifCursor));
                        $lastWrite = hrtime(true);
                    }

                    return true;
                });

                if (! $authorized) {
                    $this->frame('access-revoked', []);

                    return;
                }
                if (hrtime(true) - $lastWrite >= 10_000_000_000) {
                    echo ": keepalive\n\n";
                    $this->flush();
                    $lastWrite = hrtime(true);
                }
                usleep($poll);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'private, no-store, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function cursor(array $binding, int $id, int $notifId): string
    {
        return Crypt::encryptString(json_encode([$binding, $id, $notifId], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{0: ?int, 1: ?int}
     */
    private function resumeCursors(?string $header, array $binding): array
    {
        if ($header === null || strlen($header) > 2048) {
            return [null, null];
        }
        try {
            $data = json_decode(Crypt::decryptString($header), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return [null, null];
        }

        if (($data[0] ?? null) !== $binding || ! is_int($data[1] ?? null) || $data[1] < 0) {
            return [null, null];
        }

        $notifId = isset($data[2]) && is_int($data[2]) && $data[2] >= 0 ? $data[2] : null;

        return [$data[1], $notifId];
    }

    private function frame(string $name, array $payload, ?string $cursor = null): void
    {
        if ($cursor !== null) {
            echo "id: {$cursor}\n";
        }
        echo "event: {$name}\ndata: ".json_encode($payload, JSON_THROW_ON_ERROR)."\n\n";
        $this->flush();
    }

    private function flush(): void
    {
        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    }
}
