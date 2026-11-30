<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Api;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Acl;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Entities\User;
use Espo\Core\Utils\Metadata;
use Espo\Modules\CallConnector\Tools\Config\SettingsProvider;
use Espo\Modules\CallConnector\Tools\Phone\CallerMatcher;
use Espo\Modules\CallConnector\Tools\Popup\PopupAccess;
use Espo\ORM\EntityManager;

final class GetPopup implements Action
{
    public function __construct(
        private readonly PopupAccess $access,
        private readonly EntityManager $entityManager,
        private readonly User $user,
        private readonly Acl $acl,
        private readonly SettingsProvider $settings,
        private readonly Metadata $metadata,
    ) {}

    public function process(Request $request): Response
    {
        $event = $this->access->getOwnedEvent($request->getRouteParam('eventId'));
        $call = $this->access->getReadableCall($event);
        $preferences = $this->entityManager->getEntityById('Preferences', $this->user->getId());
        $type = $event->get('eventType');
        $visible = $preferences?->get('callConnectorPopupEnabled') !== false &&
            ($type !== 'ringing' || $preferences?->get('callConnectorPopupOnRinging') === true);
        $matches = [];
        $accountIds = [];
        $matchCount = 0;
        $callsLast24h = 0;
        $openCalls = [];
        $number = $call->get('callConnectorCallerNumber');
        $matchingAvailable = is_string($number) &&
            $this->acl->checkField('Call', 'callConnectorCallerNumber', 'read') &&
            $this->acl->checkField('Call', 'callConnectorCallerNormalized', 'read');
        $canEdit = $this->acl->checkEntityEdit($call);
        $canSeeRecent = $this->acl->checkField('Call', 'dateStart', 'read');
        $canSeeStatus = $this->acl->checkField('Call', 'status', 'read');
        $options = $this->settings->getProcessingSettings();

        if ($matchingAvailable) {
            $normalizer = $this->settings->getPhoneNormalizer();
            $normalized = $normalizer->normalize($number);
            $result = (new CallerMatcher($this->entityManager, $normalizer, $options->matchEntityTypes))->match($normalized);
            $matchCount = $result->count;

            foreach ($result->records as $record) {
                $person = $this->entityManager->getEntityById($record['entityType'], $record['id']);

                if ($person !== null && $this->acl->checkEntityRead($person)) {
                    $matches[] = $record;

                    if ($record['entityType'] === 'Contact' && $this->acl->checkField('Contact', 'account', 'read')) {
                        $accountId = $person->get('accountId');
                        if (is_string($accountId) && $accountId !== '') {
                            $accountIds[$accountId] = true;
                        }
                    }
                }
            }

            if ($this->acl->checkField('Call', 'parent', 'read') && $call->get('parentType') === 'Account') {
                $accountId = $call->get('parentId');
                if (is_string($accountId) && $accountId !== '') {
                    $accountIds[$accountId] = true;
                }
            }

            if (!$normalized->withheld) {
                $since = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
                    ->modify('-24 hours')->format('Y-m-d H:i:s');
                $statuses = $this->metadata->get(['app', 'callConnector', 'openRequestFilter', 'status']);

                if (!is_array($statuses)) {
                    throw new \RuntimeException('Invalid Call Connector open request configuration.');
                }

                $calls = $this->entityManager->getRDBRepository('Call')
                    ->where(['callConnectorCallerNormalized' => $normalized->e164Digits])
                    ->order('dateStart', 'DESC')->find();

                foreach ($calls as $candidate) {
                    if (!$this->acl->checkEntityRead($candidate)) {
                        continue;
                    }

                    $dateStart = $candidate->get('dateStart');

                    if ($canSeeRecent && is_string($dateStart) && $dateStart >= $since) {
                        $callsLast24h++;
                    }

                    if (
                        $candidate->getId() !== $call->getId() &&
                        $canSeeStatus &&
                        in_array($candidate->get('status'), $statuses, true) &&
                        count($openCalls) < 10
                    ) {
                        $openCalls[] = $candidate->getId();
                    }
                }
            }
        }

        $accounts = [];
        foreach (array_keys($accountIds) as $accountId) {
            $account = $this->entityManager->getEntityById('Account', $accountId);
            if ($account !== null && $this->acl->checkEntityRead($account)) {
                $accounts[] = $accountId;
            }
        }

        return ResponseComposer::json([
            'eventId' => $event->getId(),
            'callId' => $call->getId(),
            'eventType' => $type,
            'state' => $event->get('popupState'),
            'visible' => $visible,
            'matchingAvailable' => $matchingAvailable,
            'matchCount' => $matchCount,
            'matches' => $matches,
            'accounts' => $accounts,
            'callsLast24h' => $callsLast24h,
            'canSeeRecent' => $canSeeRecent,
            'openCalls' => $openCalls,
            'canEdit' => $canEdit,
            'canSaveNote' => $canEdit && $this->acl->checkField('Call', 'description', 'read') &&
                $this->acl->checkField('Call', 'description', 'edit'),
            'canDiscard' => $canEdit && $this->acl->checkField('Call', 'callConnectorDiscarded', 'edit'),
            'canRelate' => $canEdit && $this->acl->checkField('Call', 'callConnectorRelatedCall', 'edit'),
            'canLinkContact' => $canEdit && $this->acl->checkField('Call', 'parent', 'edit') &&
                $this->acl->checkField('Call', 'contacts', 'edit'),
            'canLinkLead' => $canEdit && $this->acl->checkField('Call', 'parent', 'edit') &&
                $this->acl->checkField('Call', 'leads', 'edit'),
            'canCreateContact' => $matchingAvailable && $canEdit &&
                in_array('Contact', $options->matchEntityTypes, true) &&
                $this->acl->checkScope('Contact', 'create') &&
                $this->acl->checkField('Call', 'parent', 'edit') &&
                $this->acl->checkField('Call', 'contacts', 'edit'),
            'canCreateAccount' => $matchingAvailable && $canEdit &&
                $this->acl->checkScope('Account', 'create') &&
                $this->acl->checkField('Call', 'parent', 'edit'),
            'autoOpen' => $preferences?->get('callConnectorAutoOpen') === true,
            'sound' => $preferences?->get('callConnectorSound') === true,
        ]);
    }
}
