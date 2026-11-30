<?php

declare(strict_types=1);

namespace tests\unit\Espo\Modules\CallConnector;

use DateTimeImmutable;
use Espo\Modules\CallConnector\Tools\Event\CallState;
use Espo\Modules\CallConnector\Tools\Event\CallTransition;
use Espo\Modules\CallConnector\Tools\Event\EventPayload;
use PHPUnit\Framework\TestCase;

final class CallTransitionTest extends TestCase
{
    public function testAnsweredCallAndTransfer(): void
    {
        $transition = new CallTransition();
        $now = new DateTimeImmutable('2026-11-24T12:00:00Z');
        $first = $transition->apply(null, $this->event('answered', 'operator1'), 'user1', $now);
        $transfer = $transition->apply($first->state, $this->event('answered', 'operator2'), 'user2', $now);
        $ended = $transition->apply($transfer->state, $this->event('ended'), null, $now);

        self::assertTrue($first->created);
        self::assertSame('user2', $transfer->state->assignedUserId);
        self::assertSame($first->state->answeredAt, $transfer->state->answeredAt);
        self::assertContains('agent_transfer', $transfer->warnings);
        self::assertSame('Held', $ended->state->status);
        self::assertFalse($ended->state->missed);
    }

    public function testLateEventsDoNotReopenEndedCall(): void
    {
        $transition = new CallTransition();
        $now = new DateTimeImmutable('2026-11-24T12:00:00Z');
        $answered = $transition->apply(null, $this->event('answered', 'operator1'), 'user1', $now);
        $ended = $transition->apply($answered->state, $this->event('ended'), null, $now);
        $late = $transition->apply($ended->state, $this->event('answered', 'operator1'), 'user1', $now);

        self::assertFalse($ended->created);
        self::assertSame('Held', $ended->state->status);
        self::assertSame($ended->state, $late->state);
        self::assertContains('call_already_ended', $late->warnings);
    }

    public function testUnknownAgentStillMarksCallAsAnswered(): void
    {
        $transition = new CallTransition();
        $now = new DateTimeImmutable('2026-11-24T12:00:00Z');
        $answered = $transition->apply(null, $this->event('answered', 'unknown'), null, $now);
        $ended = $transition->apply($answered->state, $this->event('ended'), null, $now);

        self::assertContains('unknown_agent', $answered->warnings);
        self::assertNull($answered->state->assignedUserId);
        self::assertSame('unknown', $answered->state->agentLoginId);
        self::assertSame('Held', $ended->state->status);
    }

    public function testConfiguredStatusMapping(): void
    {
        $transition = new CallTransition('open', 'finished', 'missed');
        $now = new DateTimeImmutable('2026-11-24T12:00:00Z');
        $answered = $transition->apply(null, $this->event('answered', 'operator1'), 'user1', $now);
        $ended = $transition->apply($answered->state, $this->event('ended'), null, $now);

        self::assertSame('open', $answered->state->status);
        self::assertSame('finished', $ended->state->status);
    }

    public function testLegacyUnansweredCallCanStillBeEnded(): void
    {
        $now = new DateTimeImmutable('2026-11-24T12:00:00Z');
        $legacy = new CallState('Planned', $now);
        $ended = (new CallTransition())->apply($legacy, $this->event('ended'), null, $now);

        self::assertSame('Not Held', $ended->state->status);
        self::assertTrue($ended->state->missed);
    }

    public function testOutOfOrderTimestampsNeverEndBeforeAnswer(): void
    {
        $transition = new CallTransition();
        $now = new DateTimeImmutable('2026-11-24T12:00:00Z');
        $answered = $transition->apply(null, $this->event('answered', 'operator1'), 'user1', $now);
        $ended = $transition->apply(
            $answered->state,
            $this->event('ended', '', '2026-11-24T11:59:00Z'),
            null,
            $now,
        );

        self::assertSame($answered->state->answeredAt, $ended->state->endedAt);
        self::assertContains('event_out_of_order', $ended->warnings);
    }

    public function testImplausibleTimestampUsesServerTime(): void
    {
        $now = new DateTimeImmutable('2026-11-24T12:00:00Z');
        $result = (new CallTransition())->apply(
            null,
            $this->event('answered', 'operator1', '2026-11-24T09:00:00Z'),
            'user1',
            $now,
        );

        self::assertEquals($now, $result->state->startedAt);
        self::assertContains('event_out_of_order', $result->warnings);
    }

    private function event(string $type, string $agent = '', string $occurredAt = ''): EventPayload
    {
        return EventPayload::fromArray([
            'event' => $type,
            'externalCallId' => 'test-call',
            'agentLoginId' => $agent,
            'occurredAt' => $occurredAt,
        ]);
    }
}
