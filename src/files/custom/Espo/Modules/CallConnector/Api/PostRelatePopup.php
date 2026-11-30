<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Api;

use Espo\Core\Acl;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Metadata;
use Espo\Modules\CallConnector\Tools\Popup\PopupActionExecutor;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use RuntimeException;

final class PostRelatePopup implements Action
{
    public function __construct(
        private readonly PopupActionExecutor $executor,
        private readonly EntityManager $entityManager,
        private readonly Acl $acl,
        private readonly Metadata $metadata,
    ) {}

    public function process(Request $request): Response
    {
        if (strlen($request->getBodyContents() ?? '') > 16384) {
            throw new BadRequest();
        }

        $id = $request->getParsedBody()->relatedCallId ?? null;

        if (!is_string($id) || $id === '' || strlen($id) > 100) {
            throw new BadRequest();
        }

        $this->executor->execute($request->getRouteParam('eventId'), function (Entity $call) use ($id): void {
            $related = $this->entityManager->getEntityById('Call', $id);
            $statuses = $this->metadata->get(['app', 'callConnector', 'openRequestFilter', 'status']);

            if (!is_array($statuses)) {
                throw new RuntimeException('Invalid Call Connector open request configuration.');
            }

            $number = $call->get('callConnectorCallerNormalized');

            if (
                $related === null || $related->getId() === $call->getId() ||
                !$this->acl->checkEntityRead($related) ||
                !$this->acl->checkField('Call', 'callConnectorRelatedCall', 'edit') ||
                !$this->acl->checkField('Call', 'callConnectorCallerNormalized', 'read') ||
                !$this->acl->checkField('Call', 'status', 'read') ||
                !is_string($number) || $number === '' ||
                $related->get('callConnectorCallerNormalized') !== $number ||
                !in_array($related->get('status'), $statuses, true)
            ) {
                throw new Forbidden();
            }

            $call->set('callConnectorRelatedCallId', $id);
            $this->entityManager->saveEntity($call);
        });

        return ResponseComposer::json(['ok' => true]);
    }
}
