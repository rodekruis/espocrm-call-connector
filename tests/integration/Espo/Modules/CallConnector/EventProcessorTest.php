<?php

declare(strict_types=1);

namespace tests\integration\Espo\Modules\CallConnector;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Application;
use Espo\Core\InjectableFactory;
use Espo\Core\Utils\Metadata;
use Espo\Modules\CallConnector\Tools\Config\Setup;
use Espo\Modules\CallConnector\Tools\Config\SettingsProvider;
use Espo\Modules\CallConnector\Tools\Event\EventPayload;
use Espo\Modules\CallConnector\Tools\Event\EventProcessor;
use Espo\Modules\CallConnector\Tools\Event\InvalidCallId;
use Espo\Modules\CallConnector\Tools\Popup\PopupManager;
use Espo\Modules\CallConnector\Tools\Popup\PopupPublisher;
use Espo\Modules\CallConnector\Tools\Target\CallTargetWriter;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

final class EventProcessorTest extends TestCase
{
    private EntityManager $entityManager;
    private EventProcessor $processor;
    private DateTimeImmutable $now;
    private string $externalId;
    private string $agent;
    private string $userId;

    protected function setUp(): void
    {
        $app = $GLOBALS['callConnectorTestApplication'];
        assert($app instanceof Application);
        $container = $app->getContainer();
        $this->entityManager = $container->getByClass(EntityManager::class);
        $metadata = $container->getByClass(Metadata::class);
        $this->processor = new EventProcessor(
            $this->entityManager,
            $metadata,
            new CallTargetWriter($this->entityManager, $metadata),
            $container->getByClass(InjectableFactory::class)->create(SettingsProvider::class),
            new PopupManager($this->entityManager),
            $container->getByClass(InjectableFactory::class)->create(PopupPublisher::class),
        );
        $this->entityManager->getTransactionManager()->start();
        $container->getByClass(InjectableFactory::class)->create(Setup::class)->ensure();
        $suffix = bin2hex(random_bytes(6));
        $this->externalId = 'processor-' . $suffix;
        $this->agent = 'agent-' . $suffix;
        $this->now = new DateTimeImmutable('now');
        $user = $this->entityManager->getNewEntity('User');
        $user->setMultiple([
            'userName' => 'processor-' . $suffix,
            'type' => 'regular',
            'isActive' => true,
            'callConnectorAgentLoginId' => $this->agent,
        ]);
        $this->entityManager->saveEntity($user);
        $this->userId = $user->getId();
    }

    protected function tearDown(): void
    {
        $this->entityManager->getTransactionManager()->rollback();
    }

    public function testAnswerRetryAndEndShareOneCall(): void
    {
        $answer = $this->event('answered', ['agentLoginId' => $this->agent, 'callerNumber' => 'anonymous', 'accessKey' => 'private-key']);
        $endTime = $this->now->modify('+5 minutes');
        $end = $this->event('ended', ['occurredAt' => $endTime->format(DATE_ATOM)]);
        $first = $this->processor->process($answer, $this->now);
        $created = $this->entityManager->getEntityById('Call', $first->callId);
        self::assertNotNull($created);
        self::assertSame('Planned', $created->get('status'));
        self::assertTrue($this->entityManager->getRelation($created, 'users')->isRelatedById($this->userId));
        $retry = $this->processor->process($answer, $this->now);
        $closed = $this->processor->process($end, $endTime);
        $endRetry = $this->processor->process($end, $endTime);

        self::assertSame($first->callId, $closed->callId);
        self::assertSame([], $first->warnings);
        self::assertSame([], $closed->warnings);
        self::assertTrue($retry->duplicate);
        self::assertTrue($endRetry->duplicate);
        self::assertSame($closed->eventId, $endRetry->eventId);
        self::assertSame($first->eventId, $retry->eventId);
        $call = $this->entityManager->getEntityById('Call', $first->callId);
        self::assertNotNull($call);
        self::assertSame('Held', $call->get('status'));
        self::assertSame($endTime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $call->get('dateEnd'));
        self::assertSame($this->userId, $call->get('assignedUserId'));
        self::assertNotNull($call->get('callConnectorAnsweredAt'));
        self::assertSame('Accepted', $this->entityManager->getRelation($call, 'users')->getColumnById($this->userId, 'status'));
        $record = $this->entityManager->getEntityById('CallConnectorEvent', $first->eventId);
        self::assertNotNull($record);
        self::assertStringNotContainsString('private-key', (string) $record->get('payload'));
    }

