<?php

declare(strict_types=1);

namespace tests\integration\Espo\Modules\CallConnector;

use Espo\Core\Application;
use Espo\Core\InjectableFactory;
use Espo\Modules\CallConnector\Jobs\CleanupEvents;
use Espo\Modules\CallConnector\Jobs\SweepStaleCalls;
use Espo\Modules\CallConnector\Tools\Config\Setup;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\SelectBuilder;
use PHPUnit\Framework\TestCase;

final class JobsTest extends TestCase
{
    private EntityManager $entityManager;
    private InjectableFactory $factory;

    protected function setUp(): void
    {
        $app = $GLOBALS['callConnectorTestApplication'];
        assert($app instanceof Application);
        $this->entityManager = $app->getContainer()->getByClass(EntityManager::class);
        $this->factory = $app->getContainer()->getByClass(InjectableFactory::class);
        $this->entityManager->getTransactionManager()->start();
        $this->factory->create(Setup::class)->ensure();
    }

    protected function tearDown(): void
    {
        $this->entityManager->getTransactionManager()->rollback();
    }

    public function testSweeperClosesOnlyStaleManagedCallsAndExpiresPopups(): void
    {
        $missed = $this->call(true, '-1 hour');
        $answered = $this->call(true, '-6 hours', '-5 hours');
        $recent = $this->call(true, '-5 minutes');
        $ordinary = $this->call(false, '-6 hours');
        $event = $this->event($answered, '-1 hour', 'pending');

        $this->factory->create(SweepStaleCalls::class)->run();
        $missed = $this->entityManager->getEntityById('Call', $missed->getId());
        $answered = $this->entityManager->getEntityById('Call', $answered->getId());
        $recent = $this->entityManager->getEntityById('Call', $recent->getId());
        $ordinary = $this->entityManager->getEntityById('Call', $ordinary->getId());
        self::assertSame('Not Held', $missed?->get('status'));
        self::assertTrue($missed?->get('callConnectorMissed'));
        self::assertSame('Held', $answered?->get('status'));
        self::assertStringContainsString('Existing note', (string) $answered?->get('description'));
        self::assertStringContainsString('no ended event was received', (string) $answered?->get('description'));
        self::assertSame('Planned', $recent?->get('status'));
        self::assertSame('Planned', $ordinary?->get('status'));
        self::assertSame('dismissed', $this->entityManager->getEntityById('CallConnectorEvent', $event->getId())?->get('popupState'));

        $this->factory->create(SweepStaleCalls::class)->run();
        $again = $this->entityManager->getEntityById('Call', $answered->getId());
        self::assertSame(1, substr_count((string) $again?->get('description'), 'no ended event was received'));
    }

    public function testCleanupDeletesExpiredEventsButKeepsCallsAndRecentEvents(): void
    {
        $call = $this->call(true, '-1 day');
        $old = $this->event($call, '-31 days');
        $deleted = $this->event($call, '-31 days');
        $this->entityManager->removeEntity($deleted);
        $recent = $this->event($call, '-1 day');

        $this->factory->create(CleanupEvents::class)->run();
        self::assertNull($this->entityManager->getEntityById('CallConnectorEvent', $old->getId()));
        $query = SelectBuilder::create()->from('CallConnectorEvent')->withDeleted()->build();
        self::assertSame(
            0,
            $this->entityManager->getRDBRepository('CallConnectorEvent')
                ->clone($query)->where(['id' => $deleted->getId()])->count(),
        );
        self::assertNotNull($this->entityManager->getEntityById('CallConnectorEvent', $recent->getId()));
        self::assertNotNull($this->entityManager->getEntityById('Call', $call->getId()));
    }

    public function testSetupPreservesExistingScheduledJobConfiguration(): void
    {
        $job = $this->entityManager->getRDBRepository('ScheduledJob')
            ->where(['job' => 'CallConnectorSweepStaleCalls'])->findOne();
        self::assertNotNull($job);
        $job->setMultiple(['status' => 'Inactive', 'scheduling' => '0 * * * *']);
        $this->entityManager->saveEntity($job);
        $this->factory->create(Setup::class)->ensure();
        $reloaded = $this->entityManager->getEntityById('ScheduledJob', $job->getId());
        self::assertSame('Inactive', $reloaded?->get('status'));
        self::assertSame('0 * * * *', $reloaded?->get('scheduling'));
    }

    private function call(bool $managed, string $start, ?string $answered = null): Entity
    {
        $call = $this->entityManager->getNewEntity('Call');
        $call->setMultiple([
            'name' => 'Synthetic scheduled job test',
            'status' => 'Planned',
            'dateStart' => gmdate('Y-m-d H:i:s', strtotime($start)),
            'callConnectorManaged' => $managed,
            'callConnectorAnsweredAt' => $answered === null ? null : gmdate('Y-m-d H:i:s', strtotime($answered)),
            'description' => 'Existing note',
        ]);
        $this->entityManager->saveEntity($call);

        return $call;
    }

    private function event(Entity $call, string $age, string $state = 'none'): Entity
    {
        $event = $this->entityManager->getNewEntity('CallConnectorEvent');
        $event->setMultiple([
            'name' => 'Synthetic scheduled job event',
            'eventType' => 'answered',
            'callId' => $call->getId(),
            'userId' => 'job-user',
            'popupState' => $state,
        ]);
        $this->entityManager->saveEntity($event);
        $event->set('createdAt', gmdate('Y-m-d H:i:s', strtotime($age)));
        $this->entityManager->saveEntity($event);

        return $event;
    }
}
