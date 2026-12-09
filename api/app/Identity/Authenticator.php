<?php

namespace App\Identity;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;

final class Authenticator
{
    public function __construct(
        private Google2FA $totp,
        private WorkforceAccess $access,
        private PrivilegedAudit $audit,
    ) {}

    public function setup(User $user): array
    {
        $user = DB::transaction(function () use ($user): User {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->mfa_confirmed_at !== null, 409);
            if ($locked->mfa_secret === null) {
                $locked->forceFill(['mfa_secret' => $this->totp->generateSecretKey(32)])->save();
            }

            return $locked;
        }, 3);
        $uri = $this->totp->getQRCodeUrl(config('app.name'), $user->email, $user->mfa_secret);
        $qr = (new Writer(new ImageRenderer(new RendererStyle(220), new SvgImageBackEnd)))->writeString($uri);

        return ['secret' => $user->mfa_secret, 'qr_code' => 'data:image/svg+xml;base64,'.base64_encode($qr)];
    }

    public function confirm(User $user, string $code): array
    {
        return DB::transaction(function () use ($user, $code): array {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->session_version === $user->session_version, 401);
            abort_if($locked->mfa_confirmed_at !== null, 409);
            $employee = $this->access->current($locked);
            $this->verifyCode($locked, $code);
            $codes = array_map(fn () => bin2hex(random_bytes(8)), range(1, 8));
            $locked->forceFill([
                'mfa_confirmed_at' => now('UTC'),
                'mfa_recovery_codes' => array_map(fn (string $recovery) => hash('sha256', $recovery), $codes),
                'session_version' => $locked->session_version + 1,
            ])->save();
            $this->audit->record($employee, $employee, 'administrator.mfa_enrolled', 'Authenticator enrollment confirmed');

            return [$locked, $codes];
        }, 3);
    }

    public function completeChallenge(int $id, int $version, string $value, bool $recovery): User
    {
        return DB::transaction(function () use ($id, $version, $value, $recovery): User {
            $user = User::whereKey($id)->lockForUpdate()->first();
            abort_unless($user?->session_version === $version && $user->mfa_confirmed_at !== null, 401);
            $employee = $this->access->current($user);

            if ($recovery) {
                $codes = $user->mfa_recovery_codes ?? [];
                $hash = hash('sha256', strtolower(trim($value)));
                $matching = array_search($hash, $codes, true);
                if ($matching === false) {
                    throw ValidationException::withMessages(['code' => 'The recovery code is invalid or already used.']);
                }
                unset($codes[$matching]);
                $user->forceFill(['mfa_recovery_codes' => array_values($codes)]);
                $this->audit->record($employee, $employee, 'administrator.mfa_recovery_used', 'One-use recovery code accepted');
            } else {
                $this->verifyCode($user, $value);
            }
            $user->save();

            return $user;
        }, 3);
    }

    private function verifyCode(User $user, string $code): void
    {
        $step = $user->mfa_secret && preg_match('/\A[0-9]{6}\z/', $code)
            ? $this->totp->verifyKeyNewer($user->mfa_secret, $code, $user->mfa_last_step ?? 0, 1)
            : false;
        if ($step === false) {
            throw ValidationException::withMessages(['code' => 'Enter a current authenticator code that has not been used.']);
        }
        $user->forceFill(['mfa_last_step' => $step]);
    }
}
