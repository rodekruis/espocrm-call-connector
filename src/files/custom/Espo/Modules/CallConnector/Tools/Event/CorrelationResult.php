<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Event;

use Espo\ORM\Entity;

final class CorrelationResult
{
    public function __construct(
        public readonly ?Entity $call,
        public readonly bool $ambiguous = false,
    ) {}
}
