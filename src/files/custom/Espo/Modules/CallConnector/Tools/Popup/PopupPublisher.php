<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Popup;

use Espo\Core\WebSocket\Submission;
use Espo\Core\Utils\Log;
use Throwable;

final class PopupPublisher
{
    public function __construct(
        private readonly Submission $submission,
        private readonly Log $log,
    ) {}

    /** @param list<array{userId: string, eventId: string, callId: string, eventType: string, state: string}> $changes */
    public function publish(array $changes): void
    {
        foreach ($changes as $change) {
            try {
                $this->submission->submit('popupNotifications.callConnector', $change['userId'], [
                    'list' => [[
                        'id' => $change['eventId'],
                        'data' => [
                            'eventId' => $change['eventId'],
                            'callId' => $change['callId'],
                            'eventType' => $change['eventType'],
                            'state' => $change['state'],
                        ],
                    ]],
                ]);
            } catch (Throwable $exception) {
                $this->log->error('Call Connector popup submission failed.', [
                    'eventId' => $change['eventId'],
                    'type' => $exception::class,
                ]);
            }
        }
    }
}
