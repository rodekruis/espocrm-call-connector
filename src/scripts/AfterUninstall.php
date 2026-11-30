<?php

declare(strict_types=1);

use Espo\Core\Container;
use Espo\ORM\EntityManager;

final class AfterUninstall
{
    public function run(Container $container): void
    {
        $entityManager = $container->getByClass(EntityManager::class);

        foreach (['CallConnectorSweepStaleCalls', 'CallConnectorCleanupEvents'] as $name) {
            $job = $entityManager->getRDBRepository('ScheduledJob')->where(['job' => $name])->findOne();

            if ($job === null) {
                continue;
            }

            $job->set('status', 'Inactive');
            $entityManager->saveEntity($job);
        }

        $integration = $entityManager->getRDBRepository('Integration')->where(['id' => 'CallConnector'])->findOne();

        if ($integration !== null) {
            $integration->set('enabled', false);
            $entityManager->saveEntity($integration);
        }
    }
}
