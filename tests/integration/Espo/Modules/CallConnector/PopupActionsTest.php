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
use Espo\Modules\CallConnector\Api\GetPopup;
use Espo\Modules\CallConnector\Api\PostDiscardPopup;
use Espo\Modules\CallConnector\Api\PostLinkPopup;
use Espo\Modules\CallConnector\Api\PostRelatePopup;
use Espo\Modules\CallConnector\Tools\Config\SettingsProvider;
use Espo\Modules\CallConnector\Tools\Config\Setup;
use Espo\Modules\CallConnector\Tools\Event\EventPayload;
use Espo\Modules\CallConnector\Tools\Event\EventProcessor;
use Espo\Modules\CallConnector\Tools\Popup\PopupAccess;
use Espo\Modules\CallConnector\Tools\Popup\PopupActionExecutor;
use Espo\Modules\CallConnector\Tools\Popup\PopupPublisher;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

final class PopupActionsTest extends TestCase
{
    private EntityManager $entityManager;
    private SettingsProvider $settings;
    private Metadata $metadata;
    private User $user;
    private Entity $contact;
    private Entity $hiddenContact;
    private string $number;
    private string $eventId;
    private string $callId;

    protected function setUp(): void
    {
        $app = $GLOBALS['callConnectorTestApplication'];
        assert($app instanceof Application);
        $container = $app->getContainer();
        $this->entityManager = $container->getByClass(EntityManager::class);
        $factory = $container->getByClass(InjectableFactory::class);
        $this->metadata = $container->getByClass(Metadata::class);
        $this->settings = $factory->create(SettingsProvider::class);
        $this->entityManager->getTransactionManager()->start();
        $factory->create(Setup::class)->ensure();
        $suffix = bin2hex(random_bytes(6));
        $this->number = '7' . random_int(10000000, 99999999);
        $this->contact = $this->createContact($this->number);
        $this->hiddenContact = $this->createContact($this->number);
        $user = $this->entityManager->getNewEntity('User');
        assert($user instanceof User);
        $user->set(['userName' => 'popup-action-' . $suffix, 'type' => 'regular', 'isActive' => true]);
        $this->entityManager->saveEntity($user);
        $this->user = $user;
        $event = EventPayload::fromArray([
            'event' => 'answered',
            'externalCallId' => 'popup-action-' . $suffix,
            'agentLoginId' => $user->get('userName'),
            'callerNumber' => $this->number,
            'simulated' => true,
        ]);
        $result = $factory->create(EventProcessor::class)->process($event, new DateTimeImmutable('now'));
        $this->eventId = $result->eventId;
        $this->callId = $result->callId;
    }

    protected function tearDown(): void
    {
        $this->entityManager->getTransactionManager()->rollback();
    }

    public function testPopupReturnsOnlyReadableMatchIds(): void
    {
        $acl = $this->acl();
        $acl->method('checkEntityRead')->willReturnCallback(
            fn (Entity $entity): bool => $entity->getId() !== $this->hiddenContact->getId(),
        );
        $access = new PopupAccess($this->entityManager, $this->user, $acl);
        $response = (new GetPopup($access, $this->entityManager, $this->user, $acl, $this->settings, $this->metadata))
            ->process($this->request());
        $data = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(2, $data['matchCount']);
        self::assertSame([['entityType' => 'Contact', 'id' => $this->contact->getId()]], $data['matches']);
    }

    public function testPopupReturnsOnlyReadableAccountsOfReadableContacts(): void
    {
        $account = $this->createAccount($this->number);
        $hiddenAccount = $this->createAccount($this->number);
        $this->contact->set('accountId', $account->getId());
        $this->entityManager->saveEntity($this->contact);
        $this->hiddenContact->set('accountId', $hiddenAccount->getId());
        $this->entityManager->saveEntity($this->hiddenContact);

        $acl = $this->acl();
        $acl->method('checkEntityRead')->willReturnCallback(
            fn (Entity $entity): bool => $entity->getId() !== $this->hiddenContact->getId(),
        );
        $access = new PopupAccess($this->entityManager, $this->user, $acl);
        $response = (new GetPopup($access, $this->entityManager, $this->user, $acl, $this->settings, $this->metadata))
            ->process($this->request());
        $data = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame([$account->getId()], $data['accounts']);

        $restricted = $this->acl();
        $restricted->method('checkEntityRead')->willReturnCallback(
            fn (Entity $entity): bool => $entity->getId() !== $account->getId(),
        );
        $access = new PopupAccess($this->entityManager, $this->user, $restricted);
        $response = (new GetPopup($access, $this->entityManager, $this->user, $restricted, $this->settings, $this->metadata))
            ->process($this->request());
        $data = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame([$hiddenAccount->getId()], $data['accounts']);

        $fieldRestricted = $this->createStub(Acl::class);
        $fieldRestricted->method('checkEntityRead')->willReturn(true);
        $fieldRestricted->method('checkField')->willReturnCallback(
            fn (string $scope, string $field): bool => $scope !== 'Contact' || $field !== 'account',
        );
        $access = new PopupAccess($this->entityManager, $this->user, $fieldRestricted);
        $response = (new GetPopup($access, $this->entityManager, $this->user, $fieldRestricted, $this->settings, $this->metadata))
            ->process($this->request());
        $data = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame([], $data['accounts']);
    }

