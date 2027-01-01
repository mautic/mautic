<?php

declare(strict_types=1);

namespace Mautic\PointBundle\Tests\Controller\Api;

use Doctrine\DBAL\Exception\DriverException;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Traits\LoggerTrait;
use Mautic\LeadBundle\Entity\Lead;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PointApiControllerTest extends MauticMysqlTestCase
{
    use LoggerTrait;

    protected $useCleanupRollback = false;

    /**
     * The contact already has the most points that the column can hold, so the database rejects more.
     */
    public function testDetailsOfADatabaseErrorAreOnlyInTheLog(): void
    {
        $contact = new Lead();
        $contact->setPoints(2147483647);
        $this->em->persist($contact);
        $this->em->flush();
        $this->em->clear();

        $this->client->request(Request::METHOD_POST, "/api/contacts/{$contact->getId()}/points/plus/10");

        $this->assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        $this->assertSame(
            [[
                'code'    => Response::HTTP_INTERNAL_SERVER_ERROR,
                'message' => self::getContainer()->get(TranslatorInterface::class)->trans('mautic.point.error.save'),
                'details' => [],
            ]],
            json_decode((string) $this->client->getResponse()->getContent(), true)['errors']
        );

        $databaseErrors = array_values(array_filter(array_map(
            static fn (array|\ArrayAccess $record): mixed => $record['context']['exception'] ?? null,
            $this->testHandler->getRecords()
        )));
        $this->assertCount(1, $databaseErrors);
        $this->assertInstanceOf(DriverException::class, $databaseErrors[0]);
        $this->assertStringContainsString("column 'points'", $databaseErrors[0]->getMessage());
    }
}
