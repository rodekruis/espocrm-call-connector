<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Event;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Utils\Metadata;
use Espo\Modules\CallConnector\Tools\Config\ProcessingSettings;
use Espo\Modules\CallConnector\Tools\Config\SettingsProvider;
use Espo\Modules\CallConnector\Tools\Phone\CallerMatcher;
use Espo\Modules\CallConnector\Tools\Phone\PhoneNormalizer;
use Espo\Modules\CallConnector\Tools\Popup\PopupManager;
use Espo\Modules\CallConnector\Tools\Popup\PopupPublisher;
use Espo\Modules\CallConnector\Tools\Target\CallTargetWriter;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use RuntimeException;
use Throwable;

final class EventProcessor
{
    private CallTransition $transition;

    public function __construct(
        private readonly EntityManager $entityManager,
        private readonly Metadata $metadata,
        private readonly CallTargetWriter $writer,
        private readonly SettingsProvider $settings,
        private readonly PopupManager $popupManager,
        private readonly PopupPublisher $popupPublisher,
    ) {
        $status = $metadata->get(['app', 'callConnector', 'statusMap']);

        if (
            !is_array($status) || !is_string($status['inProgress'] ?? null) ||
            !is_string($status['completed'] ?? null) || !is_string($status['missed'] ?? null)
        ) {
            throw new RuntimeException('Invalid Call Connector status mapping.');
        }

        $this->transition = new CallTransition($status['inProgress'], $status['completed'], $status['missed']);
    }

    public function process(
        EventPayload $event,
        DateTimeImmutable $now,
        ?PhoneNormalizer $normalizer = null,
        ?ProcessingSettings $settings = null,
    ): ProcessingResult
    {
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $transaction = $this->entityManager->getTransactionManager();
        $transaction->start();

        try {
            // Serialize correlation and duplicate detection, including requests using different external IDs.
            $lock = $this->entityManager->getRDBRepository('Integration')
                ->where(['id' => SettingsProvider::INTEGRATION_ID])
                ->forUpdate()
                ->findOne();

            if ($lock === null) {
                throw new RuntimeException('Call Connector integration is not configured.');
            }

            $result = $this->processLocked(
                $event,
                $now,
                $normalizer ?? $this->settings->getPhoneNormalizer(),
                $settings ?? $this->settings->getProcessingSettings(),
            );
            $transaction->commit();
        } catch (Throwable $exception) {
            $transaction->rollback();
            throw $exception;
        }

        $this->popupPublisher->publish($result->popupChanges);

        return $result;
    }

    private function processLocked(
        EventPayload $event,
        DateTimeImmutable $now,
        PhoneNormalizer $normalizer,
        ProcessingSettings $settings,
    ): ProcessingResult {
        $explicitCallExists = $event->espoCallId !== '' &&
            $this->entityManager->getEntityById('Call', $event->espoCallId) !== null;

        if ($event->externalCallId === '' && !$explicitCallExists) {
            throw new InvalidCallId('Invalid field: espoCallId.');
        }

        $duplicate = $this->findDuplicate($event, $now, $explicitCallExists);

        if ($duplicate !== null) {
            $callId = $duplicate->get('callId');

            if (!is_string($callId) || $callId === '') {
                throw new RuntimeException('Duplicate event has no associated Call.');
            }

            if ($event->event === 'ended' && $this->entityManager->getEntityById('Call', $callId) === null) {
                throw new InvalidCallId('No Call found for ended event.');
            }

            return new ProcessingResult(
                $duplicate->getId(),
                $callId,
                (int) $duplicate->get('matchCount'),
                true,
                $this->warningsFromEvent($duplicate),
            );
        }

        $number = $normalizer->normalize($event->callerNumber);
        $userId = (new AgentResolver($this->entityManager, $settings->matchUserName))
            ->resolve($event->agentLoginId, $event->agentExtension);
        $correlation = (new CallCorrelator($this->entityManager, $this->metadata, $settings->correlationWindowMinutes))
            ->find($event, $number, $userId, $now);
        $call = $correlation->call;

        if ($event->event === 'ended' && $call === null) {
            throw new InvalidCallId('No Call found for ended event.');
        }

        $transition = $this->transition->apply($call !== null ? $this->readState($call) : null, $event, $userId, $now);
        $warnings = $transition->warnings;

        if ($correlation->ambiguous) {
            $warnings[] = 'ambiguous_correlation';
        }

        if ($call !== null && $number->withheld) {
            $storedNumber = $call->get('callConnectorCallerNumber');

            if (is_string($storedNumber) && $storedNumber !== '') {
                $number = $normalizer->normalize($storedNumber);
            }
        }

        $matches = (new CallerMatcher($this->entityManager, $normalizer, $settings->matchEntityTypes))->match($number);

        if ($call === null) {
            $name = str_replace('{number}', $number->withheld ? 'Withheld' : $number->display, $settings->callNameTemplate);
            $call = $this->writer->create($event, $number, $matches, $transition->state, $name, $settings->teamIds);
        } else {
            $this->writer->apply($call, $transition->state);
        }

        if (
            $event->event === 'answered' && $userId !== null &&
            $transition->state->assignedUserId === $userId &&
            !in_array('call_already_ended', $transition->warnings, true)
        ) {
            $this->writer->acceptUser($call, $userId);
        }

        $record = $this->entityManager->getNewEntity('CallConnectorEvent');
        $record->setMultiple([
            'name' => $event->event . ' ' . ($event->externalCallId ?: $call->getId()),
            'eventType' => $event->event,
            'source' => $event->source,
            'externalCallId' => $event->externalCallId,
            'callerNumberRaw' => $event->callerNumber,
            'callerNumberNormalized' => $number->e164Digits,
            'callerWithheld' => $number->withheld,
            'dialedNumber' => $event->dialedNumber,
            'agentLoginId' => $event->agentLoginId,
            'agentExtension' => $event->agentExtension,
            'userId' => $userId,
            'callId' => $call->getId(),
            'matchCount' => $matches->count,
            'occurredAt' => ($event->occurredAt ?? $now)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'simulated' => $event->simulated,
            'processingStatus' => $warnings === [] ? 'processed' : 'warning',
            'processingMessage' => implode(',', array_unique($warnings)),
            'payload' => json_encode($event->sanitizedPayload, JSON_THROW_ON_ERROR),
        ]);
        $this->entityManager->saveEntity($record);

        $warnings = array_values(array_unique($warnings));
        $popupChanges = $this->popupManager->apply($record, $warnings);

        return new ProcessingResult($record->getId(), $call->getId(), $matches->count, false, $warnings, $popupChanges);
    }