    public function testPopupShowsReadableAccountParentWithoutDuplicates(): void
    {
        $account = $this->createAccount($this->number);
        $this->contact->set('accountId', $account->getId());
        $this->entityManager->saveEntity($this->contact);
        $call = $this->entityManager->getEntityById('Call', $this->callId);
        assert($call !== null);
        $call->setMultiple(['parentType' => 'Account', 'parentId' => $account->getId()]);
        $this->entityManager->saveEntity($call);

        $acl = $this->acl();
        $acl->method('checkEntityRead')->willReturn(true);
        $access = new PopupAccess($this->entityManager, $this->user, $acl);
        $response = (new GetPopup($access, $this->entityManager, $this->user, $acl, $this->settings, $this->metadata))
            ->process($this->request());
        $data = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame([$account->getId()], $data['accounts']);
    }

    public function testPopupDoesNotExposeMatchingOrEditingWhenFieldsAreRestricted(): void
    {
        $acl = $this->createStub(Acl::class);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntityEdit')->willReturn(true);
        $acl->method('checkField')->willReturnCallback(
            fn (string $scope, string $field): bool => !in_array(
                $field,
                ['callConnectorCallerNormalized', 'description', 'dateStart'],
                true,
            ),
        );
        $access = new PopupAccess($this->entityManager, $this->user, $acl);
        $response = (new GetPopup($access, $this->entityManager, $this->user, $acl, $this->settings, $this->metadata))
            ->process($this->request());
        $data = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertFalse($data['matchingAvailable']);
        self::assertSame([], $data['matches']);
        self::assertFalse($data['canSaveNote']);
        self::assertFalse($data['canSeeRecent']);
        self::assertFalse($data['canCreateContact']);
    }

    public function testLinkRelateAndDiscardEnforceAccessAndState(): void
    {
        $acl = $this->acl();
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntityEdit')->willReturn(true);
        $executor = $this->executor($acl);
        $link = new PostLinkPopup($executor, $this->entityManager, $acl, $this->settings);
        $unmatched = $this->createContact('8' . random_int(10000000, 99999999));

        try {
            $link->process($this->request(['entityType' => 'Contact', 'id' => $unmatched->getId()]));
            self::fail('An unrelated contact must not be linked.');
        } catch (Forbidden) {
            self::assertNull($this->entityManager->getEntityById('Call', $this->callId)?->get('parentId'));
        }

        $link->process($this->request(['entityType' => 'Contact', 'id' => $this->contact->getId()]));
        $call = $this->entityManager->getEntityById('Call', $this->callId);
        self::assertNotNull($call);
        self::assertSame($this->contact->getId(), $call->get('parentId'));
        self::assertTrue($this->entityManager->getRelation($call, 'contacts')->isRelated($this->contact));

        $related = $this->entityManager->getNewEntity('Call');
        $related->set([
            'name' => 'Synthetic open request',
            'status' => 'Planned',
            'dateStart' => gmdate('Y-m-d H:i:s'),
            'callConnectorCallerNormalized' => '961' . $this->number,
        ]);
        $this->entityManager->saveEntity($related);
        $relate = new PostRelatePopup($executor, $this->entityManager, $acl, $this->metadata);
        $relate->process($this->request(['relatedCallId' => $related->getId()]));
        self::assertSame($related->getId(), $this->entityManager->getEntityById('Call', $this->callId)?->get('callConnectorRelatedCallId'));

        $discard = new PostDiscardPopup($executor, $this->entityManager, $acl);
        $discard->process($this->request());
        self::assertTrue($this->entityManager->getEntityById('Call', $this->callId)?->get('callConnectorDiscarded'));
        self::assertSame('dismissed', $this->entityManager->getEntityById('CallConnectorEvent', $this->eventId)?->get('popupState'));

        $this->expectException(Forbidden::class);
        $link->process($this->request(['entityType' => 'Contact', 'id' => $this->hiddenContact->getId()]));
    }

