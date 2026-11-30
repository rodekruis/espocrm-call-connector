<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Event;

use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use stdClass;

final class EventPayload
{
    private const LIMITS = [
        'event' => 16,
        'source' => 50,
        'externalCallId' => 100,
        'espoCallId' => 100,
        'callerNumber' => 50,
        'dialedNumber' => 30,
        'agentLoginId' => 100,
        'agentExtension' => 30,
        'occurredAt' => 40,
    ];

    /**
     * @param array<string, string> $data
     * @param array<string, mixed> $sanitizedPayload
     */
    private function __construct(
        public readonly string $event,
        public readonly string $source,
        public readonly string $externalCallId,
        public readonly string $espoCallId,
        public readonly string $callerNumber,
        public readonly string $dialedNumber,
        public readonly string $agentLoginId,
        public readonly string $agentExtension,
        public readonly ?DateTimeImmutable $occurredAt,
        public readonly bool $simulated,
        public readonly array $data,
        public readonly array $sanitizedPayload,
    ) {}

    /** @param array<string, mixed> $input */
    public static function fromArray(array $input): self
    {
        $fields = [];

        foreach (self::LIMITS as $field => $limit) {
            $value = $input[$field] ?? '';

            if (!is_string($value)) {
                throw new InvalidArgumentException("Invalid field: {$field}.");
            }

            $value = self::clean($value);
            self::checkLength($value, $limit, $field);
            $fields[$field] = $value;
        }

        if (!in_array($fields['event'], ['incoming', 'ringing', 'answered', 'ended'], true)) {
            throw new InvalidArgumentException('Invalid field: event.');
        }

        if ($fields['externalCallId'] === '' && $fields['espoCallId'] === '') {
            throw new InvalidArgumentException('externalCallId or espoCallId is required.');
        }

        if (
            in_array($fields['event'], ['ringing', 'answered'], true) &&
            $fields['agentLoginId'] === ''
        ) {
            throw new InvalidArgumentException('agentLoginId is required for ringing and answered.');
        }

        $occurredAt = null;

        if ($fields['occurredAt'] !== '') {
            $occurredAt = self::parseTimestamp($fields['occurredAt']);
        }

        $simulated = $input['simulated'] ?? false;

        if (is_string($simulated)) {
            $simulated = self::clean($simulated);

            $simulated = match (strtolower($simulated)) {
                '', 'false', '0' => false,
                'true', '1' => true,
                default => throw new InvalidArgumentException('Invalid field: simulated.'),
            };
        }

        if (!is_bool($simulated)) {
            throw new InvalidArgumentException('Invalid field: simulated.');
        }

        $data = $input['data'] ?? [];

        if (is_string($data)) {
            try {
                $data = json_decode($data, false, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new InvalidArgumentException('Invalid field: data.');
            }
        }

        if ($data instanceof stdClass) {
            $data = get_object_vars($data);
        }

        if (!is_array($data) || count($data) > 20 || ($data !== [] && array_is_list($data))) {
            throw new InvalidArgumentException('Invalid field: data.');
        }

        $cleanData = [];

        foreach ($data as $key => $value) {
            if (!is_string($key) || $key === '' || strtolower($key) === 'accesskey' || !is_string($value)) {
                throw new InvalidArgumentException('Invalid field: data.');
            }

            self::checkLength($key, 255, 'data');
            $value = self::clean($value);
            self::checkLength($value, 255, 'data');
            $cleanData[$key] = $value;
        }

        return new self(
            event: $fields['event'],
            source: $fields['source'],
            externalCallId: $fields['externalCallId'],
            espoCallId: $fields['espoCallId'],
            callerNumber: $fields['callerNumber'],
            dialedNumber: $fields['dialedNumber'],
            agentLoginId: $fields['agentLoginId'],
            agentExtension: $fields['agentExtension'],
            occurredAt: $occurredAt,
            simulated: $simulated,
            data: $cleanData,
            sanitizedPayload: $fields + ['simulated' => $simulated, 'data' => $cleanData],
        );
    }

    private static function clean(string $value): string
    {
        $value = trim($value);

        if (in_array(strtolower($value), ['null', 'undefined'], true) || preg_match('/^\$\{[^}]*\}$/D', $value)) {
            return '';
        }

        return $value;
    }

    private static function checkLength(string $value, int $limit, string $field): void
    {
        $length = preg_match_all('/./us', $value);

        if ($length === false || $length > $limit) {
            throw new InvalidArgumentException("Invalid field: {$field}.");
        }
    }

    private static function parseTimestamp(string $value): DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            throw new InvalidArgumentException('Invalid field: occurredAt.');
        }

        try {
            $date = new DateTimeImmutable($value);
        } catch (\Exception) {
            throw new InvalidArgumentException('Invalid field: occurredAt.');
        }

        $errors = DateTimeImmutable::getLastErrors();

        if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) {
            throw new InvalidArgumentException('Invalid field: occurredAt.');
        }

        return $date;
    }
}
