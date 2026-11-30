<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Event;

final class ProcessingResult
{
    /**
     * @param list<string> $warnings
     * @param list<array{userId: string, eventId: string, callId: string, eventType: string, state: string}> $popupChanges
     */
    public function __construct(
        public readonly string $eventId,
        public readonly string $callId,
        public readonly int $matchCount,
        public readonly bool $duplicate,
        public readonly array $warnings,
        public readonly array $popupChanges = [],
    ) {}
}