    public function testEditDeniedForReadOnlyUser(): void
    {
        $acl = $this->acl();
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntityEdit')->willReturn(false);
        $discard = new PostDiscardPopup($this->executor($acl), $this->entityManager, $acl);
        $this->expectException(Forbidden::class);
        $discard->process($this->request());
    }

    public function testAccountAndContactCanBothBeLinkedWithoutReplacingAccountParent(): void
    {
        $acl = $this->acl();
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntityEdit')->willReturn(true);
        $link = new PostLinkPopup($this->executor($acl), $this->entityManager, $acl, $this->settings);
        $account = $this->createAccount($this->number);
        $unmatched = $this->createAccount('8' . random_int(10000000, 99999999));

        try {
            $link->process($this->request(['entityType' => 'Account', 'id' => $unmatched->getId()]));
            self::fail('An account with a different number must not be linked.');
        } catch (Forbidden) {
            self::assertNull($this->entityManager->getEntityById('Call', $this->callId)?->get('parentId'));
        }

        $link->process($this->request(['entityType' => 'Account', 'id' => $account->getId()]));
        $link->process($this->request(['entityType' => 'Contact', 'id' => $this->contact->getId()]));
        $call = $this->entityManager->getEntityById('Call', $this->callId);
        self::assertNotNull($call);
        self::assertSame('Account', $call->get('parentType'));
        self::assertSame($account->getId(), $call->get('parentId'));
        self::assertTrue($this->entityManager->getRelation($call, 'contacts')->isRelated($this->contact));
    }

    public function testAccountLinkRequiresReadAccess(): void
    {
        $account = $this->createAccount($this->number);
        $acl = $this->acl();
        $acl->method('checkEntityRead')->willReturnCallback(
            fn (Entity $entity): bool => $entity->getId() !== $account->getId(),
        );
        $acl->method('checkEntityEdit')->willReturn(true);
        $link = new PostLinkPopup($this->executor($acl), $this->entityManager, $acl, $this->settings);

        $this->expectException(Forbidden::class);
        $link->process($this->request(['entityType' => 'Account', 'id' => $account->getId()]));
    }

    public function testAccountCreationRequiresCreatePermission(): void
    {
        $acl = $this->acl();
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntityEdit')->willReturn(true);
        $acl->method('checkScope')->willReturnCallback(
            fn (string $scope, string $action): bool => $scope !== 'Account' || $action !== 'create',
        );
        $access = new PopupAccess($this->entityManager, $this->user, $acl);
        $response = (new GetPopup($access, $this->entityManager, $this->user, $acl, $this->settings, $this->metadata))
            ->process($this->request());
        $data = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertFalse($data['canCreateAccount']);
        self::assertTrue($data['canCreateContact']);
    }

    private function acl(): Acl
    {
        $acl = $this->createStub(Acl::class);
        $acl->method('checkField')->willReturn(true);

        return $acl;
    }

    private function executor(Acl $acl): PopupActionExecutor
    {
        $app = $GLOBALS['callConnectorTestApplication'];
        assert($app instanceof Application);
        $publisher = $app->getContainer()->getByClass(InjectableFactory::class)->create(PopupPublisher::class);

        return new PopupActionExecutor(
            $this->entityManager,
            new PopupAccess($this->entityManager, $this->user, $acl),
            $publisher,
        );
    }

    /** @param array<string, string> $body */
    private function request(array $body = []): Request
    {
        $request = $this->createStub(Request::class);
        $request->method('getRouteParam')->willReturn($this->eventId);
        $request->method('getParsedBody')->willReturn((object) $body);
        $request->method('getBodyContents')->willReturn('{}');

        return $request;
    }

    private function createContact(string $number): Entity
    {
        $contact = $this->entityManager->getNewEntity('Contact');
        $contact->set('lastName', 'Synthetic caller');
        $this->entityManager->saveEntity($contact);
        $this->attachPhone($contact, $number);

        return $contact;
    }

    private function createAccount(string $number): Entity
    {
        $account = $this->entityManager->getNewEntity('Account');
        $account->set('name', 'Synthetic account');
        $this->entityManager->saveEntity($account);
        $this->attachPhone($account, $number);

        return $account;
    }

    private function attachPhone(Entity $record, string $number): void
    {
        $phone = $this->entityManager->getRDBRepository('PhoneNumber')->where(['name' => '+961' . $number])->findOne();

        if ($phone === null) {
            $phone = $this->entityManager->getNewEntity('PhoneNumber');
            $phone->set('name', '+961' . $number);
            $this->entityManager->saveEntity($phone);
        }

        $relation = $this->entityManager->getNewEntity('EntityPhoneNumber');
        $relation->set(['entityType' => $record->getEntityType(), 'entityId' => $record->getId(), 'phoneNumberId' => $phone->getId()]);
        $this->entityManager->saveEntity($relation);
    }
}
