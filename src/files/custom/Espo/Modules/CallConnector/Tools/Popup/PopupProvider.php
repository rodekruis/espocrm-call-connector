<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Popup;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Tools\PopupNotification\Item;
use Espo\Tools\PopupNotification\Provider;

final class PopupProvider implements Provider
{
    public function __construct(private readonly EntityManager $entityManager) {}

    public function get(User $user): array
    {
        $preferences = $this->entityManager->getEntityById('Preferences', $user->getId());

        if ($preferences !== null && $preferences->get('callConnectorPopupEnabled') === false) {
            return [];
        }

        $since = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-30 minutes')->format('Y-m-d H:i:s');
        $events = $this->entityManager->getRDBRepository('CallConnectorEvent')
            ->where(['userId' => $user->getId(), 'popupState' => 'pending', 'createdAt>=' => $since])
            ->order('createdAt', 'ASC')
            ->find();
        $items = [];

        foreach ($events as $event) {
            $callId = $event->get('callId');
            $type = $event->get('eventType');

            if (!is_string($callId) || $callId === '' || !is_string($type)) {
                continue;
            }

            if ($type === 'ringing' && $preferences?->get('callConnectorPopupOnRinging') !== true) {
                continue;
            }

            $items[] = new Item($event->getId(), (object) [
                'eventId' => $event->getId(),
                'callId' => $callId,
                'eventType' => $type,
                'state' => 'pending',
            ]);
        }

        return $items;
    }
}
