<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Event;

use DateTimeImmutable;
use DateTimeZone;

final class CallTransition
{
    public function __construct(
        private readonly string $inProgress = 'Planned',
        private readonly string $completed = 'Held',
        private readonly string $missed = 'Not Held',
    ) {}

    public function apply(
        ?CallState $previous,
        EventPayload $event,
        ?string $userId,
        DateTimeImmutable $now,
    ): TransitionResult {
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $occurredAt = $event->occurredAt?->setTimezone(new DateTimeZone('UTC')) ?? $now;
        $warnings = [];

        if (abs($occurredAt->getTimestamp() - $now->getTimestamp()) > 3600) {
            $occurredAt = $now;
            $warnings[] = 'event_out_of_order';
        }

        $created = $previous === null;
        $state = $previous ?? new CallState($this->inProgress, $occurredAt);

        if ($state->status !== $this->inProgress || $state->endedAt !== null) {
            $warnings[] = 'call_already_ended';

            return new TransitionResult($state, $created, array_values(array_unique($warnings)));
        }

        if (
            $event->event === 'incoming' && !$created &&
            ($state->answeredAt !== null || $occurredAt < $state->startedAt)
        ) {
            $warnings[] = 'event_out_of_order';

            return new TransitionResult($state, false, array_values(array_unique($warnings)));
        }

        if ($event->event === 'ringing') {
            if ($userId === null) {
                $warnings[] = 'unknown_agent';
            }

            if ($state->answeredAt !== null) {
                $warnings[] = 'event_out_of_order';
            }
        }

        if ($event->event === 'answered') {
            if ($userId === null) {
                $warnings[] = 'unknown_agent';
            }

            if ($occurredAt < $state->startedAt) {
                $occurredAt = $state->startedAt;
                $warnings[] = 'event_out_of_order';
            }

            if ($userId !== null && $state->assignedUserId !== null && $state->assignedUserId !== $userId) {
                $warnings[] = 'agent_transfer';
            }

            $state = new CallState(
                status: $state->status,
                startedAt: $state->startedAt,
                answeredAt: $state->answeredAt ?? $occurredAt,
                endedAt: null,
                assignedUserId: $userId ?? $state->assignedUserId,
                agentLoginId: $userId !== null || $state->answeredAt === null ?
                    $event->agentLoginId : $state->agentLoginId,
            );
        }

        if ($event->event === 'ended') {
            $earliestEnd = $state->answeredAt ?? $state->startedAt;

            if ($occurredAt < $earliestEnd) {
                $occurredAt = $earliestEnd;
                $warnings[] = 'event_out_of_order';
            }

            $missed = $state->answeredAt === null;
            $state = new CallState(
                status: $missed ? $this->missed : $this->completed,
                startedAt: $state->startedAt,
                answeredAt: $state->answeredAt,
                endedAt: $occurredAt,
                assignedUserId: $state->assignedUserId,
                agentLoginId: $state->agentLoginId,
                missed: $missed,
            );
        }

        return new TransitionResult($state, $created, array_values(array_unique($warnings)));
    }
}
