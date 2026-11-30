<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Config;

use Espo\Entities\Integration;
use Espo\Modules\CallConnector\Tools\Auth\MachineAuthenticator;
use Espo\Modules\CallConnector\Tools\Phone\PhoneNormalizer;
use Espo\ORM\EntityManager;
use Espo\Tools\AppSecret\SecretProvider;
use RuntimeException;

final class SettingsProvider
{
    public const INTEGRATION_ID = 'CallConnector';
    public const SECRET_NAME = 'CallConnectorAccessKey';

    public function __construct(
        private readonly EntityManager $entityManager,
        private readonly SecretProvider $secretProvider,
    ) {}

    public function getAuthenticator(): MachineAuthenticator
    {
        $integration = $this->entityManager->getEntityById(Integration::ENTITY_TYPE, self::INTEGRATION_ID);

        if (!$integration instanceof Integration || !$integration->isEnabled()) {
            return new MachineAuthenticator(false, '');
        }

        $key = $this->secretProvider->get(self::SECRET_NAME);

        if ($key === null || strlen($key) < 32) {
            throw new RuntimeException('Call Connector app secret is missing or too short.');
        }

        $rawAllowList = $integration->get('allowedIpAddresses') ?? '';

        if (!is_string($rawAllowList)) {
            throw new RuntimeException('Invalid Call Connector IP allow-list.');
        }

        $allowList = preg_split('/\r\n|\r|\n/', $rawAllowList);

        if ($allowList === false) {
            throw new RuntimeException('Unable to parse Call Connector IP allow-list.');
        }

        $allowList = array_values(array_filter(
            array_map('trim', $allowList),
            static fn (string $entry): bool => $entry !== '',
        ));

        return new MachineAuthenticator(true, $key, $allowList);
    }

    public function getJobSetting(string $name): int
    {
        $limits = [
            'staleRingingMinutes' => [15, 10080],
            'staleAnsweredHours' => [4, 720],
            'eventRetentionDays' => [30, 3650],
        ];

        if (!isset($limits[$name])) {
            throw new RuntimeException('Invalid Call Connector job setting name.');
        }

        $integration = $this->entityManager->getRDBRepository(Integration::ENTITY_TYPE)
            ->where(['id' => self::INTEGRATION_ID])->findOne();

        if (!$integration instanceof Integration) {
            throw new RuntimeException('Call Connector integration is not configured.');
        }

        [$default, $maximum] = $limits[$name];
        $value = $integration->get($name) ?? $default;

        if (!is_int($value) || $value < 1 || $value > $maximum) {
            throw new RuntimeException('Invalid Call Connector job setting: ' . $name);
        }

        return $value;
    }

    public function getPhoneNormalizer(): PhoneNormalizer
    {
        $integration = $this->entityManager->getEntityById(Integration::ENTITY_TYPE, self::INTEGRATION_ID);

        if (!$integration instanceof Integration) {
            throw new RuntimeException('Call Connector integration is not configured.');
        }

        $country = $integration->get('countryCallingCode') ?? '961';
        $trunk = $integration->get('trunkPrefix') ?? '0';
        $minLength = $integration->get('minNationalLength') ?? 6;
        $rules = $integration->get('stripPrefixesRegex') ?? '';

        if (
            !is_string($country) || !is_string($trunk) || !is_int($minLength) ||
            $minLength > 30 || !is_string($rules)
        ) {
            throw new RuntimeException('Invalid Call Connector phone settings.');
        }

        $prefixes = preg_split('/\r\n|\r|\n/', $rules);

        if ($prefixes === false) {
            throw new RuntimeException('Unable to parse Call Connector phone settings.');
        }

        return new PhoneNormalizer($country, $trunk, $minLength, array_values(array_filter(
            array_map('trim', $prefixes),
            static fn (string $prefix): bool => $prefix !== '',
        )));
    }

    public function getProcessingSettings(): ProcessingSettings
    {
        $integration = $this->entityManager->getEntityById(Integration::ENTITY_TYPE, self::INTEGRATION_ID);

        if (!$integration instanceof Integration) {
            throw new RuntimeException('Call Connector integration is not configured.');
        }

        $types = $integration->get('matchEntityTypes') ?? ['Contact'];
        $matchUserName = $integration->get('matchUserName') ?? true;
        $window = $integration->get('correlationWindowMinutes') ?? 5;
        $name = $integration->get('callNameTemplate') ?? '1760 - {number}';
        $teams = $integration->get('assignTeamIds') ?? [];

        if (
            !is_array($types) || !array_is_list($types) ||
            !is_bool($matchUserName) || !is_int($window) || $window < 1 || $window > 1440 ||
            !is_string($name) || $name === '' ||
            !is_array($teams) || !array_is_list($teams)
        ) {
            throw new RuntimeException('Invalid Call Connector processing settings.');
        }

        $nameLength = preg_match_all('/./us', $name);
        $expandedLength = preg_match_all('/./us', str_replace('{number}', str_repeat('0', 32), $name));

        if ($nameLength === false || $nameLength > 180 || $expandedLength === false || $expandedLength > 249) {
            throw new RuntimeException('Invalid Call Connector call name template.');
        }

        foreach ($types as $type) {
            if (!is_string($type) || !in_array($type, ['Contact', 'Lead'], true)) {
                throw new RuntimeException('Invalid Call Connector caller entity type.');
            }
        }

        foreach ($teams as $team) {
            if (!is_string($team) || $team === '' || strlen($team) > 100) {
                throw new RuntimeException('Invalid Call Connector team ID.');
            }
        }

        return new ProcessingSettings($types, $matchUserName, $window, $name, $teams);
    }
}
