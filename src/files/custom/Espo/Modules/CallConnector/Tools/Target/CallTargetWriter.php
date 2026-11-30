<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Target;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Utils\Metadata;
use Espo\Modules\CallConnector\Tools\Event\CallState;
use Espo\Modules\CallConnector\Tools\Event\EventPayload;
use Espo\Modules\CallConnector\Tools\Phone\MatchResult;
use Espo\Modules\CallConnector\Tools\Phone\NormalizedNumber;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use RuntimeException;

final class CallTargetWriter
{
    /** @var array<string, string> */
    private array $fieldMap;

    public function __construct(
        private readonly EntityManager $entityManager,
        Metadata $metadata,
    ) {
        $type = $metadata->get(['app', 'callConnector', 'targetEntityType']);
        $map = $metadata->get(['app', 'callConnector', 'fieldMap']);

        if ($type !== 'Call' || !is_array($map)) {
            throw new RuntimeException('Invalid Call Connector target configuration.');
        }

        foreach (['externalId', 'callerNumber', 'callerNormalized', 'answeredAt', 'missed'] as $key) {
            if (!isset($map[$key]) || !is_string($map[$key]) || $map[$key] === '') {
                throw new RuntimeException('Invalid Call Connector field mapping: ' . $key);
            }
        }

        $this->fieldMap = $map;
    }

    /**
     * The caller owns the transaction covering this Call and its event.
     *
     * @param list<string> $teamIds
     */
    public function create(
        EventPayload $event,
        NormalizedNumber $number,
        MatchResult $matches,
        CallState $state,
        string $name,
        array $teamIds = [],
    ): Entity {
        $call = $this->entityManager->getNewEntity('Call');
        $call->setMultiple([
            'name' => ($event->simulated ? '[SIM] ' : '') . $name,
            'direction' => 'Inbound',
            $this->fieldMap['externalId'] => $event->externalCallId,
            $this->fieldMap['callerNumber'] => $event->callerNumber,
            $this->fieldMap['callerNormalized'] => $number->e164Digits,
            'callConnectorWithheld' => $number->withheld,
            'callConnectorSimulated' => $event->simulated,
            'callConnectorManaged' => true,
        ]);

        $match = $matches->count === 1 ? ($matches->records[0] ?? null) : null;

        if ($match !== null && in_array($match['entityType'], ['Contact', 'Lead'], true)) {
            $person = $this->entityManager->getEntityById($match['entityType'], $match['id']);

            if ($person !== null) {
                $call->setMultiple(['parentType' => $match['entityType'], 'parentId' => $match['id']]);
            }
        }

        $this->apply($call, $state);

        if (isset($person)) {
            $relation = $match['entityType'] === 'Contact' ? 'contacts' : 'leads';
            $this->entityManager->getRelation($call, $relation)->relate($person);
        }

        foreach (array_unique($teamIds) as $teamId) {
            $this->entityManager->getRelation($call, 'teams')->relateById($teamId);
        }

        return $call;
    }

    public function apply(Entity $call, CallState $state): void
    {
        if ($call->getEntityType() !== 'Call') {
            throw new RuntimeException('Invalid Call Connector target entity.');
        }

        $call->setMultiple([
            'status' => $state->status,
            'dateStart' => $this->formatDate($state->startedAt),
            'dateEnd' => $state->endedAt !== null ? $this->formatDate($state->endedAt) : null,
            $this->fieldMap['answeredAt'] => $state->answeredAt !== null ?
                $this->formatDate($state->answeredAt) : null,
            $this->fieldMap['missed'] => $state->missed,
            'assignedUserId' => $state->assignedUserId,
            'callConnectorAgentLoginId' => $state->agentLoginId,
        ]);
        $this->entityManager->saveEntity($call);

        if ($state->assignedUserId !== null) {
            $this->entityManager->getRelation($call, 'users')->relateById($state->assignedUserId);
        }
    }

    public function acceptUser(Entity $call, string $userId): void
    {
        $this->entityManager->getRelation($call, 'users')
            ->updateColumnsById($userId, ['status' => 'Accepted']);
    }

    private function formatDate(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
