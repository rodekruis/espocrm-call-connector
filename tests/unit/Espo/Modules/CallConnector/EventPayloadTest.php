<?php

declare(strict_types=1);

namespace tests\unit\Espo\Modules\CallConnector;

use Espo\Modules\CallConnector\Tools\Event\EventPayload;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventPayloadTest extends TestCase
{
    public function testCleansValuesAndOmitsTheAccessKey(): void
    {
        $payload = EventPayload::fromArray([
            'event' => 'answered',
            'externalCallId' => ' call-123 ',
            'agentLoginId' => 'operator1',
            'callerNumber' => '${callerNumber}',
            'dialedNumber' => 'null',
            'accessKey' => 'secret',
            'simulated' => 'true',
            'data' => ['variable' => '${missing}'],
        ]);

        self::assertSame('call-123', $payload->externalCallId);
        self::assertSame('', $payload->callerNumber);
        self::assertSame('', $payload->dialedNumber);
        self::assertSame(['variable' => ''], $payload->data);
        self::assertTrue($payload->simulated);
        self::assertArrayNotHasKey('accessKey', $payload->sanitizedPayload);
    }

    public function testAcceptsFormEncodedDataAndAnEspoId(): void
    {
        $payload = EventPayload::fromArray([
            'event' => 'ended',
            'espoCallId' => 'abc123',
            'occurredAt' => '2026-11-24T20:00:00+01:00',
            'data' => '{"queue":"1760"}',
        ]);

        self::assertSame(['queue' => '1760'], $payload->data);
        self::assertSame('2026-11-24T20:00:00+01:00', $payload->occurredAt?->format('c'));
        self::assertFalse($payload->simulated);
    }

    /** @return iterable<string, array<array<string, mixed>>> */
    public static function invalidCases(): iterable
    {
        yield 'unknown event' => [['event' => 'transferred', 'externalCallId' => 'x']];
        yield 'incoming removed' => [['event' => 'incoming', 'externalCallId' => 'x']];
        yield 'ringing removed' => [['event' => 'ringing', 'externalCallId' => 'x', 'agentLoginId' => 'operator']];
        yield 'missing id' => [['event' => 'ended']];
        yield 'unresolved id' => [['event' => 'ended', 'externalCallId' => '${dialogId}']];
        yield 'missing agent' => [['event' => 'answered', 'externalCallId' => 'x']];
        yield 'invalid agent type' => [['event' => 'answered', 'externalCallId' => 'x', 'agentLoginId' => []]];
        yield 'long caller' => [['event' => 'ended', 'externalCallId' => 'x', 'callerNumber' => str_repeat('1', 51)]];
        yield 'bad boolean' => [['event' => 'ended', 'externalCallId' => 'x', 'simulated' => 'maybe']];
        yield 'invalid date' => [['event' => 'ended', 'externalCallId' => 'x', 'occurredAt' => '2026-02-30T12:00:00Z']];
        yield 'missing time zone' => [['event' => 'ended', 'externalCallId' => 'x', 'occurredAt' => '2026-01-01T12:00:00']];
        yield 'nested data' => [['event' => 'ended', 'externalCallId' => 'x', 'data' => ['key' => ['nested']]]];
        yield 'nested access key' => [['event' => 'ended', 'externalCallId' => 'x', 'data' => ['accessKey' => 'secret']]];
        yield 'long data' => [['event' => 'ended', 'externalCallId' => 'x', 'data' => ['key' => str_repeat('x', 256)]]];
        yield 'too many data keys' => [['event' => 'ended', 'externalCallId' => 'x', 'data' => array_fill_keys(range('a', 'u'), 'x')]];
    }

    #[DataProvider('invalidCases')]
    public function testRejectsInvalidInput(array $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        EventPayload::fromArray($input);
    }
}
