<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Mailer\Transport;

use Mautic\EmailBundle\Mailer\Transport\TransportFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\ExceptionInterface;
use Symfony\Component\Mailer\Exception\IncompleteDsnException;
use Symfony\Component\Mailer\Transport as SymfonyTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;

final class TransportFactoryTest extends TestCase
{
    public function testSmtpAliasIsNotNormalizedAsAnApiKey(): void
    {
        $factory = new TransportFactory(new SymfonyTransportFactory([new SmtpAliasTransportFactory()]));

        $this->assertNotInstanceOf(\Mautic\CoreBundle\Helper\Dsn\Dsn::class, $factory->normalizeSingleCredentialDsn(\Mautic\CoreBundle\Helper\Dsn\Dsn::fromString('mailalias://KEY@default')));
    }

    public function testSmtpAliasDoesNotUseThePasswordOnlyApiRetry(): void
    {
        $factory = new TransportFactory(new SymfonyTransportFactory([new SmtpAliasTransportFactory()]));

        $this->expectException(IncompleteDsnException::class);
        $factory->fromStringForValidation('mailalias://:KEY@default');
    }

    public function testPasswordOnlyApiDsnUsesThePasswordAsTheApiKey(): void
    {
        $factory   = new CapturingTransportFactory('future+api', requiresUser: true);
        $transport = new TransportFactory(new SymfonyTransportFactory([$factory]));

        $transport->fromString('future+api://:SG.test@default?region=eu');

        $this->assertSame('SG.test', $factory->capturedDsn->getUser());
        $this->assertNull($factory->capturedDsn->getPassword());
        $this->assertSame('eu', $factory->capturedDsn->getOption('region'));
    }

    public function testExistingCredentialsAreNotChanged(): void
    {
        $factory   = new CapturingTransportFactory('future+api', requiresUser: true);
        $transport = new TransportFactory(new SymfonyTransportFactory([$factory]));

        $transport->fromString('future+api://user:secret@default');

        $this->assertSame('user', $factory->capturedDsn->getUser());
        $this->assertSame('secret', $factory->capturedDsn->getPassword());
    }

    public function testLiteralColonInPasswordOnlyApiKeyIsPreserved(): void
    {
        $factory   = new CapturingTransportFactory('future+api', requiresUser: true);
        $transport = new TransportFactory(new SymfonyTransportFactory([$factory]));

        $transport->fromString('future+api://:part1:part2@default');

        $this->assertSame('part1:part2', $factory->capturedDsn->getUser());
        $this->assertNull($factory->capturedDsn->getPassword());
    }

    public function testPasswordOnlyApiKeyPreservesSpacesAndPlusSigns(): void
    {
        $factory   = new CapturingTransportFactory('future+api', requiresUser: true);
        $transport = new TransportFactory(new SymfonyTransportFactory([$factory]));

        $transport->fromString('future+api://:part%20one%2Btwo@default');

        $this->assertSame('part one+two', $factory->capturedDsn->getUser());
        $this->assertNull($factory->capturedDsn->getPassword());
    }

    public function testPasswordOnlyApiKeyPreservesAnUnescapedPlusSign(): void
    {
        $factory   = new CapturingTransportFactory('future+api', requiresUser: true);
        $transport = new TransportFactory(new SymfonyTransportFactory([$factory]));

        $transport->fromString('future+api://:part+one@default');

        $this->assertSame('part+one', $factory->capturedDsn->getUser());
    }

    public function testPasswordOnlyApiKeyPreservesZero(): void
    {
        $factory   = new CapturingTransportFactory('future+api', requiresUser: true);
        $transport = new TransportFactory(new SymfonyTransportFactory([$factory]));

        $transport->fromString('future+api://:0@default');

        $this->assertSame('0', $factory->capturedDsn->getUser());
        $this->assertNull($factory->capturedDsn->getPassword());
    }

