<?php

declare(strict_types=1);

namespace tests\unit\Espo\Modules\CallConnector;

use Espo\Modules\CallConnector\Tools\Phone\PhoneNormalizer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhoneNormalizerTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, bool}> */
    public static function numberCases(): iterable
    {
        yield 'international' => ['+961 3 123 456', '9613123456', '3123456', false];
        yield 'international 00' => ['00961-3-123456', '9613123456', '3123456', false];
        yield 'national trunk' => ['03123456', '9613123456', '3123456', false];
        yield 'national' => ['3123456', '9613123456', '3123456', false];
        yield 'mobile international' => ['+96171123456', '96171123456', '71123456', false];
        yield 'mobile national' => ['71 123 456', '96171123456', '71123456', false];
        yield 'landline' => ['01 234567', '9611234567', '1234567', false];
        yield 'foreign' => ['+31 6 12345678', '31612345678', '31612345678', true];
    }

    #[DataProvider('numberCases')]
    public function testNormalizesNumbers(string $raw, string $e164, string $national, bool $foreign): void
    {
        $result = (new PhoneNormalizer())->normalize($raw);

        self::assertFalse($result->withheld);
        self::assertSame($e164, $result->e164Digits);
        self::assertSame($national, $result->national);
        self::assertSame($foreign, $result->foreign);
    }

    public function testWithheldAndShortNumbersAreNotMatched(): void
    {
        $normalizer = new PhoneNormalizer();

        foreach (['', ' anonymous ', 'PRIVATE', 'unknown', 'restricted', 'withheld', '1001'] as $raw) {
            $result = $normalizer->normalize($raw);
            self::assertTrue($result->withheld);
            self::assertSame('', $result->e164Digits);
        }
    }

    public function testAppliesConfiguredOutsideLinePrefix(): void
    {
        $normalizer = new PhoneNormalizer(stripPrefixesRegex: ['^9(?=\\d{8,})']);

        self::assertSame('9613123456', $normalizer->normalize('903123456')->e164Digits);
    }

    public function testRejectsInvalidSettingsAndOverlongNumbers(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new PhoneNormalizer())->normalize(str_repeat('1', 31));
    }

    public function testRejectsInvalidCountryCode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PhoneNormalizer(countryCallingCode: '+961');
    }
}
