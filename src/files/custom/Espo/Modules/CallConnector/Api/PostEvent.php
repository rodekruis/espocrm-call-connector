<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Api;

use DateTimeImmutable;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Utils\Log;
use Espo\Modules\CallConnector\Tools\Auth\MachineGuard;
use Espo\Modules\CallConnector\Tools\Config\SettingsProvider;
use Espo\Modules\CallConnector\Tools\Event\EventPayload;
use Espo\Modules\CallConnector\Tools\Event\EventProcessor;
use Espo\Modules\CallConnector\Tools\Event\EventRequestParser;
use Espo\Modules\CallConnector\Tools\Event\InvalidCallId;
use InvalidArgumentException;
use LengthException;
use Throwable;

final class PostEvent implements Action
{
    public function __construct(
        private readonly MachineGuard $guard,
        private readonly EventRequestParser $parser,
        private readonly EventProcessor $processor,
        private readonly SettingsProvider $settings,
        private readonly Log $log,
    ) {}

    public function process(Request $request): Response
    {
        try {
            $input = $this->parser->parse($request->getHeader('Content-Type') ?? '', $request->getBodyContents() ?? '');
        } catch (LengthException) {
            return $this->error(413, 'body_too_large');
        } catch (InvalidArgumentException) {
            return $this->error(400, 'invalid_body');
        }

        try {
            $bodyKey = $input['accessKey'] ?? null;
            $status = $this->guard->authenticate($request, is_string($bodyKey) ? $bodyKey : null);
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

        try {
            $normalizer = $this->settings->getPhoneNormalizer();
            $processingSettings = $this->settings->getProcessingSettings();
        } catch (Throwable $exception) {
            $this->log->error('Call Connector processing configuration error.', ['type' => $exception::class]);

            return $this->error(503, 'unavailable');
        }

        try {
            $event = EventPayload::fromArray($input);
            $normalizer->normalize($event->callerNumber);
        } catch (InvalidArgumentException $exception) {
            return ResponseComposer::json(['ok' => false, 'error' => $exception->getMessage()])->setStatus(400);
        } catch (Throwable $exception) {
            $this->log->error('Call Connector phone normalization failed.', ['type' => $exception::class]);

            return $this->error(500, 'internal_error');
        }

        try {
            $result = $this->processor->process($event, new DateTimeImmutable('now'), $normalizer, $processingSettings);
        } catch (InvalidCallId $exception) {
            return ResponseComposer::json(['ok' => false, 'error' => $exception->getMessage()])->setStatus(400);
        } catch (Throwable $exception) {
            $reference = bin2hex(random_bytes(8));
            $this->log->error('Call Connector processing failed.', [
                'reference' => $reference,
                'type' => $exception::class,
            ]);

            return ResponseComposer::json(['ok' => false, 'error' => 'internal_error', 'reference' => $reference])
                ->setStatus(500);
        }

        return ResponseComposer::json([
            'ok' => true,
            'eventId' => $result->eventId,
            'callId' => $result->callId,
            'duplicate' => $result->duplicate,
            'callerKnown' => $result->matchCount > 0,
            'matchCount' => $result->matchCount,
            'warnings' => $result->warnings,
        ])->setStatus(200);
    }

    private function error(int $status, string $error): Response
    {
        return ResponseComposer::json(['ok' => false, 'error' => $error])->setStatus($status);
    }
}
