<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Entity;

use Mautic\CoreBundle\Entity\IpAddress;
use PHPUnit\Framework\TestCase;

final class IpAddressTest extends TestCase
{
    public function testExactIp(): void
    {
        $ipAddress = new IpAddress();
        $ipAddress->setDoNotTrackList(
            [
                '192.168.0.1',
            ]
        );
        $ipAddress->setIpAddress('192.168.0.1');
        $this->assertFalse($ipAddress->isTrackable());

        $ipAddress->setIpAddress('192.168.0.2');
        $this->assertTrue($ipAddress->isTrackable());
    }

    public function testIpRange(): void
    {
        // HostMin:   172.16.0.1
        // HostMax:   172.31.255.255
        $ipAddress = new IpAddress();
        $ipAddress->setDoNotTrackList(
            [
                '172.16.0.0/12',
            ]
        );

        $ipAddress->setIpAddress('172.16.0.1');
        $this->assertFalse($ipAddress->isTrackable());

        $ipAddress->setIpAddress('172.31.255.254');
        $this->assertFalse($ipAddress->isTrackable());

        $ipAddress->setIpAddress('172.15.1.32');
        $this->assertTrue($ipAddress->isTrackable());

        $ipAddress->setIpAddress('172.32.0.0');
        $this->assertTrue($ipAddress->isTrackable());
    }

    public function testInvalidNetmaskIsSkipped(): void
    {
        $ipAddress = new IpAddress();
        $ipAddress->setDoNotTrackList(
            [
                '10.0.0.0/',
                '10.0.0.0/abc',
            ]
        );

        $ipAddress->setIpAddress('10.0.0.1');
        $this->assertTrue($ipAddress->isTrackable());

        $ipAddress->setIpAddress('192.168.0.1');
        $this->assertTrue($ipAddress->isTrackable());
    }

    public function testIpWildcard(): void
    {
        $ipAddress = new IpAddress();
        $ipAddress->setDoNotTrackList(
            [
                '172.15.1.*',
            ]
        );
        $ipAddress->setIpAddress('172.15.1.1');
        $this->assertFalse($ipAddress->isTrackable());

        $ipAddress->setIpAddress('172.16.1.1');
        $this->assertTrue($ipAddress->isTrackable());
    }
}
