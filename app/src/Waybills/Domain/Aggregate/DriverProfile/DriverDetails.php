<?php

declare(strict_types=1);

namespace App\Waybills\Domain\Aggregate\DriverProfile;

use App\Shared\Domain\ValueObject\FullName;

final readonly class DriverDetails
{
    public DriverLicense $licenseNumber;
    public Snils $snils;

    public function __construct(
        public FullName $fullName,
        string $licenseNumber,
        public \DateTimeImmutable $licenseIssuedAt,
        string $snils,
    ) {
        $this->licenseNumber = new DriverLicense($licenseNumber);
        $this->snils = new Snils($snils);
    }
}
