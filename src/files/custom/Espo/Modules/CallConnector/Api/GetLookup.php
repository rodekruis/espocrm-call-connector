<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Api;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Modules\CallConnector\Tools\Auth\MachineGuard;
use Espo\Modules\CallConnector\Tools\Config\SettingsProvider;
use Espo\Modules\CallConnector\Tools\Phone\CallerMatcher;
use Espo\ORM\EntityManager;
use InvalidArgumentException;
use Throwable;

final class GetLookup implements Action
{
    public function __construct(
        private readonly MachineGuard $guard,
        private readonly SettingsProvider $settings,
        private readonly EntityManager $entityManager,
        private readonly Metadata $metadata,
        private readonly Log $log,
    ) {}

    public function process(Request $request): Response
    {
        try {
            $status = $this->guard->authenticate($request);
        } catch (Throwable $exception) {
            $this->log->error('Call Connector authentication configuration error.', ['type' => $exception::class]);

            return $this->error(503, 'unavailable');
        }

        if ($status !== 200) {
            return $this->error($status, match ($status) {
                401 => 'unauthorized',
                403 => 'forbidden_ip',
                default => 'unavailable',
            });
        }

        $raw = $request->getQueryParam('number');

        if ($raw === null || strlen($raw) > 50 || !preg_match('//u', $raw)) {
            return $this->error(400, 'invalid_number');
        }

        try {
            $normalizer = $this->settings->getPhoneNormalizer();
            $processingSettings = $this->settings->getProcessingSettings();
        } catch (Throwable $exception) {
            $this->log->error('Call Connector processing configuration error.', ['type' => $exception::class]);

            return $this->error(503, 'unavailable');
        }

        try {
            $number = $normalizer->normalize($raw);
        } catch (InvalidArgumentException) {
            return $this->error(400, 'invalid_number');
        } catch (Throwable $exception) {
            $this->log->error('Call Connector phone normalization failed.', ['type' => $exception::class]);

            return $this->error(500, 'internal_error');
        }

        try {
            $matches = (new CallerMatcher($this->entityManager, $normalizer, $processingSettings->matchEntityTypes))
                ->match($number);
            $openCount = 0;
            $recentCount = 0;
            $lastCallId = '';

            if (!$number->withheld) {
                $field = $this->metadata->get(['app', 'callConnector', 'fieldMap', 'callerNormalized']);
                $statuses = $this->metadata->get(['app', 'callConnector', 'openRequestFilter', 'status']);

                if (!is_string($field) || $field === '' || !is_array($statuses)) {
                    throw new \RuntimeException('Invalid Call Connector lookup configuration.');
                }

                $calls = $this->entityManager->getRDBRepository('Call');
                $openCount = $calls->where([$field => $number->e164Digits, 'status' => $statuses])->count();
                $since = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
                    ->modify('-24 hours')->format('Y-m-d H:i:s');
                $recent = [$field => $number->e164Digits, 'dateStart>=' => $since];
                $recentCount = $calls->where($recent)->count();
                $last = $calls->where([$field => $number->e164Digits])->order('dateStart', 'DESC')->findOne();
                $lastCallId = $last?->getId() ?? '';
            }

            return ResponseComposer::json([
                'ok' => true,
                'callerKnown' => $matches->count > 0,
                'matchCount' => $matches->count,
                'openRequestCount' => $openCount,
                'callsLast24h' => $recentCount,
                'lastCallId' => $lastCallId,
            ])->setStatus(200);
        } catch (Throwable $exception) {
            $reference = bin2hex(random_bytes(8));
            $this->log->error('Call Connector lookup failed.', [
                'reference' => $reference,
                'type' => $exception::class,
            ]);

            return ResponseComposer::json(['ok' => false, 'error' => 'internal_error', 'reference' => $reference])
                ->setStatus(500);
        }
    }

    private function error(int $status, string $error): Response
    {
        return ResponseComposer::json(['ok' => false, 'error' => $error])->setStatus($status);
    }
}
