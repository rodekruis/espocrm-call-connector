<?php

declare(strict_types=1);

namespace tests\integration\Espo\Modules\CallConnector;

use Espo\Core\Api\Request;
use Espo\Core\Application;
use Espo\Core\InjectableFactory;
use Espo\Core\Utils\Crypt;
use Espo\Modules\CallConnector\Api\GetLookup;
use Espo\Modules\CallConnector\Api\PostEvent;
use Espo\Modules\CallConnector\Tools\Config\SettingsProvider;
use Espo\Modules\CallConnector\Tools\Config\Setup;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

final class MachineApiTest extends TestCase
{
    private EntityManager $entityManager;
    private InjectableFactory $factory;
    private string $key;
    private string $externalId;

    protected function setUp(): void
    {
        $app = $GLOBALS['callConnectorTestApplication'];
        assert($app instanceof Application);
        $container = $app->getContainer();
        $this->entityManager = $container->getByClass(EntityManager::class);
        $this->factory = $container->getByClass(InjectableFactory::class);
        $this->entityManager->getTransactionManager()->start();
        $this->factory->create(Setup::class)->ensure();
        $this->key = bin2hex(random_bytes(32));
        $this->externalId = 'api-test-' . bin2hex(random_bytes(6));

        $secret = $this->entityManager->getRDBRepository('AppSecret')
            ->where(['name' => SettingsProvider::SECRET_NAME])->findOne();
        self::assertNotNull($secret);
        $secret->set('value', $this->factory->create(Crypt::class)->encrypt($this->key));
        $this->entityManager->saveEntity($secret);
        $settings = $this->entityManager->getEntityById('Integration', SettingsProvider::INTEGRATION_ID);
        self::assertNotNull($settings);
        $settings->setMultiple(['enabled' => true, 'allowedIpAddresses' => '127.0.0.1']);
        $this->entityManager->saveEntity($settings);
    }

    protected function tearDown(): void
    {
        $this->entityManager->getTransactionManager()->rollback();
    }

