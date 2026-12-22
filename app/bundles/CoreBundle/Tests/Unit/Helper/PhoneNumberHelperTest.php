<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Helper;

use libphonenumber\PhoneNumberFormat;
use Mautic\CoreBundle\Helper\PhoneNumberHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhoneNumberHelperTest extends TestCase
{
    /**
     * Plugins may pass the integer values used by libphonenumber 8, also when version 9 is installed.
     */
    #[DataProvider('formatProvider')]
    public function testFormatAcceptsIntegerAndLibraryConstant(int $integerFormat, int|PhoneNumberFormat $libraryFormat, string $expected): void
    {
        $helper = new PhoneNumberHelper();

        $this->assertSame($expected, $helper->format('2025550123', $integerFormat));
        $this->assertSame($expected, $helper->format('2025550123', $libraryFormat));
    }

    /**
     * @return iterable<string, array{int, int|PhoneNumberFormat, string}>
     */
    public static function formatProvider(): iterable
    {
        yield 'E164' => [0, PhoneNumberFormat::E164, '+12025550123'];
        yield 'international' => [1, PhoneNumberFormat::INTERNATIONAL, '+1 202-555-0123'];
        yield 'national' => [2, PhoneNumberFormat::NATIONAL, '(202) 555-0123'];
        yield 'RFC3966' => [3, PhoneNumberFormat::RFC3966, 'tel:+1-202-555-0123'];
    }
}
