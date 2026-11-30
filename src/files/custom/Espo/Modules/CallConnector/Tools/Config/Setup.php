<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Config;

use Espo\Core\Utils\Crypt;
use Espo\ORM\EntityManager;

final class Setup
{
    public function __construct(
        private readonly EntityManager $entityManager,
        private readonly Crypt $crypt,
    ) {}

    public function ensure(): void
    {
        $secret = $this->entityManager->getRDBRepository('AppSecret')
            ->where(['name' => SettingsProvider::SECRET_NAME])
            ->findOne();

        if ($secret === null) {
            $secret = $this->entityManager->getNewEntity('AppSecret');
            $secret->setMultiple([
                'name' => SettingsProvider::SECRET_NAME,
                'value' => $this->crypt->encrypt(bin2hex(random_bytes(32))),
            ]);
            $this->entityManager->saveEntity($secret);
        }

        $integration = $this->entityManager->getRDBRepository('Integration')
            ->where(['id' => SettingsProvider::INTEGRATION_ID])
            ->findOne();

        if ($integration === null) {
            $integration = $this->entityManager->getNewEntity('Integration');
            $integration->setMultiple([
                'id' => SettingsProvider::INTEGRATION_ID,
                'enabled' => false,
                'allowedIpAddresses' => '',
            ]);
            $this->entityManager->saveEntity($integration);
        }

        foreach ([
            'CallConnectorSweepStaleCalls' => ['Call Connector: sweep stale calls', '*/5 * * * *'],
            'CallConnectorCleanupEvents' => ['Call Connector: clean up events', '15 2 * * *'],
        ] as $job => [$name, $scheduling]) {
            $scheduled = $this->entityManager->getRDBRepository('ScheduledJob')->where(['job' => $job])->findOne();

            if ($scheduled !== null) {
                continue;
            }

            $scheduled = $this->entityManager->getNewEntity('ScheduledJob');
            $scheduled->setMultiple([
                'job' => $job,
                'name' => $name,
                'status' => 'Active',
                'scheduling' => $scheduling,
            ]);
            $this->entityManager->saveEntity($scheduled);
        }
    }
}
