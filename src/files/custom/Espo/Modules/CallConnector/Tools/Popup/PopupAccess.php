<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Popup;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class PopupAccess
{
    public function __construct(
        private readonly EntityManager $entityManager,
        private readonly User $user,
        private readonly Acl $acl,
    ) {}

    public function getOwnedEvent(?string $eventId): Entity
    {
        if ($eventId === null || $eventId === '') {
            throw new BadRequest();
        }

        $event = $this->entityManager->getEntityById('CallConnectorEvent', $eventId);

        if ($event === null) {
            throw new NotFound();
        }

        if ($this->user->isPortal() || $event->get('userId') !== $this->user->getId()) {
            throw new Forbidden();
        }

        return $event;
    }

    public function getReadableCall(Entity $event): Entity
    {
        $callId = $event->get('callId');

        if (!is_string($callId) || $callId === '') {
            throw new NotFound();
        }

        $call = $this->entityManager->getEntityById('Call', $callId);

        if ($call === null) {
            throw new NotFound();
        }

        if (!$this->acl->checkEntityRead($call)) {
            throw new Forbidden();
        }

        return $call;
    }

    public function getEditableCall(Entity $event): Entity
    {
        $call = $this->getReadableCall($event);

        if (!$this->acl->checkEntityEdit($call)) {
            throw new Forbidden();
        }

        return $call;
    }
}
