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
        $cursor = $this->resumeCursor($request->header('Last-Event-ID'), $binding);

        return response()->stream(function () use ($user, $session, $sessionId, $mfa, $binding, $cursor): void {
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
                $authorized = DB::transaction(function () use ($user, $sessionId, $mfa, $binding, &$cursor, &$started, &$lastWrite): bool {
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
                    if (! $started) {
                        $this->frame('ready', [], $this->cursor($binding, $cursor));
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
                        ], $this->cursor($binding, $cursor));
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

    private function cursor(array $binding, int $id): string
    {
        return Crypt::encryptString(json_encode([$binding, $id], JSON_THROW_ON_ERROR));
    }

    private function resumeCursor(?string $header, array $binding): ?int
    {
        if ($header === null || strlen($header) > 2048) {
            return null;
        }
        try {
            $data = json_decode(Crypt::decryptString($header), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }

        return ($data[0] ?? null) === $binding && is_int($data[1] ?? null) && $data[1] >= 0 ? $data[1] : null;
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
