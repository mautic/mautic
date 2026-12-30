<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Helper\DateTime;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\DateTime\DateTimeLocalization;
use Mautic\CoreBundle\Helper\DateTime\DateTimeToken;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class DateTokenHelperTest extends TestCase
{
    public const string DATE_FORMAT      = 'F j, Y';

    public const string TIME_FORMAT      = 'g:i a';

    public const string DATE_TIME_FORMAT = self::DATE_FORMAT.' '.self::TIME_FORMAT;

    public const string TIMEZONE        = 'Europe/Paris';

    public const string TIMEZONE_CUSTOM = 'America/Chicago';

    public function testGetTokens(): void
    {
        $coreParametersHelper = new class($this->createStub(ContainerInterface::class)) extends CoreParametersHelper {
            public function get(string $name, mixed $default = null): ?string
            {
                return match ($name) {
                    'default_timezone' => DateTokenHelperTest::TIMEZONE,
                    'date_format_dateonly' => DateTokenHelperTest::DATE_FORMAT,
                    'date_format_timeonly' => DateTokenHelperTest::TIME_FORMAT,
                    default => null,
                };
            }
        };

        $dateTimeLocalization = new class($this->createStub(TranslatorInterface::class)) extends DateTimeLocalization {
            public function localize(string $format): string
            {
                return $format;
            }
        };

        $dateTokenHelper = new DateTimeToken($coreParametersHelper, $dateTimeLocalization);
        foreach ($this->getContents() as $contents) {
            $content         = $contents[0];
            $expected        = $contents[1];
            $contactTimezone = $contents[2] ?? null;

            $tokens          = $dateTokenHelper->getTokens($content, $contactTimezone);
            $this->assertSame($expected, $tokens);
        }
    }

    /**
     * @return array<int, array<int, array<string, string>|string>>
     */
    public function getContents(): array
    {
        $now      = new \DateTime('now', new \DateTimeZone(self::TIMEZONE));
        $contents =  [
            [
                '<html lang="en"><head><title></title></head><body>{today}</body></html>',
                [
                    '{today}' => $now->format(self::DATE_TIME_FORMAT),
                ],
            ], [
                '<html lang="en"><head><title></title></head><body>{today|datetime}</body></html>',
                [
                    '{today|datetime}' => $now->format(self::DATE_TIME_FORMAT),
                ],
            ],
            [
                '<html lang="en"><head><title></title></head><body>{today|date}</body></html>',
                [
                    '{today|date}' => $now->format(self::DATE_FORMAT),
                ],
            ], [
                '<html lang="en"><head><title></title></head><body>{today|time}</body></html>',
                [
                    '{today|time}' => $now->format(self::TIME_FORMAT),
                ],
            ], [
                '<html lang="en"><head><title></title></head><body>{today|date} {today|time}</body></html>',
                [
                    '{today|date}' => $now->format(self::DATE_FORMAT),
                    '{today|time}' => $now->format(self::TIME_FORMAT),
                ],
            ], [
                '<html lang="en"><head><title></title></head><body>{today|'.self::DATE_TIME_FORMAT.'}</body></html>',
                [
                    '{today|'.self::DATE_TIME_FORMAT.'}' => $now->format(self::DATE_TIME_FORMAT),
                ],
            ], [
                '<html lang="en"><head><title></title></head><body>{today|'.self::DATE_TIME_FORMAT.'|+ 1 month}</body></html>',
                [
                    '{today|'.self::DATE_TIME_FORMAT.'|+ 1 month}' => (clone $now)->modify('+1 month')->format(self::DATE_TIME_FORMAT),
                ],
            ], [
                '<html lang="en"><head><title></title></head><body>{today|'.self::DATE_FORMAT.'|+1 day}</body></html>',
                [
                    '{today|'.self::DATE_FORMAT.'|+1 day}' => (clone $now)->modify('+1 day')->format(self::DATE_FORMAT),
                ],
            ], [
                '<html lang="en"><head><title></title></head><body></body></html>',
                [],
            ],
        ];

        $now        = (clone $now)->setTimezone(new \DateTimeZone(self::TIMEZONE_CUSTOM));
        $contents[] = [
            '<html lang="en"><head><title></title></head><body>{today|'.self::DATE_TIME_FORMAT.'|+1 day}</body></html>',
            [
                '{today|'.self::DATE_TIME_FORMAT.'|+1 day}' => $now->modify('+1 day')->format(self::DATE_TIME_FORMAT),
            ],
            self::TIMEZONE_CUSTOM,
        ];

        // A saved timezone that PHP doesn't know falls back to the timezone of the site
        $contents[] = [
            '<html lang="en"><head><title></title></head><body>{today|e}</body></html>',
            [
                '{today|e}' => self::TIMEZONE,
            ],
            'Mars/Olympus_Mons',
        ];

        return $contents;
    }
}
