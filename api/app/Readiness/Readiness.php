<?php

namespace App\Readiness;

use App\Jobs\InfrastructureProbe;
use App\Support\TlsBundle;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

final class Readiness
{
    public const SCOPES = ['routing', 'privacy'];

    public const DECISIONS = ['approved', 'rejected', 'withdrawn'];

    private const PROBE_TIMEOUT = 8;

    /* Every reference the staging walkthrough needs. Names and locations only, never values. */
    public function references(): array
    {
        return [
            ['key' => 'deployment.gateway', 'label' => 'Staging gateway and deployment access',
                'env' => ['READINESS_GATEWAY_URL'], 'state' => $this->present(['READINESS_GATEWAY_URL']),
                'purpose' => 'HTTPS entry point for the staging stack, run by the deployment owner.',
                'docs' => 'https://docs.github.com/en/actions/deployment/security-hardening-your-deployments'],
            ['key' => 'telephony.provider', 'label' => 'Exotel sandbox account',
                'env' => ['TELEPHONY_PROVIDER', 'EXOTEL_SUBDOMAIN', 'EXOTEL_ACCOUNT_SID', 'EXOTEL_API_KEY', 'EXOTEL_API_TOKEN'],
                'state' => $this->present(['EXOTEL_SUBDOMAIN', 'EXOTEL_ACCOUNT_SID', 'EXOTEL_API_KEY', 'EXOTEL_API_TOKEN']),
                'purpose' => 'Non-production Exotel account that owns the two approved numbers.',
                'docs' => 'https://developer.exotel.com/docs/voice-v1/api-reference/connect-two-numbers'],
            ['key' => 'telephony.numbers', 'label' => 'Two approved test numbers',
                'env' => ['EXOTEL_TEST_NUMBERS'], 'state' => $this->present(['EXOTEL_TEST_NUMBERS']),
                'purpose' => 'The two ExoPhones the Super Admin approved for the walkthrough.',
                'docs' => 'https://support.exotel.com/support/solutions/articles/48283-working-with-passthru-applet'],
            ['key' => 'database', 'label' => 'Database secret references',
                'env' => ['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'],
                'state' => $this->present(['DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD']),
                'purpose' => 'Staging database credentials, from the managed Postgres or MySQL project.',
                'docs' => 'https://laravel.com/docs/12.x/database#configuration'],
            ['key' => 'storage', 'label' => 'Private recording storage references',
                'env' => ['AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_BUCKET', 'AWS_DEFAULT_REGION', 'AWS_ENDPOINT'],
                'state' => $this->present(['AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_BUCKET']),
                'purpose' => 'Private bucket for recordings and evidence. The bucket stays private and signed URLs expire.',
                'docs' => 'https://laravel.com/docs/12.x/filesystem#s3-driver-configuration'],
            ['key' => 'mail', 'label' => 'Staging mail relay',
                'env' => ['MAIL_HOST', 'MAIL_PORT', 'MAIL_FROM_ADDRESS'],
                'state' => $this->present(['MAIL_HOST', 'MAIL_PORT', 'MAIL_FROM_ADDRESS']),
                'purpose' => 'Relay that delivers invitations and recovery mail during the walkthrough.',
                'docs' => 'https://laravel.com/docs/12.x/mail#configuration'],
        ];
    }

    public function report(stdClass $actor): array
    {
        $run = DB::table('readiness_runs')->where('organization_id', $actor->organization_id)
            ->orderByDesc('id')->first();

        return [
            'environment' => app()->environment(),
            'expected_environment' => config('readiness.expected_environment'),
            'references' => $this->references(),
            'latest_run' => $run === null ? null : $this->presentRun($run),
            'approvals' => $this->approvals($actor->organization_id),
        ];
    }

