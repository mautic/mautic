<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\EmailBundle\Tests\Helper\Transport\BatchTransport;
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

    private const OWNER = 'Admin User <admin@yoursite.com>';

    protected function setUp(): void
    {
        $this->configParams = array_merge($this->configParams, $this->providedData()[0]);

        parent::setUp();
    }

    /**
     * @param array<string, string>      $configParams
     * @param array<string, string|bool> $emailSettings
     * @param array<string, string>      $expectedSenders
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
     * @param array<string, string>      $configParams
     * @param array<string, string|bool> $emailSettings
     * @param array<string, string>      $expectedSenders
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
     * The third contact has an owner.
     *
     * @return iterable<string, array{array<string, string>, array<string, string|bool>, array<string, string>}>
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
     * @param array<string, string|bool> $emailSettings
     */
    private function sendEmailToThreeContacts(array $emailSettings): void
    {
        $segment = $this->createSegment('three-contacts', []);
        foreach (['One', 'Two', 'Three'] as $firstName) {
            $contact = $this->createLead($firstName, '', strtolower($firstName).'@example.com');
            $this->createListLead($segment, $contact);
        }
        $contact->setOwner($this->em->getRepository(User::class)->findOneBy(['email' => 'admin@yoursite.com']));

        $email = $this->createEmail('Email to three contacts');
        $email->setEmailType('list');
        $email->setCustomHtml('Content');
        $email->setPublishUp(new \DateTime('-1 day'));
        $email->setContinueSending(true);
        $email->setReplyToAddress('reply@example.com');
        $email->setFromAddress($emailSettings['fromAddress'] ?? null);
        $email->setFromName($emailSettings['fromName'] ?? null);
        $email->setUseOwnerAsMailer($emailSettings['useOwnerAsMailer'] ?? false);
        $email->addList($segment);
        $this->em->flush();

        [$sentCount, $failedCount] = self::getContainer()->get(EmailModel::class)->sendEmailToLists($email, [$segment]);
        $this->assertSame([3, 0], [$sentCount, $failedCount]);
    }
}
