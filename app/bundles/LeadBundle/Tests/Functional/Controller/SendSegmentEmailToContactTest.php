<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\EmailRepository;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\ListLead;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

final class SendSegmentEmailToContactTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        $this->configParams['minify_email_html'] = str_contains($this->name(), 'Minified');

        parent::setUp();
    }

    public function testTheTemplateListOffersTriggeredAndSegmentEmails(): void
    {
        $contact        = $this->createContact();
        $triggeredEmail = $this->createEmail('Offer triggered', 'template');
        $segmentEmail   = $this->createEmail('Offer segment', 'list');
        $this->em->flush();

        $templateField = $this->getEmailForm($contact)->filter('#lead_quickemail_templates');
        $offeredIds    = $templateField->filter('option')->each(fn (Crawler $option): string => (string) $option->attr('value'));
        $this->assertContains((string) $triggeredEmail->getId(), $offeredIds);
        $this->assertContains((string) $segmentEmail->getId(), $offeredIds);

        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/ajax?action='.$templateField->attr('data-chosen-lookup').'&searchKey=email&email=Offer');
        $this->assertResponseIsSuccessful();
        $foundEmails = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)[0]['items'];
        $this->assertEqualsCanonicalizing([$triggeredEmail->getId(), $segmentEmail->getId()], array_keys($foundEmails));
    }

    public function testASegmentEmailIsSentWithoutChangingTheStoredEmail(): void
    {
        $contact = $this->createContact();
        $segment = $this->createSegmentWithContact($contact);
        $email   = $this->createEmail('Newsletter', 'list');
        $email->addList($segment);
        $email->setFromAddress('stored@example.com');
        $email->setFromName('Stored name');
        $email->setBccAddress('stored-bcc@example.com');
        $email->setPlainText('Stored plain text');
        $this->em->flush();

        $emailRepository = $this->getService(EmailRepository::class);
        $this->assertSame(1, (int) $emailRepository->getEmailPendingLeads($email->getId(), null, null, true));

        $this->client->xmlHttpRequest(Request::METHOD_GET, "/s/ajax?action=lead:getEmailTemplate&template={$email->getId()}");
        $templateContent = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Newsletter', $templateContent['subject']);
        $this->assertStringContainsString('Stored body', (string) $templateContent['body']);

        $form = $this->getEmailForm($contact)->filter('form')->form();
        $form->setValues([
            'lead_quickemail[fromname]'       => 'Changed name',
            'lead_quickemail[from]'           => 'changed@example.com',
            'lead_quickemail[replyToAddress]' => 'changed-reply@example.com',
            'lead_quickemail[subject]'        => 'Changed subject',
            'lead_quickemail[body]'           => '<html><body>Changed body</body></html>',
            'lead_quickemail[list]'           => 0,
            'lead_quickemail[templates]'      => $email->getId(),
        ]);
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $this->assertQueuedEmailCount(1);
        $message = $this->getMailerMessage();
        $this->assertInstanceOf(\Symfony\Component\Mime\Email::class, $message);
        $this->assertSame('Changed subject', $message->getSubject());
        $this->assertSame('changed@example.com', $message->getFrom()[0]->getAddress());
        $this->assertStringContainsString('Changed body', (string) $message->getHtmlBody());
        $this->assertSame('Changed body', trim((string) $message->getTextBody()));
        $this->assertSame([], $message->getBcc(), 'The BCC address is meant for the send to the segment.');

        $this->em->clear();
        $this->assertCount(1, $this->getService(StatRepository::class)->findBy(['email' => $email->getId(), 'lead' => $contact->getId()]));
        $this->assertSame(0, (int) $emailRepository->getEmailPendingLeads($email->getId(), null, null, true));

        $storedEmail = $emailRepository->find($email->getId());
        $this->assertInstanceOf(Email::class, $storedEmail);
        $this->assertSame('Newsletter', $storedEmail->getSubject());
        $this->assertSame('<html><body>Stored body</body></html>', $storedEmail->getCustomHtml());
        $this->assertSame('stored@example.com', $storedEmail->getFromAddress());
        $this->assertSame('Stored name', $storedEmail->getFromName());
        $this->assertSame('stored-bcc@example.com', $storedEmail->getBccAddress());
        $this->assertSame('Stored plain text', $storedEmail->getPlainText());
        $this->assertNull($storedEmail->getReplyToAddress());
        $this->assertFalse($storedEmail->getSendToDnc());
    }

    public function testAStoredPlainTextIsSentWhenTheBodyIsNotEdited(): void
    {
        $this->assertStoredPlainTextIsSentWithTheStoredBody();
    }

    public function testAStoredPlainTextIsSentWhenTheBodyIsOnlyMinified(): void
    {
        $this->assertStoredPlainTextIsSentWithTheStoredBody();
    }

    public function testAStoredPlainTextIsSentWhenOnlyTheSpaceBetweenTagsIsRemoved(): void
    {
        $message = $this->sendStoredEmail(static fn (string $body): string => str_replace("\n    ", '', $body));

        $this->assertSame('Stored plain text', trim((string) $message->getTextBody()));
    }

    public function testAStoredPlainTextIsSentWhenTheSpaceAroundLinksShownAsBlocksIsRemoved(): void
    {
        $message = $this->sendStoredEmail(static fn (string $body): string => (string) preg_replace('/>\s+</', '><', $body));

        $this->assertStringContainsString('First link</a><a style="display: block">Second link</a><strong>', (string) $message->getHtmlBody());
        $this->assertSame('Stored plain text', trim((string) $message->getTextBody()));
    }

    public function testThePlainTextFollowsAnEditedLineBreakInPreformattedText(): void
    {
        $message = $this->sendStoredEmail(static fn (string $body): string => str_replace("Pay 100\nUSD", 'Pay 100 USD', $body));

        $this->assertStringContainsString('<pre>Pay 100 USD</pre>', (string) $message->getHtmlBody());
        $this->assertStringNotContainsString('Stored plain text', (string) $message->getTextBody());
        $this->assertMatchesRegularExpression('/Pay\s100\sUSD/u', (string) $message->getTextBody());
    }

    public function testThePlainTextFollowsASpaceAddedInsideAnInlineElement(): void
    {
        $message = $this->sendStoredEmail(static fn (string $body): string => str_replace('<span>any</span>one', '<span>any </span>one', $body));

        $this->assertStringContainsString('<span>any </span>one', (string) $message->getHtmlBody());
        $this->assertStringNotContainsString('Stored plain text', (string) $message->getTextBody());
        $this->assertMatchesRegularExpression('/any\sone/u', (string) $message->getTextBody());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideLinkAttributes(): iterable
    {
        yield 'no style' => ['', false];
        yield 'block' => ['style="color: red; display: block"', true];
        yield 'block, in upper case and single quotes' => ["STYLE='DISPLAY:BLOCK'", true];
        yield 'block, without quotes' => ['style=display:block', true];
        yield 'block, then inline' => ['style="display: block; display: inline"', false];
        yield 'block, then the default' => ['style="display: block; display: initial"', false];
        yield 'block, then an unknown value' => ['style="display: block; display: made-up"', true];
        yield 'important block, then inline' => ['style="display: block !important; display: inline"', true];
        yield 'important inline, then block' => ['style="display: inline !important; display: block"', false];
        yield 'block in a comment' => ['style="/* display: block; */ color: red"', false];
        yield 'block in another attribute' => ['style="color: red" title="display: block"', false];
        yield 'block in an attribute with a similar name' => ['data-style="display: block"', false];
        yield 'a style as the text of another attribute' => ['title=" style=display:block"', false];
        yield 'block in a second style attribute' => ['style="display: inline" style="display: block"', false];
    }

    /**
     * A space at the edge of a link splits a word only when the link is shown in the line. A link shown as a block is apart already.
     */
    #[DataProvider('provideLinkAttributes')]
    public function testASpaceAtTheEdgeOfALinkOnlySplitsAWordInTheLine(string $attributes, bool $isShownAsBlock): void
    {
        $email = new Email();
        $email->setCustomHtml("<p>some<a {$attributes}>thing</a></p>");
        $email->setPlainText('Stored plain text');

        $isOutdated = self::getContainer()->get(EmailModel::class)->isPlainTextOutdated($email, "<p>some<a {$attributes}> thing</a></p>");

        $this->assertSame(!$isShownAsBlock, $isOutdated);
    }

    private function assertStoredPlainTextIsSentWithTheStoredBody(): void
    {
        $message = $this->sendStoredEmail(static fn (string $body): string => $body);

        $this->assertStringContainsString('Stored body', (string) $message->getHtmlBody());
        $this->assertSame('Stored plain text', trim((string) $message->getTextBody()));
    }

    /**
     * Sends an email that has a stored plain text to a contact. The body goes from the template endpoint through the given edit, with the line breaks of a browser's form.
     *
     * @param \Closure(string): string $editBody
     */
    private function sendStoredEmail(\Closure $editBody): \Symfony\Component\Mime\Email
    {
        $contact = $this->createContact();
        $email   = $this->createEmail('Newsletter', 'list');
        $email->setCustomHtml("<html>\n    <body>\n        <p>Stored body</p>\n        <p>Open to <span>any</span>one</p>\n        <a style=\"display:block\">First link</a>\n        <a style=\"display: block\">Second link</a>\n        <strong>After the links</strong>\n        <pre>Pay 100\nUSD</pre>\n    </body>\n</html>");
        $email->setPlainText('Stored plain text');
        $this->em->flush();

        $this->client->xmlHttpRequest(Request::METHOD_GET, "/s/ajax?action=lead:getEmailTemplate&template={$email->getId()}");
        $templateContent = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->em->clear();

        $form = $this->getEmailForm($contact)->filter('form')->form();
        $form->setValues([
            'lead_quickemail[from]'      => 'sender@example.com',
            'lead_quickemail[subject]'   => 'Changed subject',
            'lead_quickemail[body]'      => str_replace("\n", "\r\n", $editBody((string) $templateContent['body'])),
            'lead_quickemail[list]'      => 0,
            'lead_quickemail[templates]' => $email->getId(),
        ]);
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $message = $this->getMailerMessage();
        $this->assertInstanceOf(\Symfony\Component\Mime\Email::class, $message);

        return $message;
    }

    public function testTheSegmentEmailStaysPickedAfterAnError(): void
    {
        $contact = $this->createContact();
        $email   = $this->createEmail('Newsletter', 'list');
        $this->em->flush();

        $form = $this->getEmailForm($contact)->filter('form')->form();
        $form->setValues([
            'lead_quickemail[from]'      => '',
            'lead_quickemail[subject]'   => 'Subject',
            'lead_quickemail[body]'      => '<html><body>Body</body></html>',
            'lead_quickemail[templates]' => $email->getId(),
        ]);
        $this->client->submit($form);

        $this->assertQueuedEmailCount(0);
        $pickedEmail = $this->getFormFromResponse()->filter('#lead_quickemail_templates option[selected]');
        $this->assertSame((string) $email->getId(), $pickedEmail->attr('value'));
        $this->assertStringContainsString('Newsletter', $pickedEmail->text());
    }

    private function getEmailForm(Lead $contact): Crawler
    {
        $this->client->request(Request::METHOD_GET, "/s/contacts/email/{$contact->getId()}");

        return $this->getFormFromResponse();
    }

    private function getFormFromResponse(): Crawler
    {
        $this->assertResponseIsSuccessful();
        $content = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['newContent'];

        return new Crawler($content, $this->client->getInternalRequest()->getUri());
    }

    private function createContact(): Lead
    {
        $contact = new Lead();
        $contact->setEmail('john@example.com');
        $contact->setFirstname('John');
        $this->em->persist($contact);

        return $contact;
    }

    private function createEmail(string $name, string $emailType): Email
    {
        $email = new Email();
        $email->setName($name);
        $email->setSubject($name);
        $email->setEmailType($emailType);
        $email->setCustomHtml('<html><body>Stored body</body></html>');
        $this->em->persist($email);

        return $email;
    }

    private function createSegmentWithContact(Lead $contact): LeadList
    {
        $segment = new LeadList();
        $segment->setName('Segment');
        $segment->setPublicName('Segment');
        $segment->setAlias('segment');
        $this->em->persist($segment);

        $member = new ListLead();
        $member->setList($segment);
        $member->setLead($contact);
        $member->setDateAdded(new \DateTime());
        $this->em->persist($member);

        return $segment;
    }
}