    public function run(stdClass $actor): array
    {
        $runKey = (string) Str::ulid();
        $started = Carbon::now('UTC');
        DB::table('readiness_runs')->insert([
            'run_key' => $runKey, 'organization_id' => $actor->organization_id,
            'actor_employee_id' => $actor->id, 'status' => 'running',
            'environment' => app()->environment(), 'started_at' => $started, 'finished_at' => null,
        ]);

        $checks = $this->checks($actor);
        $failed = collect($checks)->contains(fn (array $check): bool => $check['status'] !== 'pass');
        $finished = Carbon::now('UTC');

        DB::table('readiness_checks')->insert(array_map(fn (array $check): array => $check + ['run_key' => $runKey], $checks));
        DB::table('readiness_runs')->where('run_key', $runKey)
            ->update(['status' => $failed ? 'blocked' : 'ready', 'finished_at' => $finished]);

        return $this->presentRun(DB::table('readiness_runs')->where('run_key', $runKey)->first());
    }

    public function recordApproval(stdClass $actor, array $input): array
    {
        $approvalKey = (string) Str::ulid();
        DB::table('release_approvals')->insert([
            'approval_key' => $approvalKey, 'organization_id' => $actor->organization_id,
            'scope' => $input['scope'], 'decision' => $input['decision'],
            'reference' => $input['reference'], 'note' => $input['note'] ?? null,
            'approver_employee_id' => $actor->id, 'approver_role' => $actor->role,
            'decided_at' => Carbon::now('UTC'),
        ]);

        return $this->presentApproval(DB::table('release_approvals')->where('approval_key', $approvalKey)->first());
    }

    public function approvals(string $organizationId): array
    {
        return DB::table('release_approvals')->where('organization_id', $organizationId)
            ->orderByDesc('id')->limit(50)->get()
            ->map(fn (stdClass $row): array => $this->presentApproval($row))->all();
    }

    private function checks(stdClass $actor): array
    {
        $checks = [
            $this->databaseCheck(),
            $this->storageCheck(),
            $this->queueCheck(),
            $this->gatewayCheck(),
            $this->providerAccountCheck(),
            $this->providerNumbersCheck(),
        ];
        foreach (self::SCOPES as $scope) {
            $checks[] = $this->approvalCheck($actor->organization_id, $scope);
        }

        return $checks;
    }

    private function databaseCheck(): array
    {
        return $this->measure('database', 'Database reachable and migrated', function (): array {
            DB::select('select 1');
            $applied = DB::table('migrations')->count();
            $files = count(glob(database_path('migrations/*.php')) ?: []);

            return $applied >= $files
                ? ['pass', "Connection ".config('database.default')." answered. {$applied} migrations applied."]
                : ['fail', "Connection ".config('database.default')." answered. ".($files - $applied).' migration(s) not applied.'];
        });
    }

    private function storageCheck(): array
    {
        return $this->measure('storage.private', 'Private object storage round trip', function (): array {
            $diskName = config('filesystems.default');
            if (! filled(config("filesystems.disks.{$diskName}")) || $diskName === null) {
                return ['missing', 'No storage disk is configured.'];
            }
            $disk = Storage::disk($diskName);
            $object = 'readiness/'.Str::uuid().'.txt';
            $token = Str::random(32);
            try {
                $written = $disk->put($object, $token, ['visibility' => 'private']);
                $same = $written && $disk->get($object) === $token;
            } finally {
                $deleted = $disk->delete($object);
            }
            if (! $same) {
                return ['fail', "Disk {$diskName} did not return the object it stored."];
            }
            if (! $deleted) {
                return ['fail', "Disk {$diskName} could not delete the probe object."];
            }
            if (config("filesystems.disks.{$diskName}.driver") === 'local') {
                $root = realpath((string) config("filesystems.disks.{$diskName}.root"));
                $public = realpath(public_path());
                if ($root !== false && $public !== false && str_starts_with($root.DIRECTORY_SEPARATOR, $public.DIRECTORY_SEPARATOR)) {
                    return ['fail', "Disk {$diskName} stores objects under the public web root."];
                }

                return ['pass', "Disk {$diskName} stored, read and deleted a probe outside the public web root. A local disk cannot mark an object private, so staging needs object storage."];
            }
            $visibility = $disk->getVisibility($object) ?? 'unknown';

            return $visibility === 'private'
                ? ['pass', "Disk {$diskName} stored, read and deleted a private object."]
                : ['fail', "Disk {$diskName} stores objects as {$visibility}."];
        });
    }

