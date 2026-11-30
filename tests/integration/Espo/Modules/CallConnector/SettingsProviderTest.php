<?php

declare(strict_types=1);

namespace tests\integration\Espo\Modules\CallConnector;

use Espo\Core\Application;
use Espo\Core\InjectableFactory;
use Espo\Core\Utils\Crypt;
use Espo\Modules\CallConnector\Tools\Config\SettingsProvider;
use Espo\Modules\CallConnector\Tools\Config\Setup;
use Espo\ORM\EntityManager;
use Espo\Tools\AppSecret\SecretProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SettingsProviderTest extends TestCase
{
    private EntityManager $entityManager;
    private SettingsProvider $provider;
    private Crypt $crypt;

    protected function setUp(): void
    {
        $app = $GLOBALS['callConnectorTestApplication'];
        assert($app instanceof Application);
        $container = $app->getContainer();
        $this->entityManager = $container->getByClass(EntityManager::class);
        $factory = $container->getByClass(InjectableFactory::class);
        $this->crypt = $factory->create(Crypt::class);
        $this->provider = new SettingsProvider(
            $this->entityManager,
            $factory->create(SecretProvider::class),
        );
        $this->entityManager->getTransactionManager()->start();
    }

    protected function tearDown(): void
    {
        $this->entityManager->getTransactionManager()->rollback();
    }

    public function testDisabledIntegrationNeverAcceptsRequests(): void
    {
        $this->setIntegration(false);

        self::assertSame(503, $this->provider->getAuthenticator()->authenticate('wrong', null, '127.0.0.1'));
    }

    public function testEncryptedSecretAndIpAllowListAreApplied(): void
    {
        $this->setIntegration(true, "127.0.0.1\n2001:db8::/32");
        $key = bin2hex(random_bytes(32));
        $secret = $this->entityManager->getRDBRepository('AppSecret')
            ->where(['name' => SettingsProvider::SECRET_NAME])->findOne();

        if ($secret === null) {
            $secret = $this->entityManager->getNewEntity('AppSecret');
            $secret->set('name', SettingsProvider::SECRET_NAME);
        }

        $secret->set('value', $this->crypt->encrypt($key));
        $this->entityManager->saveEntity($secret);
        $saved = $this->entityManager->getEntityById('AppSecret', $secret->getId());
        self::assertNotNull($saved);
        self::assertNotSame($key, $saved->get('value'));

        $authenticator = $this->provider->getAuthenticator();
        self::assertSame(200, $authenticator->authenticate($key, null, '2001:db8::42'));
        self::assertSame(403, $authenticator->authenticate($key, null, '192.0.2.1'));
        self::assertSame(401, $authenticator->authenticate('incorrect', null, '127.0.0.1'));
    }

    public function testEnabledIntegrationRejectsMissingOrShortSecret(): void
    {
        $this->setIntegration(true);
        $secret = $this->entityManager->getRDBRepository('AppSecret')
            ->where(['name' => SettingsProvider::SECRET_NAME])->findOne();

        if ($secret !== null) {
            $secret->set('value', $this->crypt->encrypt('short'));
            $this->entityManager->saveEntity($secret);
        }

        $this->expectException(RuntimeException::class);
        $this->provider->getAuthenticator();
    }

    public function testSetupCreatesEncryptedSecretAndDoesNotResetExistingSettings(): void
    {
        $setup = new Setup($this->entityManager, $this->crypt);
        $setup->ensure();
        self::assertNotNull($this->entityManager->getRDBRepository('Integration')
            ->where(['id' => SettingsProvider::INTEGRATION_ID])->findOne());
        $secret = $this->entityManager->getRDBRepository('AppSecret')
            ->where(['name' => SettingsProvider::SECRET_NAME])->findOne();
        self::assertNotNull($secret);
        $storedValue = $secret->get('value');
        self::assertIsString($storedValue);
        self::assertGreaterThanOrEqual(32, strlen($this->crypt->decrypt($storedValue)));
        self::assertNotSame($storedValue, $this->crypt->decrypt($storedValue));

        $this->setIntegration(true, '127.0.0.1');
        $setup->ensure();
        $integration = $this->entityManager->getEntityById('Integration', SettingsProvider::INTEGRATION_ID);
        self::assertNotNull($integration);
        self::assertTrue($integration->get('enabled'));
        self::assertSame('127.0.0.1', $integration->get('allowedIpAddresses'));
        self::assertSame($storedValue, $this->entityManager->getEntityById('AppSecret', $secret->getId())?->get('value'));
    }

    private function setIntegration(bool $enabled, string $allowList = ''): void
    {
        $integration = $this->entityManager->getEntityById('Integration', SettingsProvider::INTEGRATION_ID);

        if ($integration === null) {
            $integration = $this->entityManager->getNewEntity('Integration');
            $integration->set('id', SettingsProvider::INTEGRATION_ID);
        }

        $integration->setMultiple(['enabled' => $enabled, 'allowedIpAddresses' => $allowList]);
        $this->entityManager->saveEntity($integration);
    }
}
