<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Popup;

use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class PopupManager
{
    public function __construct(private readonly EntityManager $entityManager) {}

    /**
     * The caller owns the transaction covering the event and popup changes.
     *
     * @param list<string> $warnings
     * @return list<array{userId: string, eventId: string, callId: string, eventType: string, state: string}>
     */
    public function apply(Entity $event, array $warnings): array
    {
        $type = $event->get('eventType');
        $callId = $event->get('callId');
        $userId = $event->get('userId');

        if (!is_string($type) || !is_string($callId) || $callId === '') {
            return [];
        }

        if (!in_array($type, ['ringing', 'answered', 'ended'], true) || in_array('call_already_ended', $warnings, true)) {
            return [];
        }

        if ($type === 'ringing' && in_array('event_out_of_order', $warnings, true)) {
            return [];
        }

        $pending = $this->entityManager->getRDBRepository('CallConnectorEvent')
            ->where(['callId' => $callId, 'popupState' => 'pending'])->find();
        $changes = [];

        foreach ($pending as $previous) {
            $previousType = $previous->get('eventType');
            $previousUser = $previous->get('userId');
            $supersede = $type === 'answered' ||
                ($type === 'ended' && $previousType === 'ringing') ||
                ($type === 'ringing' && $previousType === 'ringing' && $previousUser !== $userId);

            if (!$supersede || !is_string($previousUser) || !is_string($previousType)) {
                continue;
            }

            $previous->set('popupState', 'superseded');
            $this->entityManager->saveEntity($previous);
            $changes[] = $this->change($previousUser, $previous->getId(), $callId, $previousType, 'superseded');
        }

        if ($type === 'ended' || !is_string($userId) || $userId === '') {
            return $changes;
        }

        $preferences = $this->entityManager->getEntityById('Preferences', $userId);

        if (
            $preferences?->get('callConnectorPopupEnabled') === false ||
            ($type === 'ringing' && $preferences?->get('callConnectorPopupOnRinging') !== true)
        ) {
            return $changes;
        }

        $event->set('popupState', 'pending');
        $this->entityManager->saveEntity($event);
        $changes[] = $this->change($userId, $event->getId(), $callId, $type, 'pending');

        return $changes;
    }

    /** @return array{userId: string, eventId: string, callId: string, eventType: string, state: string} */
    private function change(string $userId, string $eventId, string $callId, string $type, string $state): array
    {
        return ['userId' => $userId, 'eventId' => $eventId, 'callId' => $callId, 'eventType' => $type, 'state' => $state];
    }
}
