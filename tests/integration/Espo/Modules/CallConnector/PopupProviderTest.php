<?php

declare(strict_types=1);

namespace tests\integration\Espo\Modules\CallConnector;

use DateTimeImmutable;
use Espo\Core\Acl;
use Espo\Core\Api\Request;
use Espo\Core\Application;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\InjectableFactory;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\Modules\CallConnector\Tools\Config\Setup;
use Espo\Modules\CallConnector\Tools\Config\SettingsProvider;
use Espo\Modules\CallConnector\Api\GetPopup;
use Espo\Modules\CallConnector\Api\PostDismissPopup;
use Espo\Modules\CallConnector\Tools\Event\EventPayload;
use Espo\Modules\CallConnector\Tools\Event\EventProcessor;
use Espo\Modules\CallConnector\Tools\Popup\PopupProvider;
use Espo\Modules\CallConnector\Tools\Popup\PopupAccess;
use Espo\Modules\CallConnector\Tools\Popup\PopupPublisher;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

final class PopupProviderTest extends TestCase
{
    private EntityManager $entityManager;
    private EventProcessor $processor;
    private PopupProvider $provider;
    private PopupPublisher $publisher;
    private SettingsProvider $settings;
    private Metadata $metadata;
    private User $first;
    private User $second;
    private string $externalId;

    protected function setUp(): void
    {
        $app = $GLOBALS['callConnectorTestApplication'];
        assert($app instanceof Application);
        $container = $app->getContainer();
        $this->entityManager = $container->getByClass(EntityManager::class);
        $factory = $container->getByClass(InjectableFactory::class);
        $this->entityManager->getTransactionManager()->start();
        $factory->create(Setup::class)->ensure();
        $this->processor = $factory->create(EventProcessor::class);
        $this->publisher = $factory->create(PopupPublisher::class);
        $this->settings = $factory->create(SettingsProvider::class);
        $this->metadata = $container->getByClass(Metadata::class);
        $this->provider = new PopupProvider($this->entityManager);
        $this->externalId = 'popup-' . bin2hex(random_bytes(6));
        $this->first = $this->createUser('first');
        $this->second = $this->createUser('second');
    }

    protected function tearDown(): void
    {
        $this->entityManager->getTransactionManager()->rollback();
    }

    public function testRingingMovesBetweenUsersAndAnsweredPopupSurvivesEnd(): void
    {
        $this->preferences($this->first, true, true);
        $this->preferences($this->second, true, true);
        $first = $this->send('ringing', $this->first);
        self::assertCount(1, $this->provider->get($this->first));
        self::assertCount(0, $this->provider->get($this->second));
        $this->preferences($this->first, true, false);
        self::assertCount(0, $this->provider->get($this->first));
        $this->preferences($this->first, true, true);

        $second = $this->send('ringing', $this->second);
        self::assertSame($first->callId, $second->callId);
        self::assertSame('superseded', $this->entityManager->getEntityById('CallConnectorEvent', $first->eventId)?->get('popupState'));
        self::assertCount(0, $this->provider->get($this->first));
        self::assertCount(1, $this->provider->get($this->second));

        $answered = $this->send('answered', $this->second);
        self::assertSame('superseded', $this->entityManager->getEntityById('CallConnectorEvent', $second->eventId)?->get('popupState'));
        $this->send('ended');
        $items = $this->provider->get($this->second);
        self::assertCount(1, $items);
        self::assertSame($answered->eventId, $items[0]->getId());
        self::assertSame($answered->callId, $items[0]->getData()->callId);
    }

    public function testDisabledPreferencePreventsPopup(): void
    {
        $this->preferences($this->first, false, true);
        $result = $this->send('answered', $this->first);
        self::assertSame('none', $this->entityManager->getEntityById('CallConnectorEvent', $result->eventId)?->get('popupState'));
        self::assertCount(0, $this->provider->get($this->first));
    }

    public function testUnknownAgentSupersedesAnEarlierRingingPopupWithoutTargetingAnyone(): void
    {
        $this->preferences($this->first, true, true);
        $this->preferences($this->second, true, true);
        $ringing = $this->send('ringing', $this->first);
        self::assertCount(1, $this->provider->get($this->first));

        $event = EventPayload::fromArray([
            'event' => 'answered',
            'externalCallId' => $this->externalId,
            'agentLoginId' => 'missing-' . $this->externalId,
            'simulated' => true,
        ]);
        $result = $this->processor->process($event, new DateTimeImmutable('now'));

        self::assertContains('unknown_agent', $result->warnings);
        self::assertSame('superseded', $this->entityManager->getEntityById('CallConnectorEvent', $ringing->eventId)?->get('popupState'));
        self::assertNull($this->entityManager->getEntityById('CallConnectorEvent', $result->eventId)?->get('userId'));
        self::assertNull($this->entityManager->getEntityById('Call', $result->callId)?->get('assignedUserId'));
        self::assertCount(0, $this->provider->get($this->first));
        self::assertCount(0, $this->provider->get($this->second));
    }