    public function testPostEventAuthenticationValidationAndIdempotency(): void
    {
        $action = $this->factory->create(PostEvent::class);
        $body = json_encode(['event' => 'incoming', 'externalCallId' => $this->externalId], JSON_THROW_ON_ERROR);

        self::assertSame(401, $action->process($this->request($body, 'wrong'))->getStatusCode());
        self::assertSame(403, $action->process($this->request($body, $this->key, '192.0.2.1'))->getStatusCode());
        self::assertSame(413, $action->process($this->request(str_repeat('x', 16385), $this->key))->getStatusCode());
        self::assertSame(400, $action->process($this->request('{', $this->key))->getStatusCode());
        $invalidNumber = json_encode([
            'event' => 'incoming',
            'externalCallId' => $this->externalId,
            'callerNumber' => str_repeat('1', 40),
        ], JSON_THROW_ON_ERROR);
        self::assertSame(400, $action->process($this->request($invalidNumber, $this->key))->getStatusCode());
        $invalidCall = json_encode(['event' => 'ended', 'espoCallId' => 'nonexistent-call'], JSON_THROW_ON_ERROR);
        self::assertSame(400, $action->process($this->request($invalidCall, $this->key))->getStatusCode());

        $first = $action->process($this->request($body, $this->key));
        self::assertSame(200, $first->getStatusCode());
        $data = json_decode((string) $first->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertFalse($data['duplicate']);
        self::assertArrayHasKey('callId', $data);
        $duplicate = $action->process($this->request($body, $this->key));
        $duplicateData = json_decode((string) $duplicate->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertTrue($duplicateData['duplicate']);
        self::assertSame($data['callId'], $duplicateData['callId']);
    }

    public function testFormBodyKeyAndLookupContainNoPersonalDetails(): void
    {
        $post = $this->factory->create(PostEvent::class);
        $form = http_build_query([
            'accessKey' => $this->key,
            'event' => 'incoming',
            'externalCallId' => $this->externalId,
            'callerNumber' => 'anonymous',
        ]);
        $result = $post->process($this->request($form, null, '127.0.0.1', 'application/x-www-form-urlencoded'));
        self::assertSame(200, $result->getStatusCode());
        $eventData = json_decode((string) $result->getBody(), true, 32, JSON_THROW_ON_ERROR);
        $event = $this->entityManager->getEntityById('CallConnectorEvent', $eventData['eventId']);
        self::assertNotNull($event);
        self::assertStringNotContainsString($this->key, (string) $event->get('payload'));

        $lookup = $this->factory->create(GetLookup::class);
        $response = $lookup->process($this->request('', $this->key, '127.0.0.1', '', 'anonymous'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'ok' => true,
            'callerKnown' => false,
            'matchCount' => 0,
            'openRequestCount' => 0,
            'callsLast24h' => 0,
            'lastCallId' => '',
        ], json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR));
        self::assertSame(400, $lookup->process(
            $this->request('', $this->key, '127.0.0.1', '', str_repeat('1', 40)),
        )->getStatusCode());
    }

    public function testLookupCountsKnownCallerAndIncludesOlderLastCall(): void
    {
        $number = '7' . random_int(10000000, 99999999);
        $contact = $this->entityManager->getNewEntity('Contact');
        $contact->set('lastName', 'Synthetic caller');
        $this->entityManager->saveEntity($contact);
        $phone = $this->entityManager->getNewEntity('PhoneNumber');
        $phone->set('name', '+961' . $number);
        $this->entityManager->saveEntity($phone);
        $relation = $this->entityManager->getNewEntity('EntityPhoneNumber');
        $relation->set([
            'entityType' => 'Contact',
            'entityId' => $contact->getId(),
            'phoneNumberId' => $phone->getId(),
        ]);
        $this->entityManager->saveEntity($relation);
        $call = $this->entityManager->getNewEntity('Call');
        $call->set([
            'name' => 'Synthetic older call',
            'status' => 'Held',
            'dateStart' => gmdate('Y-m-d H:i:s', time() - 172800),
            'callConnectorCallerNormalized' => '961' . $number,
        ]);
        $this->entityManager->saveEntity($call);

        $lookup = $this->factory->create(GetLookup::class);
        $response = $lookup->process($this->request('', $this->key, '127.0.0.1', '', $number));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'ok' => true,
            'callerKnown' => true,
            'matchCount' => 1,
            'openRequestCount' => 0,
            'callsLast24h' => 0,
            'lastCallId' => $call->getId(),
        ], json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR));

        $body = json_encode([
            'event' => 'incoming',
            'externalCallId' => $this->externalId,
            'callerNumber' => '0' . $number,
        ], JSON_THROW_ON_ERROR);
        $post = $this->factory->create(PostEvent::class)->process($this->request($body, $this->key));
        self::assertSame(200, $post->getStatusCode());
        $data = json_decode((string) $post->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertTrue($data['callerKnown']);
        self::assertSame(1, $data['matchCount']);
        $created = $this->entityManager->getEntityById('Call', $data['callId']);
        self::assertNotNull($created);
        self::assertSame($contact->getId(), $created->get('parentId'));

        $response = $lookup->process($this->request('', $this->key, '127.0.0.1', '', $number));
        self::assertSame([
            'ok' => true,
            'callerKnown' => true,
            'matchCount' => 1,
            'openRequestCount' => 1,
            'callsLast24h' => 1,
            'lastCallId' => $data['callId'],
        ], json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR));
    }

    public function testDisabledIntegrationRefusesBothActions(): void
    {
        $integration = $this->entityManager->getEntityById('Integration', SettingsProvider::INTEGRATION_ID);
        self::assertNotNull($integration);
        $integration->set('enabled', false);
        $this->entityManager->saveEntity($integration);
        $request = $this->request('{"event":"incoming","externalCallId":"test"}', $this->key);

        self::assertSame(503, $this->factory->create(PostEvent::class)->process($request)->getStatusCode());
        self::assertSame(503, $this->factory->create(GetLookup::class)->process($request)->getStatusCode());
    }

    public function testConfiguredPhoneNormalizationIsSharedByEventAndLookup(): void
    {
        $integration = $this->entityManager->getEntityById('Integration', SettingsProvider::INTEGRATION_ID);
        self::assertNotNull($integration);
        $integration->setMultiple([
            'countryCallingCode' => '31',
            'trunkPrefix' => '0',
            'minNationalLength' => 6,
            'stripPrefixesRegex' => '^9(?=\\d{9,})',
        ]);
        $this->entityManager->saveEntity($integration);
        $number = '6' . random_int(10000000, 99999999);
        $body = json_encode([
            'event' => 'incoming',
            'externalCallId' => $this->externalId,
            'callerNumber' => '90' . $number,
        ], JSON_THROW_ON_ERROR);
        $response = $this->factory->create(PostEvent::class)->process($this->request($body, $this->key));
        self::assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        $call = $this->entityManager->getEntityById('Call', $data['callId']);
        self::assertNotNull($call);
        self::assertSame('31' . $number, $call->get('callConnectorCallerNormalized'));
        $response = $this->factory->create(GetLookup::class)->process(
            $this->request('', $this->key, '127.0.0.1', '', '+31' . $number),
        );
        self::assertSame(200, $response->getStatusCode());
        $lookup = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(1, $lookup['callsLast24h']);
        self::assertSame($data['callId'], $lookup['lastCallId']);

        $integration->set('stripPrefixesRegex', '[');
        $this->entityManager->saveEntity($integration);
        self::assertSame(503, $this->factory->create(PostEvent::class)->process($this->request($body, $this->key))->getStatusCode());
        self::assertSame(503, $this->factory->create(GetLookup::class)->process(
            $this->request('', $this->key, '127.0.0.1', '', '+31' . $number),
        )->getStatusCode());
    }

    public function testProcessingUsesConfiguredAssignmentAndCallDefaults(): void
    {
        $integration = $this->entityManager->getEntityById('Integration', SettingsProvider::INTEGRATION_ID);
        self::assertNotNull($integration);
        $team = $this->entityManager->getNewEntity('Team');
        $team->set('name', 'Synthetic connector team');
        $this->entityManager->saveEntity($team);
        $agent = $this->entityManager->getNewEntity('User');
        $agent->set([
            'userName' => 'api-agent-' . bin2hex(random_bytes(6)),
            'type' => 'regular',
            'isActive' => true,
        ]);
        $this->entityManager->saveEntity($agent);
        $integration->setMultiple([
            'matchEntityTypes' => [],
            'matchUserName' => false,
            'correlationWindowMinutes' => 3,
            'callNameTemplate' => 'Help line: {number}',
            'assignTeamIds' => [$team->getId()],
        ]);
        $this->entityManager->saveEntity($integration);

        $body = json_encode([
            'event' => 'answered',
            'externalCallId' => $this->externalId,
            'agentLoginId' => $agent->get('userName'),
            'callerNumber' => 'anonymous',
        ], JSON_THROW_ON_ERROR);
        $response = $this->factory->create(PostEvent::class)->process($this->request($body, $this->key));
        self::assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertContains('unknown_agent', $data['warnings']);
        $call = $this->entityManager->getEntityById('Call', $data['callId']);
        self::assertNotNull($call);
        self::assertNull($call->get('assignedUserId'));
        self::assertSame('Help line: Withheld', $call->get('name'));
        self::assertTrue($this->entityManager->getRelation($call, 'teams')->isRelated($team));
    }

    private function request(
        string $body,
        ?string $key,
        string $address = '127.0.0.1',
        string $contentType = 'application/json',
        ?string $number = null,
    ): Request {
        $request = $this->createStub(Request::class);
        $request->method('getBodyContents')->willReturn($body);
        $request->method('getHeader')->willReturnCallback(static fn (string $name): ?string => match ($name) {
            'Content-Type' => $contentType,
            'X-Call-Connector-Key' => $key,
            default => null,
        });
        $request->method('getServerParam')->willReturn($address);
        $request->method('getQueryParam')->willReturn($number);

        return $request;
    }
}
