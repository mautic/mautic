<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Helper\Dsn;

use Mautic\CoreBundle\Helper\Dsn\Dsn;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(Dsn::class)]
final class DsnTest extends TestCase
{
    #[TestDox('A percent-encoded path segment such as the RabbitMQ vhost "/" survives a parse and a rebuild')]
    public function testEncodedPathSegmentIsKept(): void
    {
        $dsn = Dsn::fromString('amqp://user:pass@localhost:5672/%2f/emails');

        $this->assertSame('%2f/emails', $dsn->getEncodedPath());
        $this->assertSame('amqp://user:pass@localhost:5672/%2F/emails', (string) $dsn);
    }

    #[TestDox('A path with several segments is kept as is')]
    public function testPlainPathIsKept(): void
    {
        $dsn = Dsn::fromString('s3://key:secret@default/bucket/name/two?region=eu-west-1');

        $this->assertSame('bucket/name/two', $dsn->getPath());
        $this->assertSame('s3://key:secret@default/bucket/name/two?region=eu-west-1', (string) $dsn);
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function pathProvider(): iterable
    {
        yield 'no path' => [null, 'sync://default'];
        yield 'empty path' => ['', 'sync://default'];
        yield 'zero path' => ['0', 'sync://default/0'];
        yield 'encoded zero path' => ['%30', 'sync://default/0'];
        yield 'plain' => ['emails', 'sync://default/emails'];
        yield 'already encoded' => ['%2f/emails', 'sync://default/%2F/emails'];
        yield 'needs encoding' => ['my bucket/two', 'sync://default/my%20bucket/two'];
        yield 'literal plus' => ['my+vhost/emails', 'sync://default/my+vhost/emails'];
        yield 'encoded plus' => ['my%2Bvhost/emails', 'sync://default/my%2Bvhost/emails'];
        yield 'encoded space' => ['my%20vhost/emails', 'sync://default/my%20vhost/emails'];
        yield 'encoded percent' => ['%252f/emails', 'sync://default/%252f/emails'];
        yield 'plus and unsafe input' => ["my+vhost/%env(SECRET)%/'", 'sync://default/my+vhost/%25env%28SECRET%29%25/%27'];
    }

    #[DataProvider('pathProvider')]
    #[TestDox('Explicit encoded paths retain their segments when the DSN is rebuilt')]
    public function testEncodedPathIsEncodedPerSegment(?string $path, string $expected): void
    {
        $dsn = (string) (new Dsn('sync', 'default'))->setEncodedPath($path);
        $this->assertSame($expected, $dsn);

        for ($save = 0; $save < 3; ++$save) {
            $dsn = (string) Dsn::fromString($dsn);
            $this->assertSame($expected, $dsn);
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function decodedPathProvider(): iterable
    {
        yield 'space' => ['my vhost', 'my+vhost', 'my vhost'];
        yield 'literal plus' => ['my+vhost', 'my%2Bvhost', 'my+vhost'];
        yield 'percent sequence is literal input' => ['%2f/emails', '%252f%2Femails', '%2f/emails'];
        yield 'slash is data in decoded input' => ['bucket/name/two', 'bucket%2Fname%2Ftwo', 'bucket/name/two'];
        yield 'zero' => ['0', '0', '0'];
    }

    #[DataProvider('decodedPathProvider')]
    public function testDecodedPathApiRemainsCompatible(string $path, string $encoded, string $decoded): void
    {
        $constructed = new Dsn('scheme', 'host', null, null, null, $path);
        $this->assertSame($path, $constructed->getPath());
        $this->assertSame($encoded, $constructed->getEncodedPath());
        $this->assertSame('scheme://host/'.$encoded, (string) $constructed);

        $parsed = Dsn::fromString('scheme://host/'.$encoded);
        $this->assertSame($decoded, $parsed->getPath());
        $this->assertSame($encoded, $parsed->getEncodedPath());

        $changed = $parsed->setPath($path);
        $this->assertNotSame($parsed, $changed);
        $this->assertSame($path, $changed->getPath());
        $this->assertSame('scheme://host/'.$encoded, (string) $changed);
    }

    public function testParsingKeepsLegacyDecodedPathAlongsideEncodedPath(): void
    {
        $dsn = Dsn::fromString('amqp://host/%2f/emails');
        $this->assertSame('emails', $dsn->getPath());
        $this->assertSame('%2f/emails', $dsn->getEncodedPath());
        $this->assertSame('my vhost', Dsn::fromString('amqp://host/my%20vhost')->getPath());
        $this->assertSame('my vhost', Dsn::fromString('amqp://host/my+vhost')->getPath());
    }

    public function testSwitchingPathApisClearsPreviousRepresentation(): void
    {
        $original = Dsn::fromString('amqp://host/%2f/emails');
        $decoded  = $original->setPath('%2f/other');
        $encoded  = $decoded->setEncodedPath('%2f/hits');

        $this->assertSame('amqp://host/%2F/emails', (string) $original);
        $this->assertSame('amqp://host/%252f%2Fother', (string) $decoded);
        $this->assertSame('amqp://host/%2F/hits', (string) $encoded);

        foreach ([null, ''] as $emptyPath) {
            $this->assertSame('amqp://host', (string) $encoded->setPath($emptyPath));
            $this->assertSame('amqp://host', (string) $encoded->setEncodedPath($emptyPath));
            $this->assertSame($emptyPath, $encoded->setEncodedPath($emptyPath)->getPath());
            $this->assertSame($emptyPath, $encoded->setPath($emptyPath)->getEncodedPath());
        }
    }

    #[TestDox('A path that starts with "/" keeps that slash when the DSN is parsed and rebuilt')]
    public function testLeadingSlashInPathIsKept(): void
    {
        $dsn = (new Dsn('amqp', 'localhost'))->setEncodedPath('/emails');
        $this->assertSame('amqp://localhost//emails', (string) $dsn);

        for ($save = 0; $save < 3; ++$save) {
            $dsn = Dsn::fromString((string) $dsn);
            $this->assertSame('/emails', $dsn->getEncodedPath());
            $this->assertSame('amqp://localhost//emails', (string) $dsn);
        }

        $this->assertSame('emails', $dsn->getPath());
    }

    #[TestDox('getEncodedPath() returns the path as set, only the DSN string is encoded')]
    public function testEncodedPathIsReturnedAsSet(): void
    {
        $dsn = (new Dsn('sync', 'default'))->setEncodedPath('my bucket/two');

        $this->assertSame('my bucket/two', $dsn->getEncodedPath());
        $this->assertSame('sync://default/my%20bucket/two', (string) $dsn);
    }

    #[TestDox('Parsing the rebuilt DSN gives the same path again')]
    public function testRoundTripIsStable(): void
    {
        $first  = Dsn::fromString('amqp://user:pass@localhost:5672/%2f/emails?heartbeat=0');
        $second = Dsn::fromString((string) $first);

        $this->assertSame((string) $first, (string) $second);
        $this->assertSame('%2F/emails', $second->getEncodedPath());
    }
}
