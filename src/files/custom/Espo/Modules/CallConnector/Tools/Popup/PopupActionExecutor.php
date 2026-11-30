<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Popup;

use Closure;
use Espo\Core\Exceptions\Forbidden;
use Espo\Modules\CallConnector\Tools\Config\SettingsProvider;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use RuntimeException;
use Throwable;

final class PopupActionExecutor
{
    public function __construct(
        private readonly EntityManager $entityManager,
        private readonly PopupAccess $access,
        private readonly PopupPublisher $publisher,
    ) {}

    /** @param Closure(Entity): void $action */
    public function execute(?string $eventId, Closure $action, bool $dismiss = false): void
    {
        $transaction = $this->entityManager->getTransactionManager();
        $transaction->start();

        try {
            $lock = $this->entityManager->getRDBRepository('Integration')
                ->where(['id' => SettingsProvider::INTEGRATION_ID])->forUpdate()->findOne();

            if ($lock === null) {
                throw new RuntimeException('Call Connector integration is not configured.');
            }

            $event = $this->access->getOwnedEvent($eventId);

            if ($event->get('popupState') !== 'pending') {
                throw new Forbidden();
            }

            $call = $this->access->getEditableCall($event);
            $action($call);
            $changes = [];

            if ($dismiss) {
                $userId = $event->get('userId');
                $type = $event->get('eventType');

                if (!is_string($userId) || !is_string($type)) {
                    throw new RuntimeException('Invalid popup event.');
                }

                $event->set('popupState', 'dismissed');
                $this->entityManager->saveEntity($event);
                $changes[] = [
                    'userId' => $userId,
                    'eventId' => $event->getId(),
                    'callId' => $call->getId(),
                    'eventType' => $type,
                    'state' => 'dismissed',
                ];
            }

            $transaction->commit();
        } catch (Throwable $exception) {
            $transaction->rollback();
            throw $exception;
        }

        $this->publisher->publish($changes);
    }
}
