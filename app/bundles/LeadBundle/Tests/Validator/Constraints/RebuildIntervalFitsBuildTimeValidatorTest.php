<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Validator\Constraints;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\LeadListRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class RebuildIntervalFitsBuildTimeValidatorTest extends MauticMysqlTestCase
{
    #[DataProvider('acceptedIntervalProvider')]
    public function testTheIntervalIsAccepted(?float $buildSeconds, ?int $storedMinutes, ?int $newMinutes): void
    {
        $segment = $this->createChangedSegment($buildSeconds, $storedMinutes, $newMinutes);

        $this->assertCount(0, $this->getService(ValidatorInterface::class)->validate($segment));
    }

    /**
     * @return iterable<string, array{?float, ?int, ?int}>
     */
    public static function acceptedIntervalProvider(): iterable
    {
        yield 'never built' => [null, null, 15];
        yield 'a tenth of the interval' => [90.0, null, 15];
        yield 'no interval' => [9000.0, 60, null];
        yield 'longer than the stored interval, still too short' => [600.0, 30, 60];
        yield 'unchanged on a segment that became slow' => [600.0, 30, 30];
        yield 'the longest interval on the slowest segment' => [86400.0, null, 1440];
    }

    #[DataProvider('rejectedIntervalProvider')]
    public function testTheIntervalIsRejected(float $buildSeconds, ?int $storedMinutes, int $newMinutes, string $message): void
    {
        $segment = $this->createChangedSegment($buildSeconds, $storedMinutes, $newMinutes);

        $violations = $this->getService(ValidatorInterface::class)->validate($segment);

        $this->assertCount(1, $violations);
        $this->assertSame('rebuildIntervalMinutes', $violations[0]->getPropertyPath());
        $this->assertSame($message, (string) $violations[0]->getMessage());
    }

    /**
     * @return iterable<string, array{float, ?int, int, string}>
     */
    public static function rejectedIntervalProvider(): iterable
    {
        yield 'just over a tenth of the interval' => [90.1, null, 15, 'The last rebuild of this segment took 90 seconds. Use an interval of 16 minutes or more.'];
        yield 'shorter than the stored interval' => [600.0, 120, 60, 'The last rebuild of this segment took 600 seconds. Use an interval of 100 minutes or more.'];
        yield 'slower than the longest interval allows' => [86400.0, null, 1439, 'The last rebuild of this segment took 86400 seconds. Use an interval of 1440 minutes or more.'];
    }

    public function testTheApiRejectsAnIntervalTooShortForTheSegment(): void
    {
        $segment = $this->createSegment(600.0, null);
        $this->em->persist($segment);
        $this->em->flush();
        $this->em->clear();

        $this->client->request(Request::METHOD_PATCH, "/api/segments/{$segment->getId()}/edit", ['rebuildIntervalMinutes' => 30]);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertStringContainsString('Use an interval of 100 minutes or more.', (string) $this->client->getResponse()->getContent());

        $this->em->clear();
        $storedSegment = $this->getService(LeadListRepository::class)->getEntity($segment->getId());
        $this->assertInstanceOf(LeadList::class, $storedSegment);
        $this->assertNull($storedSegment->getRebuildIntervalMinutes());
    }

    private function createChangedSegment(?float $buildSeconds, ?int $storedMinutes, ?int $newMinutes): LeadList
    {
        $segment = $this->createSegment($buildSeconds, $storedMinutes);
        $segment->resetChanges();
        $segment->setRebuildIntervalMinutes($newMinutes);

        return $segment;
    }

    private function createSegment(?float $buildSeconds, ?int $intervalMinutes): LeadList
    {
        $segment = new LeadList();
        $segment->setName('Segment');
        $segment->setPublicName('Segment');
        $segment->setAlias('segment');
        $segment->setLastBuiltTime($buildSeconds);
        $segment->setRebuildIntervalMinutes($intervalMinutes);

        return $segment;
    }
}
