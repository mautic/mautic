<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Functional\Migrations;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Tests\Fixtures\EmailLookupIndexUpgrade;

final class EmailLookupIndexUpgradeTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    public function testExistingDatabaseIndexesArePreservedDuringUpgrade(): void
    {
        $results = EmailLookupIndexUpgrade::run($this->connection, 'qa17381_'.bin2hex(random_bytes(6)).'_');
        $this->assertCount(11, $results);
        $this->assertSame(['applied', 'skipped', 'skipped', 'applied', 'applied', 'applied', 'applied', 'applied', 'skipped', 'aborted', 'skipped'], array_column($results, 'outcome'));
    }
}
