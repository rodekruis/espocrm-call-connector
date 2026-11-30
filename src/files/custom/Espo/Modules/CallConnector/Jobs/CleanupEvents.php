<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Jobs;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Job\JobDataLess;
use Espo\Modules\CallConnector\Tools\Config\SettingsProvider;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\SelectBuilder;
use RuntimeException;
use Throwable;

final class CleanupEvents implements JobDataLess
{
    public function __construct(
        private readonly EntityManager $entityManager,
        private readonly SettingsProvider $settings,
    ) {}

    public function run(): void
    {
        $cutoff = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('-' . $this->settings->getJobSetting('eventRetentionDays') . ' days')
            ->format('Y-m-d H:i:s');
        $repository = $this->entityManager->getRDBRepository('CallConnectorEvent');

        do {
            $transaction = $this->entityManager->getTransactionManager();
            $transaction->start();

            try {
                $lock = $this->entityManager->getRDBRepository('Integration')
                    ->where(['id' => SettingsProvider::INTEGRATION_ID])->forUpdate()->findOne();

                if ($lock === null) {
                    throw new RuntimeException('Call Connector integration is not configured.');
                }

                $query = SelectBuilder::create()->from('CallConnectorEvent')->withDeleted()->build();
                $events = $repository->clone($query)->where(['createdAt<' => $cutoff])
                    ->order('createdAt', 'ASC')->limit(0, 500)->forUpdate()->find();
                $count = 0;

                foreach ($events as $event) {
                    $repository->deleteFromDb($event->getId());
                    $count++;
                }

                $transaction->commit();
            } catch (Throwable $exception) {
                $transaction->rollback();
                throw $exception;
            }
        } while ($count === 500);
    }
}
