<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Event;

use Espo\ORM\EntityManager;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\Part\Expression;

final class AgentResolver
{
    public function __construct(
        private readonly EntityManager $entityManager,
        private readonly bool $matchUserName = true,
    ) {}

    public function resolve(string $loginId, string $extension): ?string
    {
        if ($loginId !== '') {
            $mapped = $this->find('callConnectorAgentLoginId', $loginId);

            if ($mapped !== false) {
                return $mapped;
            }

            if ($this->matchUserName) {
                $byUserName = $this->find('userName', $loginId);

                if ($byUserName !== false) {
                    return $byUserName;
                }
            }
        }

        if ($extension !== '') {
            $byExtension = $this->find('callConnectorAgentExtension', $extension);

            if ($byExtension !== false) {
                return $byExtension;
            }
        }

        return null;
    }

    /** Returns false for no match and null for an ambiguous match. */
    private function find(string $field, string $value): string|false|null
    {
        $users = $this->entityManager
            ->getRDBRepository('User')
            ->select(['id'])
            ->where(['isActive' => true, 'type' => ['regular', 'admin', 'super-admin']])
            ->where(
                Condition::equal(
                    Expression::lowerCase(Expression::column($field)),
                    Expression::lowerCase(Expression::value($value)),
                ),
            )
            ->limit(0, 2)
            ->find();

        $ids = [];

        foreach ($users as $user) {
            $ids[] = $user->getId();
        }

        return match (count($ids)) {
            0 => false,
            1 => $ids[0],
            default => null,
        };
    }
}
