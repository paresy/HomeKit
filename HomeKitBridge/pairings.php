<?php

declare(strict_types=1);

class HomeKitPairings
{
    private $sendDebug = null;
    private $readPairings = null;
    private $writePairings = null;

    public function __construct(callable $sendDebug, callable $readPairings, callable $writePairings)
    {
        $this->sendDebug = $sendDebug;
        $this->readPairings = $readPairings;
        $this->writePairings = $writePairings;
    }

    public function addPairing(string $identifier, string $publicKey, int $permissions): void
    {
        $this->SendDebug('Saving pairing for identifier: ' . $identifier);

        $pairings = ($this->readPairings)();

        $pairings[$identifier] = [
            'publicKey'   => bin2hex($publicKey),
            'permissions' => $permissions
        ];

        ($this->writePairings)($pairings);
    }

    public function removePairing(string $identifier): void
    {
        $this->SendDebug('Removing pairing for identifier: ' . $identifier);

        $pairings = ($this->readPairings)();

        unset($pairings[$identifier]);

        ($this->writePairings)($pairings);
    }

    public function clearPairings(): void
    {
        $this->SendDebug('Clearing pairings');

        ($this->writePairings)([]);
    }

    public function hasPairings(): bool
    {
        return count(($this->readPairings)()) > 0;
    }

    public function listPairings(): array
    {
        $this->SendDebug('Requesting list of pairings');

        return array_keys(($this->readPairings)());
    }

    public function getPairingPublicKey(string $identifier): string
    {
        $this->SendDebug('Loading pairing public key for identifier: ' . $identifier);

        $pairings = ($this->readPairings)();

        if (!isset($pairings[$identifier])) {
            return '';
        }

        return hex2bin($pairings[$identifier]['publicKey']);
    }

    public function getPairingPermissions(string $identifier): int
    {
        $this->SendDebug('Loading pairing permissions for identifier: ' . $identifier);

        $pairings = ($this->readPairings)();

        if (!isset($pairings[$identifier])) {
            return -1;
        }

        return $pairings[$identifier]['permissions'];
    }

    private function SendDebug(string $message): void
    {
        ($this->sendDebug)('HomeKitPairings', $message, 0);
    }
}