    public function testSmtpCredentialsAreNotChanged(): void
    {
        $factory   = new CapturingTransportFactory('smtp');
        $transport = new TransportFactory(new SymfonyTransportFactory([$factory]));

        $transport->fromString('smtp://:secret@example.test');

        $this->assertNull($factory->capturedDsn->getUser());
        $this->assertSame('secret', $factory->capturedDsn->getPassword());
    }

    public function testTwoCredentialApiDsnKeepsItsOriginalError(): void
    {
        $factory   = new CapturingTransportFactory('ses+api', requiresUser: true, requiresPassword: true);
        $transport = new TransportFactory(new SymfonyTransportFactory([$factory]));

        $this->expectException(IncompleteDsnException::class);
        $this->expectExceptionMessage('User is not set');
        $transport->fromString('ses+api://:secret@default');
    }

    public function testCompoundDsnWithNativeCredentialsStillUsesSymfony(): void
    {
        $factory   = new CapturingTransportFactory('future+api', requiresUser: true);
        $transport = new TransportFactory(new SymfonyTransportFactory([$factory]));

        $this->assertInstanceOf(SymfonyTransportFactory\FailoverTransport::class, $transport->fromString('failover(future+api://KEY@default future+api://OTHER@default)'));
    }

    public function testCompoundDsnKeepsTheOriginalMissingCredentialError(): void
    {
        $factory   = new CapturingTransportFactory('future+api', requiresUser: true);
        $transport = new TransportFactory(new SymfonyTransportFactory([$factory]));

        $this->expectException(IncompleteDsnException::class);
        $this->expectExceptionMessage('User is not set');
        $transport->fromString('failover(future+api://:KEY@default future+api://OTHER@default)');
    }

    #[DataProvider('malformedDsns')]
    public function testCredentialFallbackDoesNotAcceptTrailingContent(string $dsn): void
    {
        $factory   = new CapturingTransportFactory('future+api', requiresUser: true);
        $transport = new TransportFactory(new SymfonyTransportFactory([$factory]));

        $this->expectException(ExceptionInterface::class);
        $transport->fromStringForValidation($dsn);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function malformedDsns(): iterable
    {
        yield ['future+api://:KEY@default unexpected'];
        yield ['future+api://:KEY@default)'];
        yield ['future+api://:KEY@default '];
        yield ['future+api://KEY@default unexpected'];
    }

    public function testPasswordOnlyApiDsnForValidationUsesTheFallback(): void
    {
        $factory   = new CapturingTransportFactory('future+api', requiresUser: true);
        $transport = new TransportFactory(new SymfonyTransportFactory([$factory]));

        $transport->fromStringForValidation('future+api://:SG.test@default?region=eu');

        $this->assertSame('SG.test', $factory->capturedDsn->getUser());
        $this->assertNull($factory->capturedDsn->getPassword());
    }
}

final class SmtpAliasTransportFactory implements TransportFactoryInterface
{
    public function supports(Dsn $dsn): bool
    {
        return 'mailalias' === $dsn->getScheme();
    }

    public function create(Dsn $dsn): TransportInterface
    {
        if (null === $dsn->getUser()) {
            throw new IncompleteDsnException('User is not set');
        }

        return new EsmtpTransport('smtp.example.invalid', 25, false);
    }
}

final class CapturingTransportFactory implements TransportFactoryInterface
{
    public Dsn $capturedDsn;

    public function __construct(
        private readonly string $scheme,
        private readonly bool $requiresUser = false,
        private readonly bool $requiresPassword = false,
    ) {
    }

    public function create(Dsn $dsn): TransportInterface
    {
        if ($this->requiresUser && null === $dsn->getUser()) {
            throw new IncompleteDsnException('User is not set');
        }

        if ($this->requiresPassword && null === $dsn->getPassword()) {
            throw new IncompleteDsnException('Password is not set');
        }

        $this->capturedDsn = $dsn;

        return new NullTransport();
    }

    public function supports(Dsn $dsn): bool
    {
        return $dsn->getScheme() === $this->scheme;
    }
}