    private function findDuplicate(EventPayload $event, DateTimeImmutable $now, bool $explicitCallExists): ?Entity
    {
        $conditions = ['eventType' => $event->event, 'agentLoginId' => $event->agentLoginId];

        if ($event->externalCallId !== '') {
            $conditions['externalCallId'] = $event->externalCallId;
        }

        if ($event->externalCallId === '' || $explicitCallExists) {
            $conditions['callId'] = $event->espoCallId;
        }

        if ($event->occurredAt !== null) {
            $at = $event->occurredAt->setTimezone(new DateTimeZone('UTC'));
            $conditions['occurredAt>='] = $at->modify('-2 seconds')->format('Y-m-d H:i:s');
            $conditions['occurredAt<='] = $at->modify('+2 seconds')->format('Y-m-d H:i:s');
        } else {
            $conditions['createdAt>='] = $now->modify('-10 minutes')->format('Y-m-d H:i:s');
        }

        return $this->entityManager->getRDBRepository('CallConnectorEvent')
            ->where($conditions)
            ->order('createdAt', 'DESC')
            ->findOne();
    }

    private function readState(Entity $call): CallState
    {
        $start = $call->get('dateStart');

        if (!is_string($start) || $start === '') {
            throw new RuntimeException('Correlated Call has no start time.');
        }

        $answeredField = $this->metadata->get(['app', 'callConnector', 'fieldMap', 'answeredAt']);
        $missedField = $this->metadata->get(['app', 'callConnector', 'fieldMap', 'missed']);

        if (!is_string($answeredField) || !is_string($missedField)) {
            throw new RuntimeException('Invalid Call Connector field mapping.');
        }

        $answered = $call->get($answeredField);
        $ended = $call->get('dateEnd');
        $assigned = $call->get('assignedUserId');
        $agent = $call->get('callConnectorAgentLoginId');
        $status = (string) $call->get('status');
        $inProgress = $this->metadata->get(['app', 'callConnector', 'statusMap', 'inProgress']);

        return new CallState(
            status: $status,
            startedAt: new DateTimeImmutable($start, new DateTimeZone('UTC')),
            answeredAt: is_string($answered) && $answered !== '' ? new DateTimeImmutable($answered, new DateTimeZone('UTC')) : null,
            endedAt: $status !== $inProgress && is_string($ended) && $ended !== '' ?
                new DateTimeImmutable($ended, new DateTimeZone('UTC')) : null,
            assignedUserId: is_string($assigned) && $assigned !== '' ? $assigned : null,
            agentLoginId: is_string($agent) ? $agent : '',
            missed: (bool) $call->get($missedField),
        );
    }

    /** @return list<string> */
    private function warningsFromEvent(Entity $event): array
    {
        $message = $event->get('processingMessage');

        return is_string($message) && $message !== '' ? explode(',', $message) : [];
    }
}
