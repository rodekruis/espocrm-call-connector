<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Event;

use InvalidArgumentException;
use JsonException;
use LengthException;
use stdClass;

final class EventRequestParser
{
    private const MAX_BODY_BYTES = 16384;

    /** @return array<string, mixed> */
    public function parse(string $contentType, string $body): array
    {
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw new LengthException('Request body is too large.');
        }

        $type = strtolower(trim(explode(';', $contentType, 2)[0]));

        if ($type === 'application/json') {
            try {
                $decoded = json_decode($body, false, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new InvalidArgumentException('Invalid JSON body.');
            }

            if (!$decoded instanceof stdClass) {
                throw new InvalidArgumentException('JSON body must be an object.');
            }

            return get_object_vars($decoded);
        }

        if ($type === 'application/x-www-form-urlencoded') {
            parse_str($body, $data);

            return $data;
        }

        throw new InvalidArgumentException('Unsupported content type.');
    }
}
