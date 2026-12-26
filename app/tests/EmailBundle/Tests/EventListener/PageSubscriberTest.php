<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\EventListener;

use Mautic\CampaignBundle\Executioner\RealTimeExecutioner;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\EventListener\PageSubscriber;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\PageBundle\Entity\Hit;
use Mautic\PageBundle\Entity\Redirect;
use Mautic\PageBundle\Event\PageHitEvent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class PageSubscriberTest extends TestCase
{
    public function testStatIsMarkedAsReadWhenHitHasNoSourceId(): void
    {
        $email = $this->createStub(Email::class);
        $email->method('getId')->willReturn(12);

        $lead = new Lead();
        $lead->setId(34);

        $hit = new Hit();
        $hit->setRedirect(new Redirect());
        $hit->setEmail($email);
        $hit->setLead($lead);

        $stat = new Stat();

        $emailModel = $this->createMock(EmailModel::class);
        $emailModel->expects($this->once())
            ->method('getEmailStati')
            ->with(12, 34)
            ->willReturn([$stat]);
        $emailModel->expects($this->once())
            ->method('hitEmail')
            ->willReturnCallback(static function (Stat $stat): void {
                $stat->setIsRead(true);
            });

        $pageSubscriber = new PageSubscriber($emailModel, $this->createStub(RealTimeExecutioner::class), new RequestStack());
        $pageSubscriber->onPageHit(new PageHitEvent($hit, new Request(), 200));

        $this->assertTrue($stat->isRead());
    }
}
