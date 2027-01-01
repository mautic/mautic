<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Tests\Functional\Validator;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\StageBundle\Entity\Stage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The text columns of a site that was upgraded from an old version can hold 255 characters, more than their mapping says.
 */
final class ColumnLimitValidatorUpgradedSiteTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setNameColumnLength(255);
    }

    protected function beforeTearDown(): void
    {
        $this->connection->executeStatement('DELETE FROM '.$this->getStageTable());
        $this->setNameColumnLength(191);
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

    /**
     * Two stages with the same weight are rejected too, so each one needs its own.
     */
    private function createStage(string $name, int $weight): void
    {
        $this->client->request(Request::METHOD_POST, '/api/v2/stages', [], [], ['CONTENT_TYPE' => 'application/ld+json'], json_encode(['name' => $name, 'weight' => $weight], JSON_THROW_ON_ERROR));
    }

    private function setNameColumnLength(int $length): void
    {
        $this->connection->executeStatement("ALTER TABLE {$this->getStageTable()} MODIFY name VARCHAR({$length}) NOT NULL");
    }

    private function getStageTable(): string
    {
        return $this->em->getClassMetadata(Stage::class)->getTableName();
    }
}
