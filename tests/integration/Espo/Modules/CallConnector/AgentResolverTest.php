<?php

declare(strict_types=1);

namespace tests\integration\Espo\Modules\CallConnector;

use Espo\Core\Application;
use Espo\Core\Exceptions\Conflict;
use Espo\Modules\CallConnector\Tools\Event\AgentResolver;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

final class AgentResolverTest extends TestCase
{
    private EntityManager $entityManager;
    private string $suffix;

    protected function setUp(): void
    {
        $app = $GLOBALS['callConnectorTestApplication'];
        assert($app instanceof Application);
        $this->entityManager = $app->getContainer()->getByClass(EntityManager::class);
        $this->entityManager->getTransactionManager()->start();
        $this->suffix = bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $this->entityManager->getTransactionManager()->rollback();
    }

    public function testResolvesMappingsAndIgnoresInactiveUsers(): void
    {
        $mapped = $this->createUser('mapped', true, 'Agent' . $this->suffix, 'ext' . $this->suffix);
        $username = $this->createUser('fallback', true);
        $this->createUser('inactive', false, 'Inactive' . $this->suffix);
        $resolver = new AgentResolver($this->entityManager);

        self::assertSame($mapped->getId(), $resolver->resolve('aGeNt' . $this->suffix, ''));
        self::assertSame($username->getId(), $resolver->resolve('FALLBACK' . $this->suffix, ''));
        self::assertSame($mapped->getId(), $resolver->resolve('missing', 'EXT' . $this->suffix));
        self::assertNull($resolver->resolve('Inactive' . $this->suffix, ''));
        self::assertNull((new AgentResolver($this->entityManager, false))->resolve('fallback' . $this->suffix, ''));
    }

    public function testAmbiguousExtensionDoesNotSelectAnOperator(): void
    {
        $this->createUser('one', true, '', 'ext' . $this->suffix);
        $this->createUser('two', true, '', 'ext' . $this->suffix);

        self::assertNull((new AgentResolver($this->entityManager))->resolve('', 'ext' . $this->suffix));
    }

    public function testDuplicateActiveAgentLoginIsRejected(): void
    {
        $this->createUser('one', true, 'Agent' . $this->suffix);

        $this->expectException(Conflict::class);
        $this->createUser('two', true, 'aGeNt' . $this->suffix);
    }

    private function createUser(
        string $name,
        bool $active,
        string $agentLoginId = '',
        string $extension = '',
    ): Entity {
        $user = $this->entityManager->getNewEntity('User');
        $user->set([
            'userName' => $name . $this->suffix,
            'type' => 'regular',
            'isActive' => $active,
            'callConnectorAgentLoginId' => $agentLoginId,
            'callConnectorAgentExtension' => $extension,
        ]);
        $this->entityManager->saveEntity($user);

        return $user;
    }
}
