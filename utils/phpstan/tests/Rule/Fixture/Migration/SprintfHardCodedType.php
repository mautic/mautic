<?php

declare(strict_types=1);

namespace Utils\PHPStan\Tests\Rule\Fixture\Migration;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\AbstractMauticMigration;

final class SprintfHardCodedType extends AbstractMauticMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(sprintf(
            'CREATE TABLE %s (`id` int(10) unsigned NOT NULL AUTO_INCREMENT, `email_id` int(10) unsigned NOT NULL, PRIMARY KEY (`id`))',
            $this->getPrefixedTableName('emails_draft')
        ));
        $this->addSql(sprintf(
            'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (email_id) REFERENCES %semails (id)',
            $this->getPrefixedTableName('emails_draft'),
            'FK_EMAILS_DRAFT',
            $this->prefix
        ));
    }
}
