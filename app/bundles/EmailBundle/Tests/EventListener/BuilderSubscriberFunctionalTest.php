<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\EventListener;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\ListLead;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;

final class BuilderSubscriberFunctionalTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        $this->configParams['disable_trackable_urls'] = false;
        if (str_contains($this->dataSetAsString(), 'Invalid unsubscribe_text configured')) {
            $this->configParams['unsubscribe_text']  = '<a href="|some|">Unsubscribe</a> with invalid token within the href attribute.';
        }

        if (str_contains($this->dataName(), 'No unsubscribe_text configured')) {
            $this->configParams['unsubscribe_text']  = '';
        }

        parent::setUp();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dataOneTrackingLinkIsNotUsedForDifferentContacts(): iterable
    {
        yield 'Invalid unsubscribe_text configured' => ['<!DOCTYPE html><htm><body><a href="https://localhost">link</a></body></html>'];
        yield 'No unsubscribe_text configured' => ['<!DOCTYPE html><htm><body><a href="https://localhost">link</a></body></html>'];
        yield 'Invalid tag attribute for unsubscribe_url' => ['<!DOCTYPE html><htm><body><a href="https://localhost">link</a><a id="{unsubscribe_url}">unsubscribe</a></body></html>'];
    }

    #[DataProvider('dataOneTrackingLinkIsNotUsedForDifferentContacts')]
    public function testOneTrackingLinkIsNotUsedForDifferentContacts(string $content): void
    {
        $numContacts = 3;
        $segment     = $this->createSegment('Segment', 'segment');
        $leads       = $this->createContacts($numContacts, $segment);
        $email       = $this->createEmail('Email subject', $segment, $content);
        $this->em->flush();
        $this->em->clear();

        $this->sendMessages($email, $numContacts);
        $this->assertQueuedEmailCount(3);

        foreach ($this->getMailerMessages() as $message) {
            $this->assertInstanceOf(MauticMessage::class, $message);
            $clickThrough = $this->parseClickThrough($message->getHtmlBody());
            $email        = $message->getTo()[0]->getAddress();
            $this->assertSame((string) $leads[$email]->getId(), $clickThrough['lead'], '"lead" parameter within the click through should match the contact\'s ID.');
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: array{content: string, filters: mixed[]}, 2: bool, 3: bool, 4?: string}>
     */
    public static function dataUnsubscribeHeaderIsAddedWhenTheEmailHasTheLink(): iterable
    {
        $version = static fn (string $operator, string $content = '<a href="{unsubscribe_url}">Stop</a>'): array => [[
            'content' => $content,
            'filters' => [['glue' => 'and', 'field' => 'email', 'object' => 'lead', 'type' => 'email', 'operator' => $operator, 'filter' => null, 'display' => null]],
        ]];

        yield 'Default unsubscribe text' => ['{unsubscribe_text}', ['content' => '', 'filters' => []], true, true];
        yield 'Default version of a dynamic content' => ['{dynamiccontent="Footer"}', ['content' => '{unsubscribe_text}', 'filters' => []], true, true];
        yield 'Version of a dynamic content for this contact' => ['{dynamiccontent="Footer"}', ['content' => 'Footer', 'filters' => $version('!empty')], true, true];
        yield 'Version of a dynamic content for other contacts' => ['{dynamiccontent="Footer"}', ['content' => 'Footer', 'filters' => $version('empty')], false, true];
        yield 'Dynamic content in another letter case' => ['{dynamiccontent="footer"}', ['content' => '{unsubscribe_text}', 'filters' => []], true, true];
        yield 'Link in another letter case' => ['<a href="{UNSUBSCRIBE_URL}">Stop</a>', ['content' => '', 'filters' => []], true, true];
        yield 'Dynamic content without the link' => ['{dynamiccontent="Footer"}', ['content' => 'Footer', 'filters' => []], false, false];
        yield 'Dynamic content that is not in the email' => ['Text', ['content' => '{unsubscribe_text}', 'filters' => []], false, false];
        yield 'Link cut between two versions' => ['{dynamiccontent="Footer"}', ['content' => '{unsubscribe_', 'filters' => $version('empty', 'url}')], false, false];

        // The mailer replaces the blocks one after the other, so a block inside an earlier one is rendered, not the opposite
        yield 'Dynamic content inside an earlier one' => ['{dynamiccontent="Footer"}', ['content' => '{dynamiccontent="Legal"}', 'filters' => []], true, true, '{unsubscribe_text}'];
        yield 'Dynamic content inside a later one' => ['{dynamiccontent="Legal"}', ['content' => '{unsubscribe_text}', 'filters' => []], false, false, '{dynamiccontent="Footer"}'];
    }

    /**
     * @param array{content: string, filters: mixed[]} $dynamicContent
     */
    #[DataProvider('dataUnsubscribeHeaderIsAddedWhenTheEmailHasTheLink')]
    public function testUnsubscribeHeaderIsAddedWhenTheEmailHasTheLink(string $content, array $dynamicContent, bool $hasLink, bool $hasHeaders, string $legal = ''): void
    {
        $segment = $this->createSegment('Segment', 'segment');
        $this->createContacts(1, $segment);
        $email = $this->createEmail('Email subject', $segment, '<!DOCTYPE html><html><body>'.$content.'</body></html>');
        $email->setDynamicContent([
            ['tokenName' => 'Footer', ...$dynamicContent],
            ['tokenName' => 'Legal', 'content' => $legal, 'filters' => []],
        ]);
        $this->em->flush();
        $this->em->clear();

        $this->sendMessages($email, 1);

        $message = $this->getMailerMessage();
        $this->assertInstanceOf(MauticMessage::class, $message);
        $this->assertSame($hasLink, str_contains($message->getHtmlBody(), '/unsubscribe/'), 'The link in the email');
        $this->assertSame($hasHeaders, $message->getHeaders()->has('List-Unsubscribe'), 'The header for mail apps');
        $this->assertSame($hasHeaders, $message->getHeaders()->has('List-Unsubscribe-Post'));
    }

    private function createEmail(string $subject, LeadList $segment, string $emailContent): Email
    {
        $email = new Email();
        $email->setDateAdded(new \DateTime());
        $email->setName('Email name');
        $email->setSubject($subject);
        $email->setEmailType('list');
        $email->setLists([$segment]);
        $email->setTemplate('Blank');
        $email->setCustomHtml($emailContent);
        $this->em->persist($email);

        return $email;
    }

    /**
     * @return array<string, Lead>
     */
    private function createContacts(int $count, LeadList $segment): array
    {
        $contacts = [];
        for ($i = 0; $i < $count; ++$i) {
            $contact = new Lead();
            $email   = "contact-flood-{$i}@doe.com";
            $contact->setEmail($email);
            $this->em->persist($contact);

            $this->addContactToSegment($segment, $contact);
            $contacts[$email] = $contact;
        }

        return $contacts;
    }

    private function createSegment(string $name, string $alias): LeadList
    {
        $segment = new LeadList();
        $segment->setName($name);
        $segment->setPublicName($name);
        $segment->setAlias($alias);
        $this->em->persist($segment);

        return $segment;
    }

    private function addContactToSegment(LeadList $segment, Lead $lead): void
    {
        $listLead = new ListLead();
        $listLead->setLead($lead);
        $listLead->setList($segment);
        $listLead->setDateAdded(new \DateTime());

        $this->em->persist($listLead);
    }

    private function sendMessages(Email $email, int $pending): void
    {
        $this->setCsrfHeader();
        $this->client->xmlHttpRequest(
            Request::METHOD_POST,
            '/s/ajax?action=email:sendBatch',
            ['id' => $email->getId(), 'pending' => $pending],
        );

        $response = $this->client->getResponse();
        self::assertResponseIsSuccessful($response->getContent());
        $this->assertSame('{"success":1,"percent":100,"progress":['.$pending.','.$pending.'],"stats":{"sent":'.$pending.',"failed":0,"failedRecipients":[]}}', $response->getContent());
    }

    /**
     * @return mixed[]
     */
    private function parseClickThrough(string $string): array
    {
        preg_match('/<a href=\"([^\"]*)\">(.*)<\/a>/iU', $string, $match);
        parse_str(parse_url($match[1], PHP_URL_QUERY), $queryParams);

        return \Mautic\CoreBundle\Helper\Serializer::decode(base64_decode($queryParams['ct']));
    }
}
