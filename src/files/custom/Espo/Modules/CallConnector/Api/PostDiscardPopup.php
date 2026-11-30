<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Api;

use Espo\Core\Acl;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\Forbidden;
use Espo\Modules\CallConnector\Tools\Popup\PopupActionExecutor;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class PostDiscardPopup implements Action
{
    public function __construct(
        private readonly PopupActionExecutor $executor,
        private readonly EntityManager $entityManager,
        private readonly Acl $acl,
    ) {}

    public function process(Request $request): Response
    {
        $this->executor->execute($request->getRouteParam('eventId'), function (Entity $call): void {
            if (!$this->acl->checkField('Call', 'callConnectorDiscarded', 'edit')) {
                throw new Forbidden();
            }

            $call->set('callConnectorDiscarded', true);
            $this->entityManager->saveEntity($call);
        }, true);

        return ResponseComposer::json(['ok' => true]);
    }
}
