<?php

namespace Mautic\CoreBundle\Doctrine\QueryFormatter;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Mautic\CoreBundle\Doctrine\DatabasePlatform;

/**
 * Help generate SQL statements to format column data.
 */
abstract class AbstractFormatter
{
    protected AbstractPlatform $platform;

    protected string $name;

    public static function createFormatter(Connection $db): self
    {
        $name  = DatabasePlatform::getDatabasePlatform($db->getDatabasePlatform());
        $class = '\Mautic\CoreBundle\Doctrine\QueryFormatter\\'.ucfirst($name).'Formatter';

        return new $class($db);
    }

    public function __construct(
        protected Connection $db,
    ) {
        $this->platform = $this->db->getDatabasePlatform();
        $this->name     = DatabasePlatform::getDatabasePlatform($this->platform);
    }

    /**
     * Format field to datetime.
     *
     * @param string $format
     *
     * @return mixed
     */
    abstract public function toDateTime(string $field, $format = 'Y-m-d H:i:s');

    /**
     * Format field to date.
     *
     * @param string $format
     *
     * @return mixed
     */
    abstract public function toDate(string $field, $format = 'Y-m-d');

    /**
     * Format field to time.
     *
     * @param string $format
     *
     * @return mixed
     */
    abstract public function toTime(string $field, $format = 'H:i:s');

    /**
     * Format field to a numeric.
     *
     * @return mixed
     */
    abstract public function toNumeric(string $field);
}
