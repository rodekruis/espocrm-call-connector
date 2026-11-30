<?php

declare(strict_types=1);

namespace tests\integration\Espo\Modules\CallConnector;

use Espo\Core\AclManager;
use Espo\Core\Acl;
use Espo\Core\Application;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\InjectableFactory;
use Espo\Entities\User;
use Espo\Modules\CallConnector\Controllers\CallConnectorEvent;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

final class EventModelTest extends TestCase
{
    private EntityManager $entityManager;
    private AclManager $aclManager;

    protected function setUp(): void
    {
        $app = $GLOBALS['callConnectorTestApplication'];
        assert($app instanceof Application);
        $container = $app->getContainer();
        $this->entityManager = $container->getByClass(EntityManager::class);
        $this->aclManager = $container->getByClass(AclManager::class);
        $this->entityManager->getTransactionManager()->start();
    }

    protected function tearDown(): void
    {
        $this->entityManager->getTransactionManager()->rollback();
    }

    public function testEventFieldsAndCallLinkArePersisted(): void
    {
        $call = $this->entityManager->getNewEntity('Call');
        $call->set([
            'name' => 'Synthetic call',
            'status' => 'Planned',
            'dateStart' => '2026-01-01 10:00:00',
            'callConnectorExternalId' => 'synthetic-id',
            'callConnectorCallerNormalized' => '9613123456',
        ]);
        $this->entityManager->saveEntity($call);

        $event = $this->entityManager->getNewEntity('CallConnectorEvent');
        $event->set([
            'name' => 'incoming synthetic-id',
            'eventType' => 'incoming',
            'externalCallId' => 'synthetic-id',
            'callId' => $call->getId(),
            'processingStatus' => 'processed',
            'payload' => '{"event":"incoming"}',
        ]);
        $this->entityManager->saveEntity($event);

        $saved = $this->entityManager->getEntityById('CallConnectorEvent', $event->getId());
        self::assertNotNull($saved);
        self::assertSame($call->getId(), $saved->get('callId'));
        self::assertSame('incoming', $saved->get('eventType'));
        self::assertSame('{"event":"incoming"}', $saved->get('payload'));
        self::assertSame(
            '9613123456',
            $this->entityManager->getEntityById('Call', $call->getId())?->get('callConnectorCallerNormalized'),
        );
    }

    public function testRegularUserHasNoEventReadAccessAtScopeLevel(): void
    {
        $admin = $this->entityManager->getRDBRepository('User')->where(['userName' => 'admin'])->findOne();
        self::assertInstanceOf(User::class, $admin);
        self::assertTrue($this->aclManager->checkScope($admin, 'CallConnectorEvent', 'read'));

        $user = $this->entityManager->getNewEntity('User');
        self::assertInstanceOf(User::class, $user);
        $user->set([
            'userName' => 'event-test-' . bin2hex(random_bytes(6)),
            'type' => 'regular',
            'isActive' => true,
        ]);
        $this->entityManager->saveEntity($user);

        $savedUser = $this->entityManager->getEntityById('User', $user->getId());
        self::assertInstanceOf(User::class, $savedUser);
        self::assertFalse($this->aclManager->checkScope($savedUser, 'CallConnectorEvent', 'read'));
    }

    public function testAdminWithoutAdminScopeCannotOpenEventController(): void
    {
        $admin = $this->entityManager->getRDBRepository('User')->where(['userName' => 'admin'])->findOne();
        self::assertInstanceOf(User::class, $admin);

        if (!method_exists($admin, 'setScopes')) {
            self::markTestSkipped('EspoCRM 9.3 has no OAuth scope restrictions.');
        }

        $admin->setScopes([]);
        $app = $GLOBALS['callConnectorTestApplication'];
        assert($app instanceof Application);
        $factory = $app->getContainer()->getByClass(InjectableFactory::class);

        $this->expectException(Forbidden::class);
        $factory->createWith(CallConnectorEvent::class, [
            'user' => $admin,
            'acl' => new Acl($this->aclManager, $admin),
        ]);
    }
}
