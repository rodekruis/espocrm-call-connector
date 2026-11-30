<?php

declare(strict_types=1);

namespace tests\integration\Espo\Modules\CallConnector;

use DateTimeImmutable;
use Espo\Core\Application;
use Espo\Core\Utils\Metadata;
use Espo\Modules\CallConnector\Tools\Event\CallState;
use Espo\Modules\CallConnector\Tools\Event\EventPayload;
use Espo\Modules\CallConnector\Tools\Phone\MatchResult;
use Espo\Modules\CallConnector\Tools\Phone\PhoneNormalizer;
use Espo\Modules\CallConnector\Tools\Target\CallTargetWriter;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

final class CallTargetWriterTest extends TestCase
{
    private EntityManager $entityManager;
    private CallTargetWriter $writer;

    protected function setUp(): void
    {
        $app = $GLOBALS['callConnectorTestApplication'];
        assert($app instanceof Application);
        $container = $app->getContainer();
        $this->entityManager = $container->getByClass(EntityManager::class);
        $this->writer = new CallTargetWriter($this->entityManager, $container->getByClass(Metadata::class));
        $this->entityManager->getTransactionManager()->start();
    }

    protected function tearDown(): void
    {
        $this->entityManager->getTransactionManager()->rollback();
    }

    public function testCreatesLinkedSimulatedCallAndPersistsAnswerAndEnd(): void
    {
        $contact = $this->entityManager->getNewEntity('Contact');
        $contact->set('lastName', 'Synthetic caller');
        $this->entityManager->saveEntity($contact);

        $user = $this->entityManager->getNewEntity('User');
        $user->set([
            'userName' => 'writer-test-' . bin2hex(random_bytes(6)),
            'type' => 'regular',
            'isActive' => true,
        ]);
        $this->entityManager->saveEntity($user);
        $team = $this->entityManager->getNewEntity('Team');
        $team->set('name', 'Synthetic team');
        $this->entityManager->saveEntity($team);

        $event = EventPayload::fromArray([
            'event' => 'answered',
            'externalCallId' => 'writer-call',
            'agentLoginId' => 'operator',
            'callerNumber' => '03123456',
            'simulated' => true,
        ]);
        $start = new DateTimeImmutable('2026-01-01T11:00:00+01:00');
        $call = $this->writer->create(
            $event,
            (new PhoneNormalizer())->normalize($event->callerNumber),
            new MatchResult(1, [['entityType' => 'Contact', 'id' => $contact->getId()]]),
            new CallState('Planned', $start),
            '1760 - +961 3123456',
            [$team->getId(), $team->getId()],
        );

        $saved = $this->entityManager->getEntityById('Call', $call->getId());
        self::assertNotNull($saved);
        self::assertSame('[SIM] 1760 - +961 3123456', $saved->get('name'));
        self::assertSame('2026-01-01 10:00:00', $saved->get('dateStart'));
        self::assertSame($contact->getId(), $saved->get('parentId'));
        self::assertSame('Contact', $saved->get('parentType'));
        self::assertTrue($this->entityManager->getRelation($call, 'contacts')->isRelated($contact));
        self::assertTrue($this->entityManager->getRelation($call, 'teams')->isRelated($team));

        $answer = new DateTimeImmutable('2026-01-01T10:01:00Z');
        $end = new DateTimeImmutable('2026-01-01T10:05:00Z');
        $this->writer->apply($call, new CallState('Held', $start, $answer, $end, $user->getId(), 'operator'));
        $saved = $this->entityManager->getEntityById('Call', $call->getId());

        self::assertNotNull($saved);
        self::assertSame('Held', $saved->get('status'));
        self::assertSame('2026-01-01 10:01:00', $saved->get('callConnectorAnsweredAt'));
        self::assertSame('2026-01-01 10:05:00', $saved->get('dateEnd'));
        self::assertSame($user->getId(), $saved->get('assignedUserId'));
        self::assertTrue($this->entityManager->getRelation($call, 'users')->isRelated($user));
    }

    public function testAmbiguousMatchesRemainUnlinkedAndMissedCallIsClosed(): void
    {
        $event = EventPayload::fromArray(['event' => 'ended', 'externalCallId' => 'missed-call']);
        $time = new DateTimeImmutable('2026-01-01T10:00:00Z');
        $call = $this->writer->create(
            $event,
            (new PhoneNormalizer())->normalize('anonymous'),
            new MatchResult(2, [
                ['entityType' => 'Contact', 'id' => 'first'],
                ['entityType' => 'Contact', 'id' => 'second'],
            ]),
            new CallState('Not Held', $time, endedAt: $time, missed: true),
            '1760 - Withheld',
        );
        $saved = $this->entityManager->getEntityById('Call', $call->getId());

        self::assertNotNull($saved);
        self::assertNull($saved->get('parentId'));
        self::assertSame('Not Held', $saved->get('status'));
        self::assertTrue($saved->get('callConnectorMissed'));
        self::assertTrue($saved->get('callConnectorWithheld'));
    }
}
