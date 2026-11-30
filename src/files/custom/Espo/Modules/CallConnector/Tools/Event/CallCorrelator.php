<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Event;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Utils\Metadata;
use Espo\Modules\CallConnector\Tools\Phone\NormalizedNumber;
use Espo\ORM\EntityManager;
use InvalidArgumentException;
use RuntimeException;

final class CallCorrelator
{
    private string $normalizedField;
    private string $answeredField;
    private string $inProgressStatus;

    public function __construct(
        private readonly EntityManager $entityManager,
        Metadata $metadata,
        private readonly int $windowMinutes = 5,
    ) {
        $type = $metadata->get(['app', 'callConnector', 'targetEntityType']);
        $normalized = $metadata->get(['app', 'callConnector', 'fieldMap', 'callerNormalized']);
        $answered = $metadata->get(['app', 'callConnector', 'fieldMap', 'answeredAt']);
        $status = $metadata->get(['app', 'callConnector', 'statusMap', 'inProgress']);

        if (
            $type !== 'Call' || !is_string($normalized) || $normalized === '' ||
            !is_string($answered) || $answered === '' || !is_string($status) || $status === ''
        ) {
            throw new RuntimeException('Invalid Call Connector correlation configuration.');
        }

        if ($windowMinutes < 1) {
            throw new InvalidArgumentException('Invalid correlation window.');
        }

        $this->normalizedField = $normalized;
        $this->answeredField = $answered;
        $this->inProgressStatus = $status;
    }

    public function find(
        EventPayload $event,
        NormalizedNumber $number,
        ?string $userId,
        DateTimeImmutable $now,
    ): CorrelationResult {
        if ($event->espoCallId !== '') {
            $call = $this->entityManager->getEntityById('Call', $event->espoCallId);

            if ($call !== null) {
                return new CorrelationResult($call);
            }
        }

        if ($event->externalCallId !== '') {
            $events = $this->entityManager->getRDBRepository('CallConnectorEvent')
                ->where(['externalCallId' => $event->externalCallId])
                ->order('createdAt', 'DESC')
                ->find();

            foreach ($events as $previous) {
                $id = $previous->get('callId');

                if (!is_string($id) || $id === '') {
                    continue;
                }

                $call = $this->entityManager->getEntityById('Call', $id);

                if ($call !== null) {
                    return new CorrelationResult($call);
                }
            }
        }

        if ($event->event === 'incoming' || $number->withheld) {
            return new CorrelationResult(null);
        }

        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $earliest = $now->modify('-' . $this->windowMinutes . ' minutes');
        $candidates = $this->entityManager->getRDBRepository('Call')
            ->where([
                $this->normalizedField => $number->e164Digits,
                'status' => $this->inProgressStatus,
                'createdAt>=' => $earliest->format('Y-m-d H:i:s'),
                'createdAt<=' => $now->format('Y-m-d H:i:s'),
            ])
            ->order('createdAt', 'DESC')
            ->find();
        $matches = [];

        foreach ($candidates as $candidate) {
            $answeredBy = $candidate->get('assignedUserId');

            if (
                $candidate->get($this->answeredField) !== null &&
                is_string($answeredBy) && $answeredBy !== '' && $answeredBy !== $userId
            ) {
                continue;
            }

            $matches[] = $candidate;

            if (count($matches) === 2) {
                break;
            }
        }

        return new CorrelationResult($matches[0] ?? null, count($matches) > 1);
    }
}
