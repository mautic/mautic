<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Helper;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Helper\MailHashHelper;
use PHPUnit\Framework\TestCase;

final class MailHashHelperTest extends TestCase
{
    private const int EMAIL_ID = 12;

    public function testForwardHashIsNotTheHashOfAnyEmailAddress(): void
    {
        $helper = $this->createHelper('secret');
        $hash   = $helper->getForwardHash(self::EMAIL_ID);

        $this->assertNotSame($helper->getEmailHash((string) self::EMAIL_ID), $hash);
        $this->assertNotSame($helper->getEmailHash('email-forward:'.self::EMAIL_ID), $hash);
        $this->assertNotSame($helper->getEmailHash('mautic.email_forward'.self::EMAIL_ID), $hash);
    }

    public function testForwardHashDependsOnTheEmailAndTheSecret(): void
    {
        $helper = $this->createHelper('secret');

        $this->assertSame($helper->getForwardHash(self::EMAIL_ID), $helper->getForwardHash(self::EMAIL_ID));
        $this->assertNotSame($helper->getForwardHash(self::EMAIL_ID), $helper->getForwardHash(self::EMAIL_ID + 1));
        $this->assertNotSame($helper->getForwardHash(self::EMAIL_ID), $this->createHelper('another secret')->getForwardHash(self::EMAIL_ID));
    }

    private function createHelper(string $secret): MailHashHelper
    {
        $parameters = $this->createStub(CoreParametersHelper::class);
        $parameters->method('get')->willReturn($secret);

        return new MailHashHelper($parameters);
    }
}
