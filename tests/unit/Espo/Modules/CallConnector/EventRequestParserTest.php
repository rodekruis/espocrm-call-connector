<?php

declare(strict_types=1);

namespace tests\unit\Espo\Modules\CallConnector;

use Espo\Modules\CallConnector\Tools\Event\EventPayload;
use Espo\Modules\CallConnector\Tools\Event\EventRequestParser;
use InvalidArgumentException;
use LengthException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventRequestParserTest extends TestCase
{
    public function testParsesJsonAndFormWithTheSameEventData(): void
    {
        $parser = new EventRequestParser();
        $json = $parser->parse('application/json; charset=utf-8', '{"event":"answered","externalCallId":"123","agentLoginId":"operator","data":{"queue":"1760"}}');
        $form = $parser->parse('application/x-www-form-urlencoded', 'event=answered&externalCallId=123&agentLoginId=operator&data=%7B%22queue%22%3A%221760%22%7D');

        self::assertSame(EventPayload::fromArray($json)->data, EventPayload::fromArray($form)->data);
        self::assertSame('123', EventPayload::fromArray($form)->externalCallId);
    }

    public function testBodyLimitIsMeasuredInBytes(): void
    {
        $parser = new EventRequestParser();
        self::assertSame(['value' => str_repeat('a', 16378)], $parser->parse(
            'application/x-www-form-urlencoded',
            'value=' . str_repeat('a', 16378),
        ));

        $this->expectException(LengthException::class);
        $parser->parse('application/json', str_repeat('a', 16385));
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidBodies(): iterable
    {
        yield 'malformed JSON' => ['application/json', '{'];
        yield 'JSON list' => ['application/json', '[]'];
        yield 'JSON scalar' => ['application/json', '"value"'];
        yield 'unsupported type' => ['text/plain', '{}'];
    }

    #[DataProvider('invalidBodies')]
    public function testRejectsInvalidBodies(string $type, string $body): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new EventRequestParser())->parse($type, $body);
    }
}