    private function queueCheck(): array
    {
        return $this->measure('queue.worker', 'Queue worker processes a job', function (): array {
            if (config('queue.default') === 'sync') {
                return ['fail', 'The queue runs in sync mode, so a worker is not in use.'];
            }
            $key = 'readiness:'.Str::uuid();
            InfrastructureProbe::dispatch($key);
            $deadline = microtime(true) + max(1, (int) config('readiness.queue_wait_seconds'));
            do {
                if (Cache::pull($key) === true) {
                    return ['pass', 'A worker picked up the probe job on the '.config('queue.default').' queue.'];
                }
                usleep(200_000);
            } while (microtime(true) < $deadline);

            return ['fail', 'No worker picked up the probe job within '.config('readiness.queue_wait_seconds').' seconds.'];
        });
    }

    private function gatewayCheck(): array
    {
        return $this->measure('deployment.gateway', 'Staging gateway answers', function (): array {
            $url = rtrim((string) config('readiness.gateway_url'), '/');
            if ($url === '') {
                return ['missing', 'READINESS_GATEWAY_URL is not set, so /up was not reached.'];
            }
            $client = Http::timeout(self::PROBE_TIMEOUT);
            if (($caBundle = TlsBundle::caBundle()) !== null) {
                $client = $client->withOptions(['verify' => $caBundle]);
            }
            $response = $client->get($url.'/up');

            return $response->successful()
                ? ['pass', "{$url}/up answered {$response->status()}."]
                : ['fail', "{$url}/up answered {$response->status()}."];
        });
    }

    private function providerAccountCheck(): array
    {
        return $this->measure('telephony.account', 'Exotel sandbox account', function (): array {
            [$configured, $missing] = $this->exotelConfig();
            if ($missing !== []) {
                return ['missing', 'Set '.implode(', ', $missing).' in the secret store.'];
            }
            $response = $this->exotel('Accounts/'.$configured['account_sid']);
            if ($response === null) {
                return ['missing', 'TELEPHONY_PROVIDER is not set to exotel.'];
            }
            if ($response->successful()) {
                $payload = $this->decodeExotel($response);
                $account = $payload['Account'] ?? $payload;

                return ['pass', 'Exotel account '.($account['FriendlyName'] ?? $configured['account_sid']).' answered with '.($account['Type'] ?? 'an unknown').' type.'];
            }

            return ['fail', $this->providerError($response, 'Exotel rejected the account request.')];
        });
    }

    private function providerNumbersCheck(): array
    {
        return $this->measure('telephony.numbers', 'Two approved Exotel numbers', function (): array {
            [$configured, $missing] = $this->exotelConfig();
            $numbers = $configured['numbers'];
            if ($numbers === []) {
                return ['missing', 'EXOTEL_TEST_NUMBERS does not list the two approved numbers.'];
            }
            if ($missing !== []) {
                return ['missing', 'Set '.implode(', ', $missing).' in the secret store.'];
            }
            $response = $this->exotel('Accounts/'.$configured['account_sid'].'/IncomingPhoneNumbers', ['PageSize' => 100]);
            if ($response === null) {
                return ['missing', 'TELEPHONY_PROVIDER is not set to exotel.'];
            }
            if (! $response->successful()) {
                return ['fail', $this->providerError($response, 'Exotel rejected the number request.')];
            }
            $payload = $this->decodeExotel($response);
            $rawNumbers = $payload['IncomingPhoneNumber'] ?? [];
            if (is_array($rawNumbers) && isset($rawNumbers['PhoneNumber'])) {
                $rawNumbers = [$rawNumbers];
            }
            $owned = collect(is_array($rawNumbers) ? $rawNumbers : [])
                ->map(fn (array $number): string => $this->digits((string) ($number['PhoneNumber'] ?? '')))->all();
            $lost = array_values(array_filter($numbers, fn (string $number): bool => ! in_array($this->digits($number), $owned, true)));

            return $lost === []
                ? ['pass', count($numbers).' configured number(s) belong to the account.']
                : ['fail', count($lost).' configured number(s) are not on the account: '.$this->mask($lost[0]).'.'];
        });
    }

