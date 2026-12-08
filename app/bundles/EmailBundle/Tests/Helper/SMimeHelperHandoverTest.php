<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Helper;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\EncryptionHelper;
use Mautic\CoreBundle\Helper\Filesystem;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\Helper\SMimeHelper;
use Mautic\EmailBundle\Mailer\Handover\EmailHandoverMarker;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class SMimeHelperHandoverTest extends TestCase
{
    public function testUnsignedMessageKeepsTheHandoverHeader(): void
    {
        $parameters = $this->createStub(CoreParametersHelper::class);
        $parameters->method('get')->willReturn(false);

        $helper = new SMimeHelper(
            $parameters,
            $this->createStub(Filesystem::class),
            $this->createStub(EncryptionHelper::class),
            $this->createStub(LoggerInterface::class),
            new EmailHandoverMarker($this->createStub(StatRepository::class)),
        );

        $message = new MauticMessage();
        $message->addMetadata('a@example.com', ['hashId' => 'hash-a']);
        $message->updateLeadIdHash('hash-b');

        $prepared = $helper->signContent($message);

        $header = $prepared->getHeaders()->get(EmailHandoverMarker::HASH_HEADER);
        $this->assertNotNull($header);
        $this->assertSame('hash-a hash-b', $header->getBody());
    }
}
