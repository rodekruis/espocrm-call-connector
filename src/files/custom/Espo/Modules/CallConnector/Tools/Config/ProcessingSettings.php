<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Config;

final class ProcessingSettings
{
    /**
     * @param list<string> $matchEntityTypes
     * @param list<string> $teamIds
     */
    public function __construct(
        public readonly array $matchEntityTypes,
        public readonly bool $matchUserName,
        public readonly int $correlationWindowMinutes,
        public readonly string $callNameTemplate,
        public readonly array $teamIds,
    ) {}
}
