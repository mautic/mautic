<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Functional\Form\Extension;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\StageBundle\Entity\Stage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The text columns of a site that was upgraded from an old version can hold 255 characters, more than their mapping says.
 */
final class ColumnLimitExtensionUpgradedSiteTest extends MauticMysqlTestCase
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
        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $this->assertSame(1, $this->em->getRepository(Stage::class)->count(['name' => $name]));
    }

    /**
     * Two stages with the same weight are rejected too, so each one needs its own.
     */
    private function createStage(string $name, int $weight): void
    {
        $this->client->jsonRequest(Request::METHOD_POST, '/api/stages/new', ['name' => $name, 'weight' => $weight]);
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
