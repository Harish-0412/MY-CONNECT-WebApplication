<?php

namespace App\Telephony;

use InvalidArgumentException;

final class TelephonyManager
{
    public function __construct(
        private FakeTelephonyProvider $fake,
        private ExotelProvider $exotel,
    ) {}

    public function active(): TelephonyProvider
    {
        return $this->driver((string) config('telephony.provider', 'fake'));
    }

    public function driver(string $name): TelephonyProvider
    {
        return match (strtolower($name)) {
            'fake' => $this->fake,
            'exotel' => $this->exotel,
            default => throw new InvalidArgumentException("Unsupported telephony provider [{$name}]."),
        };
    }

    public function simulationAllowed(): bool
    {
        return $this->active()->providerKey() === 'fake'
            && app()->environment(['local', 'testing']);
    }
}
