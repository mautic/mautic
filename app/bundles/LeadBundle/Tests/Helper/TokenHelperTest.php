<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Helper;

use Mautic\CoreBundle\Test\ReflectionHelper;
use Mautic\LeadBundle\Entity\LeadFieldRepository;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Helper\TokenHelper;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class TokenHelperTest extends TestCase
{
    /**
     * @var array<string, mixed>
     */
    private array $lead = [
        'firstname' => 'Bob',
        'lastname'  => 'Smith',
        'country'   => '',
        'date'      => '2000-05-05 12:45:50',
        'select'    => 'first',
        'bool'      => 1,
        'companies' => [
            [
                'companyzip' => '77008',
            ],
        ],
    ];

    protected function setUp(): void
    {
        ReflectionHelper::setStaticValue(TokenHelper::class, 'parameters', [
            'date_format_dateonly' => 'F j, Y',
            'date_format_timeonly' => 'g:i a',
        ]);

        $fields = [
            'select' => [
                'type'       => 'select',
                'properties' => 'a:1:{s:4:"list";a:2:{i:0;a:2:{s:5:"label";s:12:"First option";s:5:"value";s:5:"first";}i:1;a:2:{s:5:"label";s:13:"Second option";s:5:"value";s:6:"second";}}}',
            ],
            'bool'   => [
                'type'       => 'boolean',
                'properties' => 'a:2:{s:2:"no";s:2:"No";s:3:"yes";s:3:"Yes";}',
            ],
        ];
        $leadFieldRepository = $this->createMock(LeadFieldRepository::class);
        $leadFieldRepository
            ->method('getFields')
            ->willReturn($fields);

        ReflectionHelper::setStaticValue(LeadRepository::class, 'leadFieldRepository', $leadFieldRepository);

        parent::setUp();
    }

    public function testContactTokensAreReplaced(): void
    {
        $lead = [
            'firstname' => 'Bob',
            'lastname'  => 'Smith',
            'country'   => 'USA',
            'companies' => [
                [
                    'companyzip' => '77008',
                ],
            ],
        ];
        $token = '{contactfield=country}';

        $tokenList = TokenHelper::findLeadTokens($token, $lead);
        $this->assertEquals([$token => 'USA'], $tokenList);
    }

    public function testCompanyTokensAreReplaced(): void
    {
        $leads = [
            [
                'firstname' => 'Bob',
                'lastname'  => 'Smith',
                'companies' => [
                    [
                        'companyzip' => '77009',
                        'is_primary' => 0,
                    ],
                    [
                        'companyzip' => '77008',
                        'is_primary' => 1,
                    ],
                ],
            ],
            [
                'firstname' => 'Jane',
                'lastname'  => 'Smith',
            ],
            [
                'firstname' => 'Joey',
                'lastname'  => 'Smith',
                'companies' => [],
            ],
        ];

        $token = '{contactfield=companyzip}';

        $tokenList = TokenHelper::findLeadTokens($token, $leads[0]);
        $this->assertEquals([$token => '77008'], $tokenList);

        $tokenList = TokenHelper::findLeadTokens($token, $leads[1]);
        $this->assertEquals([$token => ''], $tokenList);

        $tokenList = TokenHelper::findLeadTokens($token, $leads[2]);
        $this->assertEquals([$token => ''], $tokenList);
    }

    public function testDefaultValueIsUsed(): void
    {
        $lead = [
            'firstname' => 'Bob',
            'lastname'  => 'Smith',
            'country'   => '',
            'companies' => [
                [
                    'companyzip' => '77008',
                ],
            ],
        ];

        $token = '{contactfield=country|USA}';

        $tokenList = TokenHelper::findLeadTokens($token, $lead);
        $this->assertEquals([$token => 'USA'], $tokenList);
    }

    public function testValueIsUrlEncoded(): void
    {
        $lead = [
            'firstname' => 'Bob',
            'lastname'  => 'Smith',
            'country'   => 'Somewhere&Else',
            'companies' => [
                [
                    'companyzip' => '77008',
                ],
            ],
        ];

        $token = '{contactfield=country|true}';

        $tokenList = TokenHelper::findLeadTokens($token, $lead);
        $this->assertEquals([$token => 'Somewhere%26Else'], $tokenList);
    }

    public function testGetValueFromTokensWhenSomeValue(): void
    {
        $token  = '{contactfield=website}';
        $tokens = [
            '{contactfield=website}' => 'https://mautic.org',
        ];
        $this->assertEquals(
            'https://mautic.org',
            TokenHelper::getValueFromTokens($tokens, $token)
        );
    }

    public function testGetValueFromTokensWhenSomeValueWithDefaultValue(): void
    {
        $token  = '{contactfield=website|ftp://default.url}';
        $tokens = [
            '{contactfield=website}' => 'https://mautic.org',
        ];
        $this->assertEquals(
            'https://mautic.org',
            TokenHelper::getValueFromTokens($tokens, $token)
        );
    }

    public function testGetValueFromTokensWhenNoValueWithDefaultValue(): void
    {
        $token  = '{contactfield=website|ftp://default.url}';
        $tokens = [
            '{contactfield=website}' => '',
        ];
        $this->assertEquals(
            'ftp://default.url',
            TokenHelper::getValueFromTokens($tokens, $token)
        );
    }

    public function testGetValueFromTokensWhenNoValueWithoutDefaultValue(): void
    {
        $token  = '{contactfield=website}';
        $tokens = [
            '{contactfield=website}' => '',
        ];
        $this->assertEquals(
            '',
            TokenHelper::getValueFromTokens($tokens, $token)
        );
    }

    public function testDateTimeFormatValue(): void
    {
        $token     = '{contactfield=date|datetime}';
        $tokenList = TokenHelper::findLeadTokens($token, $this->lead);
        $this->assertNotSame($this->lead['date'], $tokenList[$token]);
    }

    public function testDateFormatValue(): void
    {
        $token     = '{contactfield=date|date}';
        $tokenList = TokenHelper::findLeadTokens($token, $this->lead);
        $this->assertNotSame($this->lead['date'], $tokenList[$token]);
    }

    public function testTimeFormatValue(): void
    {
        $token     = '{contactfield=date|time}';
        $tokenList = TokenHelper::findLeadTokens($token, $this->lead);
        $this->assertNotSame($this->lead['date'], $tokenList[$token]);
    }

    public function testDateFormatForEmptyValue(): void
    {
        $lead         = $this->lead;
        $lead['date'] = '';

        $token     = '{contactfield=date|time}';
        $tokenList = TokenHelper::findLeadTokens($token, $lead);
        $this->assertEmpty($tokenList[$token]);
    }

    #[DataProvider('dataValidateToken')]
    public function testValidToken(string $content, bool $expected): void
    {
        $this->assertSame($expected, TokenHelper::validToken($content));
    }

    /**
     * @return iterable<mixed>
     */
    public static function dataValidateToken(): iterable
    {
        yield ['{contactfield=firstname}', true];
        yield ['{contactfield=lastname}', true];
        yield ['{contactfield}', false];
        yield ['firstname', false];
    }

    #[DataProvider('dataGetTokenFieldAlias')]
    public function testGetTokenFieldAlias(string $content, string $expected): void
    {
        $this->assertSame($expected, TokenHelper::getTokenFieldAlias($content));
    }

    /**
     * @return iterable<string[]>
     */
    public static function dataGetTokenFieldAlias(): iterable
    {
        yield ['{random}', ''];
        yield ['{contactfield=firstname}', 'firstname'];
        yield ['{contact_field=firstname}', ''];
        yield ['{contactfield=randomField}', 'randomField'];
    }

    public function testTokenDefaultsAreUsedWhenThereIsNoContact(): void
    {
        $content = 'Hi {contactfield=firstname|there}, from {contactfield=city} {contactfield=firstname|there}';

        $this->assertSame(
            [
                '{contactfield=firstname|there}' => 'there',
                '{contactfield=city}'            => '',
            ],
            TokenHelper::findLeadTokenDefaults($content)
        );
        $this->assertSame([], TokenHelper::findLeadTokenDefaults('No tokens here'));
    }

    public function testLeadTokenDefaultsDoNotShowAModifierAsText(): void
    {
        // What follows the "|" here says how to format the value, it is not a default value
        $this->assertSame(
            [
                '{contactfield=website|true}'       => '',
                '{contactfield=date_added|date}'     => '',
                '{contactfield=date_added|time}'     => '',
                '{contactfield=date_added|datetime}' => '',
                '{contactfield=country|label}'       => '',
            ],
            TokenHelper::findLeadTokenDefaults('{contactfield=website|true} {contactfield=date_added|date} {contactfield=date_added|time} {contactfield=date_added|datetime} {contactfield=country|label}')
        );
    }

    #[DataProvider('dataLabelProvider')]
    public function testLabelFormatForSelect(string $token, string|int $result): void
    {
        $lead         = $this->lead;
        $tokenList    = TokenHelper::findLeadTokens($token, $lead);
        $this->assertEquals($result, $tokenList[$token]);
    }

    /**
     * @return \Iterator<int, array<int, (int|string)>>
     */
    public static function dataLabelProvider(): \Iterator
    {
        yield ['{contactfield=select}', 'first'];
        yield ['{contactfield=select|label}', 'First option'];
        yield ['{contactfield=bool}', 1];
        yield ['{contactfield=bool|label}', 'Yes'];
    }
}
