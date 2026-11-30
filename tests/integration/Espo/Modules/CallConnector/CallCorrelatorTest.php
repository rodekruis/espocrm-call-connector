<?php

declare(strict_types=1);

namespace tests\integration\Espo\Modules\CallConnector;

use DateTimeImmutable;
use Espo\Core\Application;
use Espo\Core\Utils\Metadata;
use Espo\Modules\CallConnector\Tools\Event\CallCorrelator;
use Espo\Modules\CallConnector\Tools\Event\EventPayload;
use Espo\Modules\CallConnector\Tools\Phone\PhoneNormalizer;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

final class CallCorrelatorTest extends TestCase
{
    private EntityManager $entityManager;
    private CallCorrelator $correlator;
    private string $number;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $app = $GLOBALS['callConnectorTestApplication'];
        assert($app instanceof Application);
        $container = $app->getContainer();
        $this->entityManager = $container->getByClass(EntityManager::class);
        $this->correlator = new CallCorrelator($this->entityManager, $container->getByClass(Metadata::class));
        $this->entityManager->getTransactionManager()->start();
        $this->number = '7' . random_int(10000000, 99999999);
        $this->now = new DateTimeImmutable('+1 second');
    }

    protected function tearDown(): void
    {
        $this->entityManager->getTransactionManager()->rollback();
    }

    public function testExplicitCallIdTakesPriorityOverExternalId(): void
    {
        $first = $this->createCall();
        $second = $this->createCall();
        $previous = $this->entityManager->getNewEntity('CallConnectorEvent');
        $previous->set([
            'name' => 'previous',
            'externalCallId' => 'external-id',
            'callId' => $first->getId(),
        ]);
        $this->entityManager->saveEntity($previous);
        $event = EventPayload::fromArray([
            'event' => 'ended',
            'externalCallId' => 'external-id',
            'espoCallId' => $second->getId(),
        ]);
        $number = (new PhoneNormalizer())->normalize($this->number);

        self::assertSame($second->getId(), $this->correlator->find($event, $number, null, $this->now)->call?->getId());
        $event = EventPayload::fromArray(['event' => 'ended', 'externalCallId' => 'external-id']);
        self::assertSame($first->getId(), $this->correlator->find($event, $number, null, $this->now)->call?->getId());
    }

    public function testFallbackFindsRecentCallsAndReportsAmbiguity(): void
    {
        $older = $this->createCall();
        $newer = $this->createCall();
        $older->set('createdAt', $this->now->modify('-2 seconds')->format('Y-m-d H:i:s'));
        $newer->set('createdAt', $this->now->modify('-1 second')->format('Y-m-d H:i:s'));
        $this->entityManager->saveEntity($older);
        $this->entityManager->saveEntity($newer);
        $event = EventPayload::fromArray([
            'event' => 'ringing',
            'externalCallId' => 'new-dialog',
            'agentLoginId' => 'operator',
        ]);
        $result = $this->correlator->find($event, (new PhoneNormalizer())->normalize($this->number), null, $this->now);

        self::assertSame($newer->getId(), $result->call?->getId());
        self::assertTrue($result->ambiguous);
    }

    public function testIncomingWithheldAndDifferentAnsweredAgentDoNotFallback(): void
    {
        $call = $this->createCall();
        $call->set([
            'callConnectorAnsweredAt' => '2026-01-01 10:00:00',
            'assignedUserId' => 'another-user',
        ]);
        $this->entityManager->saveEntity($call);
        $normalizer = new PhoneNormalizer();
        $incoming = EventPayload::fromArray(['event' => 'incoming', 'externalCallId' => 'new-id']);
        $answered = EventPayload::fromArray([
            'event' => 'answered',
            'externalCallId' => 'new-id',
            'agentLoginId' => 'operator',
        ]);

        self::assertNull($this->correlator->find($incoming, $normalizer->normalize($this->number), null, $this->now)->call);
        self::assertNull($this->correlator->find($answered, $normalizer->normalize('anonymous'), null, $this->now)->call);
        self::assertNull($this->correlator->find($answered, $normalizer->normalize($this->number), 'operator-id', $this->now)->call);
        self::assertSame(
            $call->getId(),
            $this->correlator->find($answered, $normalizer->normalize($this->number), 'another-user', $this->now)->call?->getId(),
        );
    }

    private function createCall(): Entity
    {
        $call = $this->entityManager->getNewEntity('Call');
        $call->set([
            'name' => 'Synthetic call',
            'status' => 'Planned',
            'dateStart' => $this->now->format('Y-m-d H:i:s'),
            'callConnectorCallerNormalized' => '961' . $this->number,
        ]);
        $this->entityManager->saveEntity($call);

        return $call;
    }
}
