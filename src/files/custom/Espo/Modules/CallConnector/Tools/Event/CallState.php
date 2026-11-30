<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Event;

use DateTimeImmutable;

final class CallState
{
    public function __construct(
        public readonly string $status,
        public readonly DateTimeImmutable $startedAt,
        public readonly ?DateTimeImmutable $answeredAt = null,
        public readonly ?DateTimeImmutable $endedAt = null,
        public readonly ?string $assignedUserId = null,
        public readonly string $agentLoginId = '',
        public readonly bool $missed = false,
    ) {}
}
