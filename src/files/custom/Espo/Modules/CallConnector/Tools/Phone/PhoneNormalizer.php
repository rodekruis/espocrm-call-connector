<?php

declare(strict_types=1);

namespace Espo\Modules\CallConnector\Tools\Phone;

use InvalidArgumentException;
use RuntimeException;

final class PhoneNormalizer
{
    /** @param list<string> $stripPrefixesRegex */
    public function __construct(
        private readonly string $countryCallingCode = '961',
        private readonly string $trunkPrefix = '0',
        private readonly int $minNationalLength = 6,
        private readonly array $stripPrefixesRegex = [],
    ) {
        if (
            !preg_match('/^[1-9][0-9]{0,2}$/D', $countryCallingCode) ||
            !preg_match('/^[0-9]*$/D', $trunkPrefix) ||
            $minNationalLength < 1
        ) {
            throw new InvalidArgumentException('Invalid phone normalization settings.');
        }

        foreach ($stripPrefixesRegex as $rule) {
            if ($rule !== '' && @preg_match('~' . str_replace('~', '\\~', $rule) . '~', '') === false) {
                throw new InvalidArgumentException('Invalid phone prefix regular expression.');
            }
        }
    }

    public function normalize(string $raw): NormalizedNumber
    {
        $number = trim($raw);

        if (
            $number === '' ||
            in_array(strtolower($number), ['anonymous', 'private', 'unknown', 'restricted', 'withheld'], true)
        ) {
            return $this->withheld();
        }

        foreach ($this->stripPrefixesRegex as $rule) {
            if ($rule === '') {
                continue;
            }

            $pattern = '~' . str_replace('~', '\\~', $rule) . '~';
            $result = preg_replace($pattern, '', $number, 1);

            if ($result === null) {
                throw new RuntimeException('Invalid phone prefix regular expression: ' . preg_last_error_msg());
            }

            $number = $result;
        }

        $international = str_starts_with($number, '+');
        $digits = preg_replace('/[^0-9]/', '', $number);

        if ($digits === null) {
            throw new RuntimeException('Unable to normalize phone number.');
        }

        if (!$international && str_starts_with($digits, '00')) {
            $international = true;
            $digits = substr($digits, 2);
        }

        $foreign = false;

        if ($international) {
            if (str_starts_with($digits, $this->countryCallingCode)) {
                $national = substr($digits, strlen($this->countryCallingCode));
            } else {
                $national = $digits;
                $foreign = true;
            }

            $e164Digits = $digits;
        } else {
            $national = $digits;

            if ($this->trunkPrefix !== '' && str_starts_with($national, $this->trunkPrefix)) {
                $national = substr($national, strlen($this->trunkPrefix));
            }

            $e164Digits = $this->countryCallingCode . $national;
        }

        if (strlen($national) < $this->minNationalLength) {
            return $this->withheld();
        }

        if (strlen($e164Digits) > 30) {
            throw new InvalidArgumentException('Normalized phone number is too long.');
        }

        $display = $foreign ? '+' . $e164Digits : '+' . $this->countryCallingCode . ' ' . $national;

        return new NormalizedNumber(false, $e164Digits, $national, $display, $foreign);
    }

    private function withheld(): NormalizedNumber
    {
        return new NormalizedNumber(true, '', '', '', false);
    }
}
