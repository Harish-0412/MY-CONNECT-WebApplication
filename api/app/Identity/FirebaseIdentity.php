<?php

namespace App\Identity;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use JsonException;

final readonly class FirebaseIdentity
{
    private function __construct(
        public string $uid,
        public string $email,
        public int $expiresAt,
        public bool $totpEnrolled,
        public bool $totpVerified,
    ) {}

    public static function fromToken(string $token): self
    {
        $project = config('firebase.project_id');
        $parts = explode('.', $token);
        abort_unless(count($parts) === 3, 401, 'Sign in again to continue.');
        $claims = self::claims($parts[1]);
        $now = now()->timestamp;
        $uid = $claims['sub'] ?? null;
        $email = $claims['email'] ?? null;
        $expires = $claims['exp'] ?? null;
        $authTime = $claims['auth_time'] ?? null;
        abort_unless(($claims['iss'] ?? null) === 'https://securetoken.google.com/'.$project
            && ($claims['aud'] ?? null) === $project
            && ! isset($claims['firebase']['tenant'])
            && is_int($expires) && $expires > $now
            && is_int($authTime) && $authTime <= $now
            && is_int($claims['iat'] ?? null) && $claims['iat'] <= $now
            && is_string($uid) && strlen($uid) > 0 && strlen($uid) <= 128
            && is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($email) <= 254, 401);

        // Identity Toolkit validates the entire signed token against this project before returning its account.
        $client = Http::acceptJson()->timeout(8)->withQueryParameters(['key' => config('firebase.web_api_key')]);
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA') && ! ini_get('curl.cainfo') && ! ini_get('openssl.cafile')) {
            $client->withOptions(['curl' => [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA]]);
        }
        try {
            $response = $client->post('https://identitytoolkit.googleapis.com/v1/accounts:lookup', ['idToken' => $token]);
        } catch (ConnectionException) {
            abort(503, 'Firebase is temporarily unavailable. Try again.');
        }
        abort_if($response->serverError() || $response->status() === 429, 503, 'Firebase is temporarily unavailable. Try again.');
        $account = $response->successful() ? $response->json('users.0') : null;
        abort_unless(is_array($account) && ($account['localId'] ?? null) === $uid
            && strcasecmp((string) ($account['email'] ?? ''), $email) === 0 && ! ($account['disabled'] ?? false)
            && $authTime >= (int) ($account['validSince'] ?? 0), 401, 'Sign in again to continue.');
        abort_unless(($account['emailVerified'] ?? null) === true && ($claims['email_verified'] ?? null) === true,
            403, 'Verify your email address first.');

        $enrollment = $claims['firebase']['second_factor_identifier'] ?? null;
        $totp = array_column(array_filter($account['mfaInfo'] ?? [], fn ($factor) => isset($factor['totpInfo'])), 'mfaEnrollmentId');

        return new self($uid, strtolower($email), $expires, $totp !== [],
            ($claims['firebase']['sign_in_second_factor'] ?? null) === 'totp'
            && is_string($enrollment) && in_array($enrollment, $totp, true));
    }

    private static function claims(string $payload): array
    {
        $decoded = base64_decode(strtr($payload, '-_', '+/'), true);
        abort_if($decoded === false, 401);

        try {
            $claims = json_decode($decoded, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            abort(401);
        }
        abort_unless(is_array($claims), 401);

        return $claims;
    }
}