    public function testAmbiguousExtensionDoesNotTargetOrAssignEitherOperator(): void
    {
        $extension = 'ext-' . substr($this->externalId, -12);
        foreach ([$this->first, $this->second] as $user) {
            $user->set('callConnectorAgentExtension', $extension);
            $this->entityManager->saveEntity($user);
            $this->preferences($user, true, true);
        }

        $event = EventPayload::fromArray([
            'event' => 'answered',
            'externalCallId' => $this->externalId,
            'agentLoginId' => 'missing-' . $this->externalId,
            'agentExtension' => $extension,
            'simulated' => true,
        ]);
        $result = $this->processor->process($event, new DateTimeImmutable('now'));

        self::assertContains('unknown_agent', $result->warnings);
        self::assertNull($this->entityManager->getEntityById('CallConnectorEvent', $result->eventId)?->get('userId'));
        self::assertNull($this->entityManager->getEntityById('Call', $result->callId)?->get('assignedUserId'));
        self::assertCount(0, $this->provider->get($this->first));
        self::assertCount(0, $this->provider->get($this->second));
        self::assertSame([], $result->popupChanges);
    }

    public function testPopupRequiresOwnerAndCallReadAccessAndAllowsOwnerToDismiss(): void
    {
        $event = $this->send('answered', $this->first);
        $request = $this->createStub(Request::class);
        $request->method('getRouteParam')->willReturn($event->eventId);
        $allowedAcl = $this->createStub(Acl::class);
        $allowedAcl->method('checkEntityRead')->willReturn(true);
        $deniedAcl = $this->createStub(Acl::class);
        $deniedAcl->method('checkEntityRead')->willReturn(false);
        $owner = new PopupAccess($this->entityManager, $this->first, $allowedAcl);
        $other = new PopupAccess($this->entityManager, $this->second, $allowedAcl);
        $denied = new PopupAccess($this->entityManager, $this->first, $deniedAcl);

        $response = (new GetPopup($owner, $this->entityManager, $this->first, $allowedAcl, $this->settings, $this->metadata))
            ->process($request);
        $data = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame($event->callId, $data['callId']);
        self::assertSame('pending', $data['state']);

        try {
            (new GetPopup($other, $this->entityManager, $this->second, $allowedAcl, $this->settings, $this->metadata))
                ->process($request);
            self::fail('Another user must not read the popup.');
        } catch (Forbidden) {
            self::assertTrue(true);
        }

        try {
            (new GetPopup($denied, $this->entityManager, $this->first, $deniedAcl, $this->settings, $this->metadata))
                ->process($request);
            self::fail('The owner must have Call read access.');
        } catch (Forbidden) {
            self::assertTrue(true);
        }

        try {
            (new PostDismissPopup($other, $this->publisher, $this->entityManager))->process($request);
            self::fail('Another user must not dismiss the popup.');
        } catch (Forbidden) {
            self::assertSame('pending', $this->entityManager->getEntityById('CallConnectorEvent', $event->eventId)?->get('popupState'));
        }

        $response = (new PostDismissPopup($denied, $this->publisher, $this->entityManager))->process($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('dismissed', $this->entityManager->getEntityById('CallConnectorEvent', $event->eventId)?->get('popupState'));
        self::assertCount(0, $this->provider->get($this->first));
    }

    private function createUser(string $suffix): User
    {
        $user = $this->entityManager->getNewEntity('User');
        assert($user instanceof User);
        $user->set([
            'userName' => $this->externalId . '-' . $suffix,
            'type' => 'regular',
            'isActive' => true,
        ]);
        $this->entityManager->saveEntity($user);

        return $user;
    }

    private function preferences(User $user, bool $enabled, bool $ringing): void
    {
        $preferences = $this->entityManager->getEntityById('Preferences', $user->getId());

        if ($preferences === null) {
            $preferences = $this->entityManager->getNewEntity('Preferences');
            $preferences->set('id', $user->getId());
        }

        $preferences->set([
            'callConnectorPopupEnabled' => $enabled,
            'callConnectorPopupOnRinging' => $ringing,
        ]);
        $this->entityManager->saveEntity($preferences);
    }

    private function send(string $type, ?User $user = null): \Espo\Modules\CallConnector\Tools\Event\ProcessingResult
    {
        $event = EventPayload::fromArray([
            'event' => $type,
            'externalCallId' => $this->externalId,
            'agentLoginId' => $user?->get('userName') ?? '',
            'simulated' => true,
        ]);

        return $this->processor->process($event, new DateTimeImmutable('now'));
    }
}