    public function testAnsweredTransferAcceptsEachMappedOperator(): void
    {
        $other = $this->entityManager->getNewEntity('User');
        $other->setMultiple([
            'userName' => 'transfer-' . bin2hex(random_bytes(6)),
            'type' => 'regular',
            'isActive' => true,
            'callConnectorAgentLoginId' => 'transfer-' . bin2hex(random_bytes(6)),
        ]);
        $this->entityManager->saveEntity($other);
        $first = $this->processor->process($this->event('answered', ['agentLoginId' => $this->agent]), $this->now);
        $transfer = $this->processor->process(
            $this->event('answered', ['agentLoginId' => $other->get('callConnectorAgentLoginId')]),
            $this->now,
        );
        $call = $this->entityManager->getEntityById('Call', $first->callId);
        self::assertNotNull($call);
        self::assertSame($first->callId, $transfer->callId);
        self::assertContains('agent_transfer', $transfer->warnings);
        self::assertSame($other->getId(), $call->get('assignedUserId'));
        $users = $this->entityManager->getRelation($call, 'users');
        self::assertSame('Accepted', $users->getColumnById($this->userId, 'status'));
        self::assertSame('Accepted', $users->getColumnById($other->getId(), 'status'));
    }

    public function testUnknownAndLateAnswersDoNotAcceptAnOperator(): void
    {
        $unknown = $this->processor->process($this->event('answered', ['agentLoginId' => 'unknown']), $this->now);
        self::assertContains('unknown_agent', $unknown->warnings);
        $call = $this->entityManager->getEntityById('Call', $unknown->callId);
        self::assertNotNull($call);
        self::assertFalse($this->entityManager->getRelation($call, 'users')->isRelatedById($this->userId));

        $this->processor->process($this->event('ended'), $this->now);
        $late = $this->processor->process($this->event('answered', ['agentLoginId' => $this->agent]), $this->now);
        self::assertContains('call_already_ended', $late->warnings);
        self::assertFalse($this->entityManager->getRelation($call, 'users')->isRelatedById($this->userId));
    }

    public function testUnmatchedEndDoesNotCreateOrCloseCallByPhoneNumber(): void
    {
        $first = $this->processor->process(
            $this->event('answered', ['agentLoginId' => $this->agent, 'callerNumber' => '03123456']),
            $this->now,
        );
        $callCount = $this->entityManager->getRDBRepository('Call')->count();
        $unmatchedId = 'another-' . $this->externalId;
        $end = EventPayload::fromArray([
            'event' => 'ended',
            'externalCallId' => $unmatchedId,
            'callerNumber' => '03123456',
        ]);
        try {
            $this->processor->process($end, $this->now);
            self::fail('An unmatched end must be rejected.');
        } catch (InvalidCallId $exception) {
            self::assertSame('No Call found for ended event.', $exception->getMessage());
        }

        self::assertSame('Planned', $this->entityManager->getEntityById('Call', $first->callId)?->get('status'));
        self::assertSame($callCount, $this->entityManager->getRDBRepository('Call')->count());
        self::assertSame(0, $this->entityManager->getRDBRepository('CallConnectorEvent')->where(['externalCallId' => $unmatchedId])->count());
    }

    public function testExplicitCallIdTakesPriorityOverDuplicateExternalId(): void
    {
        $first = $this->processor->process($this->event('answered', ['agentLoginId' => $this->agent]), $this->now);
        $second = $this->processor->process($this->event('answered', [
            'externalCallId' => 'second-' . $this->externalId,
            'agentLoginId' => $this->agent,
        ]), $this->now);
        $this->processor->process($this->event('ended'), $this->now);
        $result = $this->processor->process($this->event('ended', ['espoCallId' => $second->callId]), $this->now);
        $retry = $this->processor->process($this->event('ended', ['espoCallId' => $second->callId]), $this->now);

        self::assertNotSame($first->callId, $second->callId);
        self::assertFalse($result->duplicate);
        self::assertSame($second->callId, $result->callId);
        self::assertTrue($retry->duplicate);
        self::assertSame($result->eventId, $retry->eventId);
        self::assertSame('Held', $this->entityManager->getEntityById('Call', $second->callId)?->get('status'));
    }

    /** @param array<string, mixed> $extra */
    private function event(string $type, array $extra = []): EventPayload
    {
        return EventPayload::fromArray($extra + [
            'event' => $type,
            'externalCallId' => $this->externalId,
            'simulated' => true,
        ]);
    }
}
