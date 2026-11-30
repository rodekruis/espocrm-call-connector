<?php

declare(strict_types=1);

namespace tests\integration\Espo\Modules\CallConnector;

use Espo\Core\Application;
use Espo\Modules\CallConnector\Tools\Phone\CallerMatcher;
use Espo\Modules\CallConnector\Tools\Phone\PhoneNormalizer;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

final class CallerMatcherTest extends TestCase
{
    private EntityManager $entityManager;

    protected function setUp(): void
    {
        $app = $GLOBALS['callConnectorTestApplication'];
        assert($app instanceof Application);
        $this->entityManager = $app->getContainer()->getByClass(EntityManager::class);
        $this->entityManager->getTransactionManager()->start();
    }

    protected function tearDown(): void
    {
        $this->entityManager->getTransactionManager()->rollback();
    }

    public function testMatchesMixedFormatsWithoutDuplicatesOrForeignMatches(): void
    {
        $national = '7' . random_int(10000000, 99999999);
        $first = $this->createContact();
        $second = $this->createContact();
        $foreign = $this->createContact();
        $deleted = $this->createContact();

        $this->linkNumber($first, '+961' . $national);
        $this->linkNumber($first, '0' . $national);
        $this->linkNumber($second, '0' . $national);
        $this->linkNumber($foreign, '+31' . $national);
        $this->linkNumber($deleted, '0' . $national);
        $this->entityManager->removeEntity($deleted);

        $normalizer = new PhoneNormalizer();
        $matcher = new CallerMatcher($this->entityManager, $normalizer);
        $result = $matcher->match($normalizer->normalize($national));

        self::assertSame(2, $result->count);
        $ids = array_column($result->records, 'id');
        self::assertContains($first->getId(), $ids);
        self::assertContains($second->getId(), $ids);
        self::assertNotContains($foreign->getId(), $ids);
        self::assertNotContains($deleted->getId(), $ids);
        self::assertSame(0, $matcher->match($normalizer->normalize('anonymous'))->count);
    }

    public function testCountsAllMatchesButLimitsReturnedIds(): void
    {
        $national = '8' . random_int(10000000, 99999999);

        for ($i = 0; $i < 12; $i++) {
            $this->linkNumber($this->createContact(), '+961' . $national);
        }

        $normalizer = new PhoneNormalizer();
        $result = (new CallerMatcher($this->entityManager, $normalizer))->match($normalizer->normalize($national));

        self::assertSame(12, $result->count);
        self::assertCount(10, $result->records);
    }

    private function createContact(): \Espo\ORM\Entity
    {
        $contact = $this->entityManager->getNewEntity('Contact');
        $contact->set('lastName', 'Synthetic caller');
        $this->entityManager->saveEntity($contact);

        return $contact;
    }

    private function linkNumber(\Espo\ORM\Entity $contact, string $raw): void
    {
        $phone = $this->entityManager->getRDBRepository('PhoneNumber')->where(['name' => $raw])->findOne();

        if (!$phone) {
            $phone = $this->entityManager->getNewEntity('PhoneNumber');
            $phone->set('name', $raw);
            $this->entityManager->saveEntity($phone);
        }

        $relation = $this->entityManager->getNewEntity('EntityPhoneNumber');
        $relation->set([
            'entityType' => 'Contact',
            'entityId' => $contact->getId(),
            'phoneNumberId' => $phone->getId(),
        ]);
        $this->entityManager->saveEntity($relation);
    }
}
