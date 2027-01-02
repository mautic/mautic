<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Functional\Form\Type;

use Mautic\CoreBundle\Helper\IntHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class LeadTypePointsTest extends MauticMysqlTestCase
{
    private const EMAIL = 'points@example.com';

    #[DataProvider('providePointsOutsideTheColumn')]
    public function testPointsThatDoNotFitInTheirColumnAreRejected(int $points): void
    {
        $this->createContact($points);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['points'], array_keys($answer['errors'][0]['details']));
        $this->assertSame(0, $this->em->getRepository(Lead::class)->count(['email' => self::EMAIL]));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function providePointsOutsideTheColumn(): iterable
    {
        yield 'too many' => [IntHelper::MAX_INTEGER_VALUE + 1];
        yield 'too few' => [IntHelper::MIN_INTEGER_VALUE - 1];
    }

    #[DataProvider('provideLimitsOfTheColumn')]
    public function testLimitsOfTheColumnAreSaved(int $points): void
    {
        $this->createContact($points);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertSame(1, $this->em->getRepository(Lead::class)->count(['email' => self::EMAIL, 'points' => $points]));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideLimitsOfTheColumn(): iterable
    {
        yield 'most' => [IntHelper::MAX_INTEGER_VALUE];
        yield 'fewest' => [IntHelper::MIN_INTEGER_VALUE];
    }

    private function createContact(int $points): void
    {
        $this->client->jsonRequest(Request::METHOD_POST, '/api/contacts/new', ['email' => self::EMAIL, 'points' => $points]);
    }
}
