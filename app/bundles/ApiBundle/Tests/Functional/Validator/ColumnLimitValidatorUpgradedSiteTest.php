<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Tests\Functional\Validator;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\StageBundle\Entity\Stage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The columns of a site can hold more than their mapping says. A site that was upgraded from an old version has text columns
 * for 255 characters.
 */
final class ColumnLimitValidatorUpgradedSiteTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->changeColumns('VARCHAR(255)', 'BIGINT');
    }

    protected function beforeTearDown(): void
    {
        $this->connection->executeStatement('DELETE FROM '.$this->getStageTable());
        $this->changeColumns('VARCHAR(191)', 'INT');
    }

    public function testTextIsCheckedAgainstTheRealColumn(): void
    {
        $name = str_repeat('a', 255);

        $this->createStage($name, 1);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->createStage($name.'a', 2);
        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertSame(1, $this->em->getRepository(Stage::class)->count(['name' => $name]));
    }

    public function testPatchKeepsStoredValuesThatAreOverTheMappedLimits(): void
    {
        $name   = str_repeat('a', 255);
        $weight = 3_000_000_000;

        $stage = new Stage();
        $stage->setName($name);
        $stage->setWeight($weight);
        $this->em->persist($stage);
        $this->em->flush();
        $this->em->clear();

        $this->client->request(Request::METHOD_PATCH, "/api/v2/stages/{$stage->getId()}", [], [], ['CONTENT_TYPE' => 'application/merge-patch+json'], json_encode(['description' => 'New description'], JSON_THROW_ON_ERROR));
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $storedStage = $this->em->find(Stage::class, $stage->getId());
        $this->assertInstanceOf(Stage::class, $storedStage);
        $this->assertSame('New description', $storedStage->getDescription());
        $this->assertSame($name, $storedStage->getName());
        $this->assertSame($weight, $storedStage->getWeight());
    }

    /**
     * Two stages with the same weight are rejected too, so each one needs its own.
     */
    private function createStage(string $name, int $weight): void
    {
        $this->client->request(Request::METHOD_POST, '/api/v2/stages', [], [], ['CONTENT_TYPE' => 'application/ld+json'], json_encode(['name' => $name, 'weight' => $weight], JSON_THROW_ON_ERROR));
    }

    private function changeColumns(string $nameType, string $weightType): void
    {
        $this->connection->executeStatement("ALTER TABLE {$this->getStageTable()} MODIFY name {$nameType} NOT NULL, MODIFY weight {$weightType} NOT NULL");
    }

    private function getStageTable(): string
    {
        return $this->em->getClassMetadata(Stage::class)->getTableName();
    }
}
