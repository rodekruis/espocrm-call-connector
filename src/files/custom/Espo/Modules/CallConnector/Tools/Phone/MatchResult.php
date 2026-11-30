<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Phone;

final class MatchResult
{
    /** @param list<array{entityType: string, id: string}> $records */
    public function __construct(
        public readonly int $count,
        public readonly array $records,
    ) {}
}
