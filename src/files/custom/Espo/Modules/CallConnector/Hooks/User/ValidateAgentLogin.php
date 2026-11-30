<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Hooks\User;

use Espo\Core\Exceptions\Conflict;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\Part\Expression;

final class ValidateAgentLogin
{
    public function __construct(private readonly EntityManager $entityManager) {}

    public function beforeSave(Entity $entity): void
    {
        $loginId = $entity->get('callConnectorAgentLoginId');

        if (!$entity->get('isActive') || !is_string($loginId) || trim($loginId) === '') {
            return;
        }

        $loginId = trim($loginId);
        $entity->set('callConnectorAgentLoginId', $loginId);

        $query = $this->entityManager
            ->getRDBRepository('User')
            ->where(['isActive' => true])
            ->where(
                Condition::equal(
                    Expression::lowerCase(Expression::column('callConnectorAgentLoginId')),
                    Expression::lowerCase(Expression::value($loginId)),
                ),
            );

        if ($entity->getId()) {
            $query = $query->where(['id!=' => $entity->getId()]);
        }

        if ($query->findOne()) {
            throw new Conflict('Another active user has this call connector agent login ID.');
        }
    }
}
