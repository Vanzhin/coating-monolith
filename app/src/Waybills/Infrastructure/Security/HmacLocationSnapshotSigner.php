<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Security;

use App\Waybills\Application\Service\LocationSnapshotConflictException;
use App\Waybills\Application\Service\LocationSnapshotSigner;
use App\Waybills\Domain\Aggregate\Route\Location;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class HmacLocationSnapshotSigner implements LocationSnapshotSigner
{
    public function __construct(
        #[Autowire('%kernel.secret%')] private string $secret,
    ) {
    }

    public function sign(string $context, Location ...$locations): string
    {
        $map = [];
        foreach ($locations as $location) {
            if (null === $location->id) {
                continue;
            }
            $id = (string) $location->id;
            $hash = $location->snapshotHash();
            if (isset($map[$id]) && $map[$id] !== $hash) {
                throw new LocationSnapshotConflictException(message: 'Для одной точки указаны разные данные.');
            }
            $map[$id] = $hash;
        }

        return $this->signMap($context, $map);
    }

    public function refreshTransition(string $context, string $receipt, Location $before, Location $after): ?string
    {
        $map = $this->verify($context, $receipt);
        if (null === $map || null === $before->id || null === $after->id || !$before->id->equals($after->id)) {
            return null;
        }
        $id = (string) $before->id;
        if (!isset($map[$id]) || !hash_equals($map[$id], $before->snapshotHash())) {
            return null;
        }
        $map[$id] = $after->snapshotHash();

        return $this->signMap($context, $map);
    }

    public function verify(string $context, string $receipt): ?array
    {
        $parts = explode('.', $receipt, 2);
        if (2 !== count($parts) || !hash_equals($this->signature($parts[0]), $parts[1])) {
            return null;
        }
        $decoded = $this->decode($parts[0]);
        if (null === $decoded) {
            return null;
        }
        $data = json_decode($decoded, true);
        if (!is_array($data) || $context !== ($data['context'] ?? null) || !is_array($data['locations'] ?? null)) {
            return null;
        }
        $locations = [];
        foreach ($data['locations'] as $id => $hash) {
            if (!is_string($id) || !is_string($hash)) {
                return null;
            }
            $locations[$id] = $hash;
        }

        return $locations;
    }

    /** @param array<string, string> $map */
    private function signMap(string $context, array $map): string
    {
        ksort($map);
        $payload = $this->encode(json_encode(
            ['context' => $context, 'locations' => $map],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        ));

        return $payload.'.'.$this->signature($payload);
    }

    private function signature(string $payload): string
    {
        return hash_hmac('sha256', $payload, $this->secret);
    }

    private function encode(string $payload): string
    {
        return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
    }

    private function decode(string $payload): ?string
    {
        $padding = (4 - strlen($payload) % 4) % 4;
        $decoded = base64_decode(strtr($payload, '-_', '+/').str_repeat('=', $padding), true);

        return false === $decoded ? null : $decoded;
    }
}
