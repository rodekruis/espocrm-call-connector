<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Phone;

final class NormalizedNumber
{
    public function __construct(
        public readonly bool $withheld,
        public readonly string $e164Digits,
        public readonly string $national,
        public readonly string $display,
        public readonly bool $foreign,
    ) {}
}
