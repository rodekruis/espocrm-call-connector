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
use Espo\Modules\CallConnector\Tools\Config\SettingsProvider;
use Espo\Modules\CallConnector\Tools\Phone\CallerMatcher;
use Espo\Modules\CallConnector\Tools\Popup\PopupActionExecutor;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class PostLinkPopup implements Action
{
    public function __construct(
        private readonly PopupActionExecutor $executor,
        private readonly EntityManager $entityManager,
        private readonly Acl $acl,
        private readonly SettingsProvider $settings,
    ) {}

    public function process(Request $request): Response
    {
        if (strlen($request->getBodyContents() ?? '') > 16384) {
            throw new BadRequest();
        }

        $body = $request->getParsedBody();
        $type = $body->entityType ?? null;
        $id = $body->id ?? null;
        $options = $this->settings->getProcessingSettings();

        if (!is_string($type) || ($type !== 'Account' && !in_array($type, $options->matchEntityTypes, true)) ||
            !is_string($id) || $id === '' || strlen($id) > 100) {
            throw new BadRequest();
        }

        $this->executor->execute($request->getRouteParam('eventId'), function (Entity $call) use ($type, $id): void {
            $person = $this->entityManager->getEntityById($type, $id);
            $relation = $type === 'Account' ? null : ($type === 'Contact' ? 'contacts' : 'leads');

            if (
                $person === null || !$this->acl->checkEntityRead($person) ||
                !$this->acl->checkField('Call', 'parent', 'edit') ||
                ($relation !== null && !$this->acl->checkField('Call', $relation, 'edit')) ||
                !$this->acl->checkField('Call', 'callConnectorCallerNumber', 'read')
            ) {
                throw new Forbidden();
            }

            $raw = $call->get('callConnectorCallerNumber');

            if (!is_string($raw)) {
                throw new Forbidden();
            }

            $normalizer = $this->settings->getPhoneNormalizer();
            $matches = (new CallerMatcher($this->entityManager, $normalizer, [$type]))
                ->match($normalizer->normalize($raw), $id);

            if (!in_array(['entityType' => $type, 'id' => $id], $matches->records, true)) {
                throw new Forbidden();
            }

            if ($type === 'Account' || $call->get('parentType') !== 'Account') {
                $call->setMultiple(['parentType' => $type, 'parentId' => $id]);
            }
            $this->entityManager->saveEntity($call);
            if ($relation !== null) {
                $this->entityManager->getRelation($call, $relation)->relate($person);
            }
        });

        return ResponseComposer::json(['ok' => true]);
    }
}