    private function approvalCheck(string $organizationId, string $scope): array
    {
        $label = $scope === 'routing' ? 'Super Admin routing sign-off' : 'Super Admin privacy sign-off';

        return $this->measure('signoff.'.$scope, $label, function () use ($organizationId, $scope): array {
            $latest = DB::table('release_approvals')->where('organization_id', $organizationId)
                ->where('scope', $scope)->orderByDesc('id')->first();
            if ($latest === null) {
                return ['missing', "No {$scope} decision is recorded for this organization."];
            }
            if ($latest->decision !== 'approved') {
                return ['fail', "The latest {$scope} decision is {$latest->decision}, recorded ".Carbon::parse($latest->decided_at, 'UTC')->toIso8601String().'.'];
            }

            return ['pass', "Approved by employee {$latest->approver_employee_id} on reference {$latest->reference}."];
        });
    }

    private function measure(string $key, string $label, callable $probe): array
    {
        $start = microtime(true);
        try {
            [$status, $detail] = $probe();
        } catch (Throwable $error) {
            [$status, $detail] = ['fail', $this->clean($error->getMessage())];
        }
        $detail = $this->clean($detail);

        return ['check_key' => $key, 'label' => $label, 'status' => $status,
            'detail' => Str::limit($detail, 500, ''), 'latency_ms' => (int) round((microtime(true) - $start) * 1000),
            'checked_at' => Carbon::now('UTC')];
    }

    private function exotelConfig(): array
    {
        $exotel = config('readiness.telephony.exotel');
        $missing = [];
        foreach (['subdomain' => 'EXOTEL_SUBDOMAIN', 'account_sid' => 'EXOTEL_ACCOUNT_SID',
            'api_key' => 'EXOTEL_API_KEY', 'api_token' => 'EXOTEL_API_TOKEN'] as $field => $name) {
            if (! filled($exotel[$field] ?? null)) {
                $missing[] = $name;
            }
        }

        return [$exotel, $missing];
    }

    private function exotel(string $path, array $query = []): ?Response
    {
        if (Str::lower((string) config('readiness.telephony.provider')) !== 'exotel') {
            return null;
        }
        $exotel = config('readiness.telephony.exotel');
        $client = Http::withBasicAuth($exotel['api_key'], $exotel['api_token'])
            ->timeout(self::PROBE_TIMEOUT)->retry(1, 250);
        if (($caBundle = TlsBundle::caBundle()) !== null) {
            $client = $client->withOptions(['verify' => $caBundle]);
        }

        return $client->get('https://'.$exotel['subdomain'].'/v1/'.$path, $query);
    }

