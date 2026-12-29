<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Tests\Functional\State;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use Mautic\PageBundle\Entity\Page;
use PHPUnit\Framework\Attributes\DataProvider;

final class DateAndAuthorProcessorTest extends MauticMysqlTestCase
{
    private const OLD_CREATION_DATE = '2026-01-02T03:04:05+00:00';

    private const OLD_CHANGE_DATE = '2026-02-03T04:05:06+00:00';

    public function testPostSetsTheDatesAndTheAuthor(): void
    {
        $startTime = time();

        $this->sendRequest('POST', '/api/v2/emails', ['name' => 'Email', 'subject' => 'Subject']);

        $email = $this->em->getRepository(Email::class)->findOneBy(['name' => 'Email']);
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame(1, $email->getCreatedBy());
        $this->assertSame('Admin User', $email->getCreatedByUser());
        $this->assertGreaterThanOrEqual($startTime, $email->getDateAdded()?->getTimestamp());
        $this->assertSame(1, $email->getModifiedBy());
        $this->assertSame('Admin User', $email->getModifiedByUser());
        $this->assertGreaterThanOrEqual($startTime, $email->getDateModified()?->getTimestamp());
    }

    public function testPostKeepsTheDatesOfTheRequest(): void
    {
        $this->sendRequest('POST', '/api/v2/pages', [
            'title'        => 'Page',
            'alias'        => 'page',
            'dateAdded'    => self::OLD_CREATION_DATE,
            'dateModified' => self::OLD_CHANGE_DATE,
        ]);

        $page = $this->em->getRepository(Page::class)->findOneBy(['alias' => 'page']);
        $this->assertInstanceOf(Page::class, $page);
        $this->assertSame(1, $page->getCreatedBy());
        $this->assertSame(self::OLD_CREATION_DATE, $this->formatDate($page->getDateAdded()));
        $this->assertSame(self::OLD_CHANGE_DATE, $this->formatDate($page->getDateModified()));
    }

    public function testPatchSetsWhoChangedTheEmailAndWhen(): void
    {
        $email = new Email();
        $email->setName('Email');
        $email->setSubject('Subject');
        $this->saveWithOldDates($email);
        $startTime = time();

        $this->sendRequest('PATCH', '/api/v2/emails/'.$email->getId(), ['name' => 'New name'], 'application/merge-patch+json');

        $storedEmail = $this->em->find(Email::class, $email->getId());
        $this->assertInstanceOf(Email::class, $storedEmail);
        $this->assertSame('New name', $storedEmail->getName());
        $this->assertSame(2, $storedEmail->getCreatedBy());
        $this->assertSame('Sales User', $storedEmail->getCreatedByUser());
        $this->assertSame(self::OLD_CREATION_DATE, $this->formatDate($storedEmail->getDateAdded()));
        $this->assertSame(1, $storedEmail->getModifiedBy());
        $this->assertSame('Admin User', $storedEmail->getModifiedByUser());
        $this->assertGreaterThanOrEqual($startTime, $storedEmail->getDateModified()?->getTimestamp());
    }

    /**
     * A client can send a record back as it read it, with the old date in it.
     *
     * @param array<string, string> $fields
     */
    #[DataProvider('provideChangesOfAPage')]
    public function testChangeOfAPageSetsWhoChangedItAndWhen(string $method, array $fields, string $contentType): void
    {
        $page = $this->createPage();
        $this->saveWithOldDates($page);
        $startTime = time();

        $this->sendRequest($method, '/api/v2/pages/'.$page->getId(), $fields, $contentType);

        $storedPage = $this->em->find(Page::class, $page->getId());
        $this->assertInstanceOf(Page::class, $storedPage);
        $this->assertSame('New title', $storedPage->getTitle());
        $this->assertSame(1, $storedPage->getModifiedBy());
        $this->assertSame('Admin User', $storedPage->getModifiedByUser());
        $this->assertGreaterThanOrEqual($startTime, $storedPage->getDateModified()?->getTimestamp());
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string}>
     */
    public static function provideChangesOfAPage(): iterable
    {
        $fields = ['title' => 'New title', 'alias' => 'page'];

        yield 'PATCH without the date' => ['PATCH', $fields, 'application/merge-patch+json'];
        yield 'PATCH with the stored date' => ['PATCH', $fields + ['dateModified' => self::OLD_CHANGE_DATE], 'application/merge-patch+json'];
        yield 'PUT without the date' => ['PUT', $fields, 'application/ld+json'];
        yield 'PUT with the stored date' => ['PUT', $fields + ['dateModified' => self::OLD_CHANGE_DATE], 'application/ld+json'];
    }

    #[DataProvider('provideMethodsThatChange')]
    public function testANewDateInTheRequestStays(string $method, string $contentType): void
    {
        $page = $this->createPage();
        $this->saveWithOldDates($page);

        $this->sendRequest($method, '/api/v2/pages/'.$page->getId(), [
            'title'        => 'New title',
            'alias'        => 'page',
            'dateModified' => '2026-03-04T05:06:07+00:00',
        ], $contentType);

        $storedPage = $this->em->find(Page::class, $page->getId());
        $this->assertInstanceOf(Page::class, $storedPage);
        $this->assertSame('2026-03-04T05:06:07+00:00', $this->formatDate($storedPage->getDateModified()));
        $this->assertSame(1, $storedPage->getModifiedBy());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideMethodsThatChange(): iterable
    {
        yield 'PATCH' => ['PATCH', 'application/merge-patch+json'];
        yield 'PUT' => ['PUT', 'application/ld+json'];
    }

    private function createPage(): Page
    {
        $page = new Page();
        $page->setTitle('Page');
        $page->setAlias('page');

        return $page;
    }

    /**
     * Save an entity that somebody else created and changed before.
     */
    private function saveWithOldDates(Email|Page $entity): void
    {
        $entity->setDateAdded(new \DateTime(self::OLD_CREATION_DATE));
        $entity->setCreatedBy(2);
        $entity->setCreatedByUser('Sales User');
        $entity->setDateModified(new \DateTime(self::OLD_CHANGE_DATE));
        $entity->setModifiedBy(2);
        $entity->setModifiedByUser('Sales User');
        $this->em->persist($entity);
        $this->em->flush();
        $this->em->clear();
    }

    private function formatDate(?\DateTimeInterface $date): string
    {
        $this->assertInstanceOf(\DateTimeInterface::class, $date);

        return \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone('UTC'))->format('c');
    }

    /**
     * @param array<string, string> $fields
     */
    private function sendRequest(string $method, string $uri, array $fields, string $contentType = 'application/ld+json'): void
    {
        $this->client->request(
            $method,
            $uri,
            [],
            [],
            ['CONTENT_TYPE' => $contentType, 'HTTP_ACCEPT' => 'application/ld+json'],
            json_encode($fields, JSON_THROW_ON_ERROR)
        );

        $this->assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->em->clear();
    }
}
