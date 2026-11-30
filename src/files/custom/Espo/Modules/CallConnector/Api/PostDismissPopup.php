<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Modules\CallConnector\Tools\Config\SettingsProvider;
use Espo\Modules\CallConnector\Tools\Popup\PopupAccess;
use Espo\Modules\CallConnector\Tools\Popup\PopupPublisher;
use Espo\ORM\EntityManager;
use RuntimeException;
use Throwable;

final class PostDismissPopup implements Action
{
    public function __construct(
        private readonly PopupAccess $access,
        private readonly PopupPublisher $publisher,
        private readonly EntityManager $entityManager,
    ) {}

    public function process(Request $request): Response
    {
        $transaction = $this->entityManager->getTransactionManager();
        $transaction->start();

        try {
            $lock = $this->entityManager->getRDBRepository('Integration')
                ->where(['id' => SettingsProvider::INTEGRATION_ID])->forUpdate()->findOne();

            if ($lock === null) {
                throw new RuntimeException('Call Connector integration is not configured.');
            }

            $event = $this->access->getOwnedEvent($request->getRouteParam('eventId'));
            $state = $event->get('popupState');
            $changes = [];

            if ($state === 'pending') {
                $event->set('popupState', 'dismissed');
                $this->entityManager->saveEntity($event);
                $userId = $event->get('userId');
                $callId = $event->get('callId');
                $type = $event->get('eventType');

                if (!is_string($userId) || !is_string($callId) || !is_string($type)) {
                    throw new RuntimeException('Invalid popup event.');
                }

                $changes[] = [
                    'userId' => $userId,
                    'eventId' => $event->getId(),
                    'callId' => $callId,
                    'eventType' => $type,
                    'state' => 'dismissed',
                ];
                $state = 'dismissed';
            }

            $transaction->commit();
        } catch (Throwable $exception) {
            $transaction->rollback();
            throw $exception;
        }

        $this->publisher->publish($changes);

        return ResponseComposer::json(['ok' => true, 'state' => $state]);
    }
}