    private function decodeExotel(Response $response): array
    {
        $json = $response->json();
        if (is_array($json)) {
            return $json;
        }
        $body = trim($response->body());
        if ($body === '' || ! str_starts_with($body, '<')) {
            return [];
        }
        $xml = @simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
        if ($xml === false) {
            return [];
        }
        $decoded = json_decode(json_encode($xml, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    private function providerError(Response $response, string $fallback): string
    {
        $message = $response->json('RestException.Message') ?? $response->json('message');

        return $fallback.' Status '.$response->status().(is_string($message) ? ': '.$this->clean($message) : '.');
    }

    private function present(array $names): string
    {
        $missing = array_values(array_filter($names, fn (string $name): bool => ! filled($this->value($name))));

        return $missing === [] ? 'present' : ($missing === $names ? 'missing' : 'partial');
    }

    private function presentApproval(stdClass $row): array
    {
        return ['id' => $row->approval_key, 'scope' => $row->scope, 'decision' => $row->decision,
            'reference' => $row->reference, 'note' => $row->note,
            'approver_employee_id' => $row->approver_employee_id, 'approver_role' => $row->approver_role,
            'decided_at' => Carbon::parse($row->decided_at, 'UTC')->toISOString()];
    }

    private function presentRun(stdClass $run): array
    {
        $checks = DB::table('readiness_checks')->where('run_key', $run->run_key)->orderBy('id')->get()
            ->map(fn (stdClass $check): array => ['key' => $check->check_key, 'label' => $check->label,
                'status' => $check->status, 'detail' => $check->detail,
                'latency_ms' => $check->latency_ms === null ? null : (int) $check->latency_ms,
                'checked_at' => Carbon::parse($check->checked_at, 'UTC')->toISOString()])->all();

        return ['id' => $run->run_key, 'status' => $run->status, 'environment' => $run->environment,
            'started_at' => Carbon::parse($run->started_at, 'UTC')->toISOString(),
            'finished_at' => $run->finished_at === null ? null : Carbon::parse($run->finished_at, 'UTC')->toISOString(),
            'checks' => $checks];
    }

    private function value(string $name): mixed
    {
        return match ($name) {
            'TELEPHONY_PROVIDER' => config('readiness.telephony.provider'),
            'EXOTEL_SUBDOMAIN', 'EXOTEL_ACCOUNT_SID', 'EXOTEL_API_KEY', 'EXOTEL_API_TOKEN' =>
                config('readiness.telephony.exotel.'.Str::after($name, 'EXOTEL_')),
            'EXOTEL_TEST_NUMBERS' => config('readiness.telephony.exotel.numbers'),
            'DB_CONNECTION' => config('database.default'),
            'DB_HOST' => config('database.connections.'.config('database.default').'.host'),
            'DB_PORT' => config('database.connections.'.config('database.default').'.port'),
            'DB_DATABASE' => config('database.connections.'.config('database.default').'.database'),
            'DB_USERNAME' => config('database.connections.'.config('database.default').'.username'),
            'DB_PASSWORD' => config('database.connections.'.config('database.default').'.password'),
            'AWS_ACCESS_KEY_ID' => config('filesystems.disks.s3.key'),
            'AWS_SECRET_ACCESS_KEY' => config('filesystems.disks.s3.secret'),
            'AWS_BUCKET' => config('filesystems.disks.s3.bucket'),
            'AWS_DEFAULT_REGION' => config('filesystems.disks.s3.region'),
            'AWS_ENDPOINT' => config('filesystems.disks.s3.endpoint'),
            'MAIL_HOST' => config('mail.mailers.smtp.host'),
            'MAIL_PORT' => config('mail.mailers.smtp.port'),
            'MAIL_FROM_ADDRESS' => config('mail.from.address'),
            default => null,
        };
    }

    private function digits(string $number): string
    {
        $digits = preg_replace('/\D+/', '', $number) ?? '';

        return Str::length($digits) > 10 ? Str::substr($digits, -10) : $digits;
    }

    private function mask(string $number): string
    {
        $digits = $this->digits($number);

        return Str::length($digits) > 4 ? '••••'.Str::substr($digits, -4) : '••••';
    }

    // Provider messages can echo request details, so keep only plain text without credentials.
    private function clean(string $message): string
    {
        $stripped = preg_replace('/(https?:\/\/)[^\s@]+@/i', '$1', $message) ?? $message;
        foreach ($this->secrets() as $secret) {
            $stripped = str_replace($secret, '••••', $stripped);
        }

        return trim(preg_replace('/\s+/', ' ', $stripped) ?? $stripped);
    }

    private function secrets(): array
    {
        $disk = config('filesystems.disks.s3');

        return array_values(array_filter([
            config('readiness.telephony.exotel.api_key'), config('readiness.telephony.exotel.api_token'),
            config('readiness.telephony.exotel.account_sid'), $disk['secret'] ?? null, $disk['key'] ?? null,
            config('database.connections.'.config('database.default').'.password'),
        ], fn ($value): bool => is_string($value) && Str::length($value) > 3));
    }
}
