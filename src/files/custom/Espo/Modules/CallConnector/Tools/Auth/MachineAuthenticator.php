<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Auth;

use InvalidArgumentException;

final class MachineAuthenticator
{
    /** @param list<string> $allowedIpAddresses */
    public function __construct(
        private readonly bool $enabled,
        private readonly string $accessKey,
        private readonly array $allowedIpAddresses = [],
    ) {}

    public function authenticate(?string $headerKey, ?string $bodyKey, string $remoteAddress): int
    {
        if (!$this->enabled) {
            return 503;
        }

        $key = $headerKey ?? $bodyKey;

        if ($this->accessKey === '' || $key === null || !hash_equals($this->accessKey, $key)) {
            return 401;
        }

        if ($this->allowedIpAddresses !== [] && !$this->isAllowed($remoteAddress)) {
            return 403;
        }

        return 200;
    }

    private function isAllowed(string $remoteAddress): bool
    {
        $remote = inet_pton($remoteAddress);

        if ($remote === false) {
            return false;
        }

        $matched = false;

        foreach ($this->allowedIpAddresses as $entry) {
            $parts = explode('/', trim($entry));

            if (count($parts) > 2 || $parts[0] === '') {
                throw new InvalidArgumentException('Invalid IP allow-list entry.');
            }

            $network = inet_pton($parts[0]);

            if ($network === false) {
                throw new InvalidArgumentException('Invalid IP allow-list entry.');
            }

            $maxBits = strlen($network) * 8;
            $prefix = $maxBits;

            if (isset($parts[1])) {
                if (!preg_match('/^(0|[1-9][0-9]{0,2})$/D', $parts[1]) || (int) $parts[1] > $maxBits) {
                    throw new InvalidArgumentException('Invalid IP allow-list prefix.');
                }

                $prefix = (int) $parts[1];
            }

            if (strlen($network) !== strlen($remote)) {
                continue;
            }

            $bytes = intdiv($prefix, 8);
            $bits = $prefix % 8;

            if (substr($network, 0, $bytes) !== substr($remote, 0, $bytes)) {
                continue;
            }

            if ($bits !== 0) {
                $mask = (0xff << (8 - $bits)) & 0xff;

                if ((ord($network[$bytes]) & $mask) !== (ord($remote[$bytes]) & $mask)) {
                    continue;
                }
            }

            $matched = true;
        }

        return $matched;
    }
}
