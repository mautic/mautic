<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Mailer\Transport;

use Mautic\CoreBundle\Helper\Dsn\Dsn as MauticDsn;
use Symfony\Component\Mailer\Exception\IncompleteDsnException;
use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Symfony\Component\Mailer\Transport as SymfonyTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mailer\Transport\Transports;

class TransportFactory
{
    public function __construct(
        private readonly SymfonyTransportFactory $transportFactory,
    ) {
    }

    /**
     * @param array<string, string> $dsns
     */
    public function fromStrings(array $dsns): Transports
    {
        $transports = [];

        foreach ($dsns as $name => $dsn) {
            $transports[$name] = $this->fromString($dsn);
        }

        return new Transports($transports);
    }

    public function fromString(string $dsn): TransportInterface
    {
        try {
            return $this->fromStringWithoutUnsupportedSchemeFallback($dsn);
        } catch (UnsupportedSchemeException) {
            return new InvalidTransport();
        }
    }

    public function fromDsnObject(Dsn $dsn): TransportInterface
    {
        return $this->transportFactory->fromDsnObject($dsn);
    }

    public function fromStringForValidation(string $dsn): TransportInterface
    {
        return $this->fromStringWithoutUnsupportedSchemeFallback($dsn);
    }

    public function normalizeSingleCredentialDsn(MauticDsn $dsn, bool $preferPassword = false): ?MauticDsn
    {
        if ((null === $dsn->getUser() && null === $dsn->getPassword()) || preg_match('/(?:^|\+)smtps?$/', $dsn->getScheme())) {
            return null;
        }

        $withoutCredentials = $dsn->setUser(null)->setPassword(null);
        try {
            $this->transportFactory->fromString((string) $withoutCredentials);

            // Anonymous transports do not establish that a user value is an API key.
            return null;
        } catch (IncompleteDsnException) {
            // Inspect the installed factory's credential requirements, not provider names.
        } catch (\Throwable) {
            // A third-party factory may type-check missing credentials before reporting
            // an incomplete DSN. Failed probes cannot establish a single-key contract.
            return null;
        }

        $accepted = [];
        foreach ([
            $withoutCredentials->setUser($preferPassword ? ($dsn->getPassword() ?? $dsn->getUser()) : ($dsn->getUser() ?? $dsn->getPassword())),
            $withoutCredentials->setPassword($dsn->getPassword() ?? $dsn->getUser()),
        ] as $candidate) {
            try {
                $transport = $this->transportFactory->fromString((string) $candidate);
                if ($transport instanceof SmtpTransport) {
                    return null;
                }

                $accepted[] = $candidate;
            } catch (IncompleteDsnException) {
                // A transport requiring both user and password must keep both unchanged.
            } catch (\Throwable) {
                return null;
            }
        }

        if (2 === count($accepted) && null !== $dsn->getUser() && null !== $dsn->getPassword()) {
            // Do not guess which credential an ambiguous factory actually uses.
            return null;
        }

        if (2 === count($accepted)) {
            // No unique native position was established. Preserve the explicit
            // position of a one-key input instead of guessing another slot.
            return null !== $dsn->getUser() ? $accepted[0] : $accepted[1];
        }

        return $accepted[0] ?? null;
    }

    private function fromStringWithoutUnsupportedSchemeFallback(string $dsn): TransportInterface
    {
        try {
            return $this->transportFactory->fromString($dsn);
        } catch (IncompleteDsnException $exception) {
            // Symfony stops a simple DSN at these delimiters before checking for
            // missing credentials. A retry must not rebuild trailing garbage as a host.
            if (strcspn($dsn, ' )') !== strlen($dsn)) {
                throw $exception;
            }

            try {
                $parsed = MauticDsn::fromString($dsn);
            } catch (\InvalidArgumentException) {
                // Compound parsing belongs to Symfony; retain the original child error.
                throw $exception;
            }

            if (null !== $parsed->getUser()
                || null === $parsed->getPassword()
                || preg_match('/(?:^|\+)smtps?$/', $parsed->getScheme())
            ) {
                throw $exception;
            }

            try {
                $transport = $this->transportFactory->fromString((string) $parsed->setUser($parsed->getPassword())->setPassword(null));
                if ($transport instanceof SmtpTransport) {
                    throw $exception;
                }

                return $transport;
            } catch (IncompleteDsnException) {
                throw $exception;
            }
        }
    }
}
