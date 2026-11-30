<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Phone;

use Espo\Entities\PhoneNumber;
use Espo\ORM\EntityManager;
use InvalidArgumentException;

final class CallerMatcher
{
    /** @param list<string> $entityTypes */
    public function __construct(
        private readonly EntityManager $entityManager,
        private readonly PhoneNormalizer $normalizer,
        private readonly array $entityTypes = ['Contact'],
    ) {
        foreach ($entityTypes as $entityType) {
            if (!in_array($entityType, ['Contact', 'Lead', 'Account'], true)) {
                throw new InvalidArgumentException('Unsupported caller entity type.');
            }
        }
    }

    public function match(NormalizedNumber $number, ?string $entityId = null): MatchResult
    {
        if ($number->withheld || $this->entityTypes === []) {
            return new MatchResult(0, []);
        }

        $filters = [
            'phoneNumber.numeric*' => '%' . $number->national,
            'entityType' => $this->entityTypes,
            'deleted' => false,
        ];

        if ($entityId !== null) {
            $filters['entityId'] = $entityId;
        }

        $candidates = $this->entityManager
            ->getRDBRepository(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
            ->sth()
            ->select(['entityType', 'entityId', 'phoneNumberId'])
            ->join(
                'phoneNumber',
                'phoneNumber',
                ['phoneNumber.id:' => 'phoneNumberId', 'phoneNumber.deleted' => false],
            )
            ->where($filters)
            ->find();

        $seen = [];
        $records = [];
        $numberMatches = [];

        foreach ($candidates as $candidate) {
            $entityType = $candidate->get('entityType');
            $id = $candidate->get('entityId');
            $phoneId = $candidate->get('phoneNumberId');

            if (!is_string($entityType) || !is_string($id) || !is_string($phoneId)) {
                continue;
            }

            $key = $entityType . ':' . $id;

            if (isset($seen[$key])) {
                continue;
            }

            if (!array_key_exists($phoneId, $numberMatches)) {
                $phone = $this->entityManager->getEntityById(PhoneNumber::ENTITY_TYPE, $phoneId);
                $raw = $phone?->get('name');
                $numberMatches[$phoneId] = is_string($raw) &&
                    $this->normalizer->normalize($raw)->e164Digits === $number->e164Digits;
            }

            if (!$numberMatches[$phoneId]) {
                continue;
            }

            if (!$this->entityManager->getEntityById($entityType, $id)) {
                continue;
            }

            $seen[$key] = true;

            if (count($records) < 10) {
                $records[] = ['entityType' => $entityType, 'id' => $id];
            }
        }

        return new MatchResult(count($seen), $records);
    }
}
