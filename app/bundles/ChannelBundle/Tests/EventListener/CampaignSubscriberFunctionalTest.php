<?php

declare(strict_types=1);

namespace Mautic\ChannelBundle\Tests\EventListener;

use Doctrine\ORM\Exception\EntityManagerClosed;
use Doctrine\Persistence\ManagerRegistry;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\CampaignBundle\Executioner\ScheduledExecutioner;
use Mautic\ChannelBundle\Entity\Channel;
use Mautic\ChannelBundle\Entity\Message;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Stat;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class CampaignSubscriberFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    public function testNextRunsFindTheContactWhoseEmailClosesEntityManager(): void
    {
        $campaign = $this->createCampaignWithMarketingMessage(['Anna', 'Bea', 'Carl']);
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(EmailEvents::ON_CAMPAIGN_BATCH_ACTION, function (PendingEvent $event): void {
            foreach ($event->getPending() as $log) {
                if ('Bea' === $log->getLead()->getFirstname()) {
                    $this->em->close();

                    throw new \RuntimeException('Made up');
                }
            }
        }, 9999);

        foreach ([
            ['Anna' => 'due', 'Bea' => 'due', 'Carl' => 'due'],
            ['Anna' => 'sent', 'Bea' => 'retried later', 'Carl' => 'due'],
        ] as $expectedStates) {
            try {
                $this->runCampaign($campaign);
                $this->fail('The run must stop.');
            } catch (EntityManagerClosed) {
            }

            self::getContainer()->get(ManagerRegistry::class)->resetManager();
            $this->assertSame($expectedStates, $this->getStates());
        }

        $this->runCampaign($campaign);

        $this->assertOnlyBeaHasNoEmail();
    }

    /**
     * The contacts whose channel gave no result wait like after a failed action. Then each of them gets the message alone.
     */
    public function testLaterRunFindsTheContactWithAnErrorInTheChannel(): void
    {
        $campaign = $this->createCampaignWithMarketingMessage(['Anna', 'Bea', 'Carl']);
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(EmailEvents::ON_CAMPAIGN_BATCH_ACTION, static function (PendingEvent $event): void {
            foreach ($event->getPending() as $log) {
                if ('Bea' === $log->getLead()->getFirstname()) {
                    throw new \RuntimeException('Made up');
                }
            }
        }, 9999);

        for ($runNumber = 1; $runNumber <= 2; ++$runNumber) {
            $this->runCampaign($campaign);
            $this->assertSame(['Anna' => 'retried later', 'Bea' => 'retried later', 'Carl' => 'retried later'], $this->getStates());
        }

        $this->connection->executeStatement('UPDATE '.$this->em->getClassMetadata(LeadEventLog::class)->getTableName().' SET trigger_date = ?', ['2020-01-01 00:00:00']);
        $this->runCampaign($campaign);

        $this->assertOnlyBeaHasNoEmail();
    }

    private function assertOnlyBeaHasNoEmail(): void
    {
        $this->assertSame(['Anna' => 'sent', 'Bea' => 'retried later', 'Carl' => 'sent'], $this->getStates());
        $this->assertSame(['Anna', 'Carl'], array_map(
            static fn (Stat $stat): string => $stat->getLead()->getFirstname(),
            $this->em->getRepository(Stat::class)->findBy([], ['lead' => 'ASC'])
        ));
    }

    /**
     * @param string[] $contactNames
     */
    private function createCampaignWithMarketingMessage(array $contactNames): Campaign
    {
        $email = $this->createEmail('Email');
        $email->setEmailType('template');
        $email->setCustomHtml('<html><body>Hello</body></html>');
        $this->em->flush();

        $channel = new Channel();
        $channel->setChannel('email');
        $channel->setChannelId($email->getId());
        $channel->setIsEnabled(true);

        $message = new Message();
        $message->setName('Marketing message');
        $message->addChannel($channel);
        $this->em->persist($message);
        $this->em->flush();

        $campaign = $this->createCampaign('Campaign');
        $this->createEvent('Send', $campaign, 'message.send', 'action', ['marketingMessage' => $message->getId()]);
        foreach ($contactNames as $name) {
            $this->addContactToCampaign($this->createLead($name, '', $name.'@example.com'), $campaign);
            $this->em->flush();
        }

        return $campaign;
    }

    private function runCampaign(Campaign $campaign): void
    {
        $this->em->clear();
        self::getContainer()->get(ScheduledExecutioner::class)->reset();
        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);
    }

    /**
     * @return array<string, string> the state of the marketing message by the first name of the contact
     */
    private function getStates(): array
    {
        $this->em->clear();
        $states = [];
        foreach ($this->em->getRepository(LeadEventLog::class)->findBy([], ['lead' => 'ASC']) as $log) {
            $states[$log->getLead()->getFirstname()] = match (true) {
                !$log->getIsScheduled()                  => 'sent',
                $log->getTriggerDate() > new \DateTime() => 'retried later',
                default                                  => 'due',
            };
        }

        return $states;
    }
}
