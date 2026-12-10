<?php

namespace App\Support;

final class TlsBundle
{
    public static function caBundle(): ?string
    {
        $configured = config('telephony.exotel.ca_bundle');
        if (is_string($configured) && $configured !== '' && is_file($configured)) {
            return $configured;
        }

        $ini = ini_get('curl.cainfo') ?: ini_get('openssl.cafile');
        if (is_string($ini) && $ini !== '' && is_file($ini)) {
            return $ini;
        }

        foreach ([
            'C:\Program Files\Git\ucrt64\etc\ssl\certs\ca-bundle.crt',
            'C:\Program Files\Git\mingw64\etc\ssl\certs\ca-bundle.crt',
            'C:\Program Files\Git\usr\ssl\certs\ca-bundle.crt',
            '/etc/ssl/certs/ca-certificates.crt',
        ] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
