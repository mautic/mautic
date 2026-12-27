<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Controller;

use Mautic\ChannelBundle\Entity\Message;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\LeadBundle\Entity\Lead;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;

final class EntityContactsTraitFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    private const CONTACTS_PER_PAGE = 2;

    /**
     * @param callable(self, Lead[]): string $createList
     */
    #[DataProvider('provideContactsLists')]
    public function testPageAfterTheLastOneShowsTheLastPage(callable $createList, string $sessionName): void
    {
        $listUrl = $createList($this, $this->createContacts());
        $this->em->clear();
        $this->setPageSize($listUrl, $sessionName);
        $lastPage = $this->openInPage($listUrl.'/2');

        $answer = $this->openInPage($listUrl.'/9');

        $this->assertFalse($answer['route'], 'The browser must keep its address.');
        $contactIds = $this->getContactIds($answer['newContent']);
        $this->assertCount(1, $contactIds);
        $this->assertSame($this->getContactIds($lastPage['newContent']), $contactIds);
    }

    /**
     * @return iterable<string, array{callable(self, Lead[]): string, string}>
     */
    public static function provideContactsLists(): iterable
    {
        yield 'campaign' => [static fn (self $test, array $contacts): string => $test->createCampaignList($contacts), 'campaign'];
        yield 'email' => [static fn (self $test, array $contacts): string => $test->createEmailList($contacts), 'email'];
        yield 'marketing message' => [static fn (self $test, array $contacts): string => $test->createMessageList($contacts), 'message.all'];
    }

    public function testRedirectToTheLastPageUsesThePageSizeOfTheContactsList(): void
    {
        $listUrl = $this->createEmailList($this->createContacts());
        $this->em->clear();
        $this->setPageSize($listUrl, 'email');
        $this->client->followRedirects(false);

        $this->client->request(Request::METHOD_GET, $listUrl.'/9');

        self::assertResponseRedirects($listUrl.'/2');
    }

    public function testPageOfTheContactsListIsNotThePageOfTheEmailsList(): void
    {
        $listUrl = $this->createEmailList($this->createContacts());
        $this->em->clear();
        $this->setPageSize($listUrl, 'email');
        $this->client->request(Request::METHOD_GET, '/s/emails/1');
        $this->client->request(Request::METHOD_GET, $listUrl.'/2');
        $this->client->followRedirects(false);

        $this->client->request(Request::METHOD_GET, '/s/emails/view/999999');

        self::assertResponseRedirects('/s/emails/1');
    }

    /**
     * @return Lead[]
     */
    private function createContacts(): array
    {
        $contacts = [$this->createLead('Anna'), $this->createLead('Bea'), $this->createLead('Carl')];
        $this->em->flush();

        return $contacts;
    }

    /**
     * @param Lead[] $contacts
     */
    private function createCampaignList(array $contacts): string
    {
        $campaign = $this->createCampaign('Campaign');
        foreach ($contacts as $contact) {
            $this->addContactToCampaign($contact, $campaign);
        }
        $this->em->flush();

        return '/s/campaigns/view/'.$campaign->getId().'/contact';
    }

    /**
     * @param Lead[] $contacts
     */
    private function createEmailList(array $contacts): string
    {
        $email = new Email();
        $email->setName('Email');
        $email->setSubject('Email');
        $email->setEmailType('template');
        $this->em->persist($email);
        foreach ($contacts as $contact) {
            $stat = new Stat();
            $stat->setEmail($email);
            $stat->setLead($contact);
            $stat->setEmailAddress('contact@example.com');
            $stat->setDateSent(new \DateTime());
            $this->em->persist($stat);
        }
        $this->em->flush();

        return '/s/emails/view/'.$email->getId().'/contact';
    }

    /**
     * @param Lead[] $contacts
     */
    private function createMessageList(array $contacts): string
    {
        $message = new Message();
        $message->setName('Message');
        $this->em->persist($message);
        $campaign = $this->createCampaign('Campaign');
        $this->em->flush();
        $event = $this->createEvent('Send message', $campaign, 'message.send', 'action');
        $event->setChannel('channel.message');
        $event->setChannelId($message->getId());
        foreach ($contacts as $contact) {
            $this->createCampaignLeadEventLog($contact, $event, $campaign);
        }
        $this->em->flush();

        return '/s/messages/contacts/'.$message->getId().'/all';
    }

    private function setPageSize(string $listUrl, string $sessionName): void
    {
        $this->client->request(Request::METHOD_POST, $listUrl.'?name='.$sessionName.'.contact&limit='.self::CONTACTS_PER_PAGE);
        self::assertResponseIsSuccessful();
    }

    /**
     * @return array<string, mixed>
     */
    private function openInPage(string $url): array
    {
        $this->client->xmlHttpRequest(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return int[]
     */
    private function getContactIds(string $content): array
    {
        preg_match_all('#/s/contacts/view/(\d+)#', $content, $matches);

        return array_values(array_unique(array_map(intval(...), $matches[1])));
    }
}
