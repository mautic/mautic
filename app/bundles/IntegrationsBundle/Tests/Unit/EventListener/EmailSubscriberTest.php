<?php

declare(strict_types=1);

namespace Mautic\IntegrationsBundle\Tests\Unit\EventListener;

use Doctrine\ORM\EntityNotFoundException;
use Mautic\EmailBundle\Event\EmailSendEvent;
use Mautic\IntegrationsBundle\DTO\IntegrationObjectToken as Token;
use Mautic\IntegrationsBundle\Entity\ObjectMappingRepository;
use Mautic\IntegrationsBundle\EventListener\EmailSubscriber;
use Mautic\IntegrationsBundle\Helper\TokenParser;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class EmailSubscriberTest extends TestCase
{
    /** @var MockObject&EventDispatcherInterface */
    private MockObject $eventDispatcher;

    /** @var MockObject&ObjectMappingRepository */
    private MockObject $objectMappingRepository;

    private EmailSubscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();

        $this->eventDispatcher         = $this->createMock(EventDispatcherInterface::class);
        $this->objectMappingRepository = $this->createMock(ObjectMappingRepository::class);
        $this->subscriber              = new EmailSubscriber(
            $this->eventDispatcher,
            new TokenParser(),
            $this->objectMappingRepository
        );
    }

    public function testUnmappedContactUsesDefaultValueWithoutBrokenLink(): void
    {
        $tokenString = '{mapped-integration-object=Contact|integration=Salesforce|default=Nothing|link-text=Open|base-url=https://crm.example.com}';
        $event       = $this->createEmailSendEvent($tokenString);

        $this->objectMappingRepository->expects($this->once())
            ->method('getIntegrationObject')
            ->with('Salesforce', 'lead', 42, 'Contact')
            ->willReturn(null);

        $event->expects($this->once())
            ->method('addToken')
            ->with($tokenString, 'Nothing');

        $this->subscriber->decodeTokens($event);
    }

    public function testUnmappedContactWithoutDefaultRendersEmptyString(): void
    {
        $tokenString = '{mapped-integration-object=Contact|integration=Salesforce|link-text=Open|base-url=https://crm.example.com}';
        $event       = $this->createEmailSendEvent($tokenString);

        $this->objectMappingRepository->expects($this->once())
            ->method('getIntegrationObject')
            ->willReturn(null);

        $event->expects($this->once())
            ->method('addToken')
            ->with($tokenString, '');

        $this->subscriber->decodeTokens($event);
    }

    public function testEntityNotFoundUsesDefaultValue(): void
    {
        $tokenString = '{mapped-integration-object=Contact|integration=Salesforce|default=Nothing|link-text=Open|base-url=https://crm.example.com}';
        $event       = $this->createEmailSendEvent($tokenString);

        $this->objectMappingRepository->expects($this->once())
            ->method('getIntegrationObject')
            ->willThrowException(new EntityNotFoundException());

        $event->expects($this->once())
            ->method('addToken')
            ->with($tokenString, 'Nothing');

        $this->subscriber->decodeTokens($event);
    }

    public function testMappedContactStillBuildsLink(): void
    {
        $tokenString = '{mapped-integration-object=Contact|integration=Salesforce|default=Nothing|link-text=Open|base-url=https://crm.example.com}';
        $event       = $this->createEmailSendEvent($tokenString);

        $this->objectMappingRepository->expects($this->once())
            ->method('getIntegrationObject')
            ->willReturn(['integration_object_id' => '00Dxx0000001gER']);

        $event->expects($this->once())
            ->method('addToken')
            ->with($tokenString, '<a href="https://crm.example.com/00Dxx0000001gER" >Open</a>');

        $this->subscriber->decodeTokens($event);
    }

    /** @return MockObject&EmailSendEvent */
    private function createEmailSendEvent(string $content): MockObject
    {
        $event = $this->createMock(EmailSendEvent::class);
        $event->method('getContent')->willReturn($content);
        $event->method('getLead')->willReturn(['id' => 42]);

        return $event;
    }
}
