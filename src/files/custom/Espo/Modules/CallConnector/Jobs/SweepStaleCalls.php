<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Jobs;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Job\JobDataLess;
use Espo\Core\Utils\Metadata;
use Espo\Modules\CallConnector\Tools\Config\SettingsProvider;
use Espo\Modules\CallConnector\Tools\Popup\PopupPublisher;
use Espo\ORM\EntityManager;
use RuntimeException;
use Throwable;

final class SweepStaleCalls implements JobDataLess
{
    public function __construct(
        private readonly EntityManager $entityManager,
        private readonly SettingsProvider $settings,
        private readonly Metadata $metadata,
        private readonly PopupPublisher $publisher,
    ) {}

    public function run(): void
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $ringingCutoff = $now->modify('-' . $this->settings->getJobSetting('staleRingingMinutes') . ' minutes')
            ->format('Y-m-d H:i:s');
        $answeredCutoff = $now->modify('-' . $this->settings->getJobSetting('staleAnsweredHours') . ' hours')
            ->format('Y-m-d H:i:s');
        $popupCutoff = $now->modify('-30 minutes')->format('Y-m-d H:i:s');
        $statuses = $this->metadata->get(['app', 'callConnector', 'statusMap']);

        if (
            !is_array($statuses) || !is_string($statuses['inProgress'] ?? null) ||
            !is_string($statuses['completed'] ?? null) || !is_string($statuses['missed'] ?? null)
        ) {
            throw new RuntimeException('Invalid Call Connector status mapping.');
        }

        $transaction = $this->entityManager->getTransactionManager();
        $transaction->start();

        try {
            $lock = $this->entityManager->getRDBRepository('Integration')
                ->where(['id' => SettingsProvider::INTEGRATION_ID])->forUpdate()->findOne();

            if ($lock === null) {
                throw new RuntimeException('Call Connector integration is not configured.');
            }

            $repository = $this->entityManager->getRDBRepository('Call');
            $common = ['callConnectorManaged' => true, 'status' => $statuses['inProgress']];
            $unanswered = $repository->where($common + [
                'callConnectorAnsweredAt' => null,
                'dateStart<' => $ringingCutoff,
            ])->order('dateStart', 'ASC')->limit(0, 100)->forUpdate()->find();

            foreach ($unanswered as $call) {
                $call->setMultiple([
                    'status' => $statuses['missed'],
                    'callConnectorMissed' => true,
                    'dateEnd' => $now->format('Y-m-d H:i:s'),
                ]);
                $this->entityManager->saveEntity($call);
            }

            $answered = $repository->where($common + [
                'callConnectorAnsweredAt<' => $answeredCutoff,
            ])->order('callConnectorAnsweredAt', 'ASC')->limit(0, 100)->forUpdate()->find();

            foreach ($answered as $call) {
                $description = $call->get('description');
                $note = 'Call closed automatically: no ended event was received.';
                $call->setMultiple([
                    'status' => $statuses['completed'],
                    'dateEnd' => $now->format('Y-m-d H:i:s'),
                    'description' => is_string($description) && $description !== '' ?
                        $description . "\n\n" . $note : $note,
                ]);
                $this->entityManager->saveEntity($call);
            }

            $events = $this->entityManager->getRDBRepository('CallConnectorEvent')
                ->where(['popupState' => 'pending', 'createdAt<' => $popupCutoff])
                ->order('createdAt', 'ASC')->limit(0, 100)->forUpdate()->find();
            $changes = [];

            foreach ($events as $event) {
                $userId = $event->get('userId');
                $callId = $event->get('callId');
                $type = $event->get('eventType');

                if (!is_string($userId) || !is_string($callId) || !is_string($type)) {
                    throw new RuntimeException('Invalid pending Call Connector popup.');
                }

                $event->set('popupState', 'dismissed');
                $this->entityManager->saveEntity($event);
                $changes[] = [
                    'userId' => $userId,
                    'eventId' => $event->getId(),
                    'callId' => $callId,
                    'eventType' => $type,
                    'state' => 'dismissed',
                ];
            }

            $transaction->commit();
        } catch (Throwable $exception) {
            $transaction->rollback();
            throw $exception;
        }

        $this->publisher->publish($changes);
    }
}
