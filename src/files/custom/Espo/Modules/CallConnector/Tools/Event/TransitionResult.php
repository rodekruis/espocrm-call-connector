<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Event;

final class TransitionResult
{
    /** @param list<string> $warnings */
    public function __construct(
        public readonly CallState $state,
        public readonly bool $created,
        public readonly array $warnings,
    ) {}
}
