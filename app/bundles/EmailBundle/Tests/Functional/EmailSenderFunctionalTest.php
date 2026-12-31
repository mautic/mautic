<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\EmailBundle\Tests\Helper\Transport\BatchTransport;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Tests\Traits\LeadFieldTestTrait;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mime\Email as MimeEmail;

/**
 * Checks the sender that each contact gets from the settings of the email and of the system.
 */
final class EmailSenderFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;
    use LeadFieldTestTrait;

    private const OWNER = 'Admin User <admin@yoursite.com>';

    private const OWNERS_OF_ALL_CONTACTS = ['One' => 'admin@yoursite.com', 'Two' => 'sales@yoursite.com', 'Three' => 'admin@yoursite.com'];

    /**
     * The custom field of a data set with "senderEmail" adds a column, which a rollback cannot undo.
     */
    protected function setUp(): void
    {
        [$configParams, $emailSettings] = $this->providedData();
        $this->configParams             = array_merge($this->configParams, $configParams);
        $this->useCleanupRollback       = !array_key_exists('senderEmail', $emailSettings);

        parent::setUp();
    }

    /**
     * @param array<string, string>           $configParams
     * @param array<string, string|bool|null> $emailSettings
     * @param array<string, string>           $expectedSenders
     */
    #[DataProvider('provideSenders')]
    public function testEachContactGetsTheRightSenderInSingleEmails(array $configParams, array $emailSettings, array $expectedSenders): void
    {
        $this->sendEmailToThreeContacts($emailSettings);

        $senders = [];
        foreach (self::getMailerMessages() as $message) {
            $this->assertInstanceOf(MimeEmail::class, $message);
            $sender                                       = $message->getFrom()[0];
            $senders[$message->getTo()[0]->getAddress()] = trim($sender->getName().' <'.$sender->getAddress().'>');
        }

        ksort($senders);
        $this->assertSame($expectedSenders, $senders);
    }

    /**
     * @param array<string, string>           $configParams
     * @param array<string, string|bool|null> $emailSettings
     * @param array<string, string>           $expectedSenders
     */
    #[DataProvider('provideSenders')]
    public function testEachContactGetsTheRightSenderInBatches(array $configParams, array $emailSettings, array $expectedSenders): void
    {
        $transport = new BatchTransport(false, 1);
        self::getContainer()->set('mailer.mailer', new Mailer($transport));

        $this->sendEmailToThreeContacts($emailSettings);

        $senders = [];
        foreach ($transport->getMetadatas() as $number => $metadata) {
            $sender = trim($transport->getFromNames()[$number].' <'.$transport->getFromAddresses()[$number].'>');
            $senders += array_fill_keys(array_keys($metadata), $sender);
        }

        ksort($senders);
        $this->assertSame($expectedSenders, $senders);
    }

    /**
     * @param array<string, string>           $configParams
     * @param array<string, string|bool|null> $emailSettings
     * @param array<string, string[]>         $expectedReplies
     */
    #[DataProvider('provideReplies')]
    public function testRepliesAndSignatureStayWithTheOwnerInSingleEmails(array $configParams, array $emailSettings, array $expectedReplies): void
    {
        $this->sendEmailToThreeContacts($emailSettings, self::OWNERS_OF_ALL_CONTACTS);

        $replies = [];
        foreach (self::getMailerMessages() as $message) {
            $this->assertInstanceOf(MimeEmail::class, $message);
            $replies[$message->getTo()[0]->getAddress()] = [
                $message->getFrom()[0]->getAddress(),
                $message->getReplyTo()[0]->getAddress(),
                trim(strip_tags((string) $message->getHtmlBody())),
            ];
        }

        ksort($replies);
        $this->assertSame($expectedReplies, $replies);
    }

    /**
     * Contacts with the same sender and reply-to address go out in one message.
     *
     * @param array<string, string>           $configParams
     * @param array<string, string|bool|null> $emailSettings
     * @param array<string, string[]>         $expectedReplies
     */
    #[DataProvider('provideReplies')]
    public function testRepliesAndSignatureStayWithTheOwnerInBatches(array $configParams, array $emailSettings, array $expectedReplies): void
    {
        $transport = new BatchTransport(false, 10);
        self::getContainer()->set('mailer.mailer', new Mailer($transport));

        $this->sendEmailToThreeContacts($emailSettings, self::OWNERS_OF_ALL_CONTACTS);

        $replies = [];
        foreach ($transport->getMetadatas() as $number => $metadata) {
            foreach ($metadata as $address => $contact) {
                $replies[$address] = [
                    $transport->getFromAddresses()[$number],
                    $transport->getReplyToAddresses()[$number],
                    $contact['tokens']['{signature}'],
                ];
            }
        }

        ksort($replies);
        $this->assertSame($expectedReplies, $replies);
        $this->assertCount(count(array_unique(array_column($expectedReplies, 1))), $transport->getMetadatas());
    }

    /**
     * All contacts have the same "senderEmail" in their custom email field, and the second one has another owner.
     *
     * @return iterable<string, array{array<string, string>, array<string, string|bool|null>, array<string, string[]>}>
     */
    public static function provideReplies(): iterable
    {
        $system      = ['mailer_from_email' => 'system@example.com', 'mailer_from_name' => 'System'];
        $fromAddress = '{contactfield=sender_email|info@example.com}';

        yield 'no reply-to address in the email' => [
            $system,
            ['fromAddress' => $fromAddress, 'senderEmail' => 'shared@example.com', 'fromName' => 'Sender', 'replyToAddress' => null, 'useOwnerAsMailer' => true],
            [
                'one@example.com'   => ['shared@example.com', 'admin@yoursite.com', 'Signature of Admin'],
                'three@example.com' => ['shared@example.com', 'admin@yoursite.com', 'Signature of Admin'],
                'two@example.com'   => ['shared@example.com', 'sales@yoursite.com', 'Signature of Sales'],
            ],
        ];
        yield 'a reply-to address in the email' => [
            $system,
            ['fromAddress' => $fromAddress, 'senderEmail' => 'shared@example.com', 'fromName' => 'Sender', 'useOwnerAsMailer' => true],
            [
                'one@example.com'   => ['shared@example.com', 'reply@example.com', 'Signature of Admin'],
                'three@example.com' => ['shared@example.com', 'reply@example.com', 'Signature of Admin'],
                'two@example.com'   => ['shared@example.com', 'reply@example.com', 'Signature of Sales'],
            ],
        ];
        yield 'a field whose value is no email address' => [
            $system,
            ['fromAddress' => $fromAddress, 'senderEmail' => 'no address', 'fromName' => 'Sender', 'replyToAddress' => null, 'useOwnerAsMailer' => true],
            [
                'one@example.com'   => ['admin@yoursite.com', 'admin@yoursite.com', 'Signature of Admin'],
                'three@example.com' => ['admin@yoursite.com', 'admin@yoursite.com', 'Signature of Admin'],
                'two@example.com'   => ['sales@yoursite.com', 'sales@yoursite.com', 'Signature of Sales'],
            ],
        ];
    }

    /**
     * The third contact has an owner.
     *
     * @return iterable<string, array{array<string, string>, array<string, string|bool|null>, array<string, string>}>
     */
    public static function provideSenders(): iterable
    {
        $system          = ['mailer_from_email' => 'system@example.com', 'mailer_from_name' => 'System'];
        $systemWithField = ['mailer_from_email' => 'system@example.com', 'mailer_from_name' => '{contactfield=firstname|System}'];

        yield 'fields in the name and the address' => [
            $system,
            ['fromAddress' => '{contactfield=email|info@example.com}', 'fromName' => '{contactfield=firstname}'],
            ['one@example.com' => 'One <one@example.com>', 'three@example.com' => 'Three <three@example.com>', 'two@example.com' => 'Two <two@example.com>'],
        ];
        yield 'a field in the address comes before the owner' => [
            $system,
            ['fromAddress' => '{contactfield=email|info@example.com}', 'fromName' => 'Sender', 'useOwnerAsMailer' => true],
            ['one@example.com' => 'Sender <one@example.com>', 'three@example.com' => 'Sender <three@example.com>', 'two@example.com' => 'Sender <two@example.com>'],
        ];
        yield 'the owner comes before the default of a field in the address' => [
            $system,
            ['fromAddress' => '{contactfield=sender_email|info@example.com}', 'senderEmail' => null, 'fromName' => 'Sender', 'useOwnerAsMailer' => true],
            ['one@example.com' => 'Sender <info@example.com>', 'three@example.com' => self::OWNER, 'two@example.com' => 'Sender <info@example.com>'],
        ];
        yield 'the owner or the system sender replaces a field whose value is no email address' => [
            $system,
            ['fromAddress' => '{contactfield=sender_email|info@example.com}', 'senderEmail' => 'no address', 'fromName' => 'Sender', 'useOwnerAsMailer' => true],
            ['one@example.com' => 'System <system@example.com>', 'three@example.com' => self::OWNER, 'two@example.com' => 'System <system@example.com>'],
        ];
        yield 'the system sender replaces a field whose value is no email address' => [
            $system,
            ['fromAddress' => '{contactfield=sender_email|info@example.com}', 'senderEmail' => 'no address', 'fromName' => 'Sender'],
            ['one@example.com' => 'System <system@example.com>', 'three@example.com' => 'System <system@example.com>', 'two@example.com' => 'System <system@example.com>'],
        ];
        yield 'the owner comes before a field in the name' => [
            $system,
            ['fromAddress' => 'sender@example.com', 'fromName' => '{contactfield=firstname}', 'useOwnerAsMailer' => true],
            ['one@example.com' => 'One <sender@example.com>', 'three@example.com' => self::OWNER, 'two@example.com' => 'Two <sender@example.com>'],
        ];
        yield 'only a name in the email' => [
            $system,
            ['fromName' => 'Sender'],
            ['one@example.com' => 'Sender <system@example.com>', 'three@example.com' => 'Sender <system@example.com>', 'two@example.com' => 'Sender <system@example.com>'],
        ];
        yield 'only an address in the email' => [
            $systemWithField,
            ['fromAddress' => 'sender@example.com'],
            ['one@example.com' => 'One <sender@example.com>', 'three@example.com' => 'Three <sender@example.com>', 'two@example.com' => 'Two <sender@example.com>'],
        ];
        yield 'a field in the system sender' => [
            $systemWithField,
            [],
            ['one@example.com' => 'One <system@example.com>', 'three@example.com' => 'Three <system@example.com>', 'two@example.com' => 'Two <system@example.com>'],
        ];
        yield 'the owner comes before the fields in the system sender' => [
            ['mailer_from_email' => '{contactfield=email|info@example.com}', 'mailer_from_name' => '{contactfield=firstname}'],
            ['useOwnerAsMailer' => true],
            ['one@example.com' => 'One <one@example.com>', 'three@example.com' => self::OWNER, 'two@example.com' => 'Two <two@example.com>'],
        ];
        yield 'the sender of the email comes before a field in the system sender' => [
            $systemWithField,
            ['fromAddress' => 'sender@example.com', 'fromName' => 'Sender'],
            ['one@example.com' => 'Sender <sender@example.com>', 'three@example.com' => 'Sender <sender@example.com>', 'two@example.com' => 'Sender <sender@example.com>'],
        ];
        yield 'a field without a value in the email' => [
            $systemWithField,
            ['fromAddress' => 'sender@example.com', 'fromName' => '{contactfield=city}'],
            ['one@example.com' => 'One <sender@example.com>', 'three@example.com' => 'Three <sender@example.com>', 'two@example.com' => 'Two <sender@example.com>'],
        ];
        yield 'a field without a value in the system sender' => [
            ['mailer_from_email' => 'system@example.com', 'mailer_from_name' => '{contactfield=city}'],
            [],
            ['one@example.com' => '<system@example.com>', 'three@example.com' => '<system@example.com>', 'two@example.com' => '<system@example.com>'],
        ];
    }

    /**
     * @param array<string, string|bool|null> $emailSettings "senderEmail" is the value of the custom email field of every contact
     * @param array<string, string>           $ownerEmails   by the first name of the contact
     */
    private function sendEmailToThreeContacts(array $emailSettings, array $ownerEmails = ['Three' => 'admin@yoursite.com']): void
    {
        if (array_key_exists('senderEmail', $emailSettings)) {
            $this->createField(['alias' => 'sender_email', 'type' => 'email']);
        }

        $segment = $this->createSegment('three-contacts', []);
        foreach (['One', 'Two', 'Three'] as $firstName) {
            $contact = $this->createLead($firstName, '', strtolower($firstName).'@example.com');
            $this->createListLead($segment, $contact);

            if (isset($ownerEmails[$firstName])) {
                $owner = $this->em->getRepository(User::class)->findOneBy(['email' => $ownerEmails[$firstName]]);
                $this->assertInstanceOf(User::class, $owner);
                $owner->setSignature('Signature of '.$owner->getFirstName());
                $this->em->persist($owner);
                $contact->setOwner($owner);
            }

            if (isset($emailSettings['senderEmail'])) {
                $contact->addUpdatedField('sender_email', $emailSettings['senderEmail']);
                $this->em->getRepository(Lead::class)->saveEntity($contact);
            }
        }

        $email = $this->createEmail('Email to three contacts');
        $email->setEmailType('list');
        $email->setCustomHtml('{signature}');
        $email->setPublishUp(new \DateTime('-1 day'));
        $email->setContinueSending(true);
        $email->setReplyToAddress(array_key_exists('replyToAddress', $emailSettings) ? $emailSettings['replyToAddress'] : 'reply@example.com');
        $email->setFromAddress($emailSettings['fromAddress'] ?? null);
        $email->setFromName($emailSettings['fromName'] ?? null);
        $email->setUseOwnerAsMailer($emailSettings['useOwnerAsMailer'] ?? false);
        $email->addList($segment);
        $this->em->flush();

        [$sentCount, $failedCount] = self::getContainer()->get(EmailModel::class)->sendEmailToLists($email, [$segment]);
        $this->assertSame([3, 0], [$sentCount, $failedCount]);
    }
}
