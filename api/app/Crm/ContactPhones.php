<?php

namespace App\Crm;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

final class ContactPhones
{
    public function normalize(string $phone, string $country): string
    {
        $util = PhoneNumberUtil::getInstance();
        $country = strtoupper($country);
        if (! in_array($country, $util->getSupportedRegions(), true)) {
            throw ValidationException::withMessages(['country' => 'Choose a valid two-letter country code.']);
        }
        try {
            $parsed = $util->parse($phone, $country);
            if ($util->isValidNumber($parsed) && ! $parsed->hasExtension()) {
                return $util->format($parsed, PhoneNumberFormat::E164);
            }
        } catch (NumberParseException) {
            // Return the same field error for all invalid numbers.
        }
        throw ValidationException::withMessages(['phone' => 'Enter a valid phone number without an extension.']);
    }

    // The caller holds the organization lock throughout this write.
    public function storage(string $organization, string $number): array
    {
        return ['phone_index_id' => $this->index($organization, $number), 'encrypted_phone' => Crypt::encryptString($number)];
    }

    public function matches(string $ciphertext, string $number): bool
    {
        return Crypt::decryptString($ciphertext) === $number;
    }

    public function reindex(string $organization): int
    {
        return DB::transaction(function () use ($organization): int {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->firstOrFail();
            $contacts = DB::table('crm_contacts')->whereIn('branch_id', DB::table('branches')->where('organization_id', $organization)->select('id'));
            $count = 0;
            foreach ($contacts->lazyById(250) as $contact) {
                $new = $this->index($organization, Crypt::decryptString($contact->encrypted_phone));
                if ($contact->phone_index_id !== $new) {
                    DB::table('crm_contacts')->where('id', $contact->id)->update(['phone_index_id' => $new]);
                    $count++;
                }
            }
            DB::table('crm_phone_index')->where('organization_id', $organization)
                ->whereNotIn('id', DB::table('crm_contacts')->select('phone_index_id'))->delete();

            return $count;
        }, 3);
    }

    // Read the private index without creating an entry.
    public function lookup(string $organization, string $number): ?string
    {
        return DB::table('crm_phone_index')->where(['organization_id' => $organization,
            'key_version' => config('crm.index_version'), 'digest' => $this->digest($organization, $number)])->value('id');
    }

    private function digest(string $organization, string $number): string
    {
        $key = base64_decode((string) config('crm.index_key'), true);
        abort_unless($key !== false && strlen($key) === 32 && config('crm.index_version') > 0, 503);

        return hash_hmac('sha256', "crm-phone\0".$organization."\0".$number, $key);
    }

    private function index(string $organization, string $number): string
    {
        $version = config('crm.index_version');
        $match = ['organization_id' => $organization, 'key_version' => $version,
            'digest' => $this->digest($organization, $number)];
        $id = DB::table('crm_phone_index')->where($match)->value('id');
        if ($id === null) {
            $id = (string) Str::ulid();
            DB::table('crm_phone_index')->insert(['id' => $id] + $match);
        }

        return $id;
    }
}
