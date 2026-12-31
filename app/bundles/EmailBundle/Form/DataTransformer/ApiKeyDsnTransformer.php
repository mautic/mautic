<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Form\DataTransformer;

use Mautic\CoreBundle\Helper\Dsn\Dsn;
use Mautic\EmailBundle\Mailer\Transport\TransportFactory;
use Symfony\Component\Form\DataTransformerInterface;

/**
 * @implements DataTransformerInterface<Dsn, Dsn>
 */
final readonly class ApiKeyDsnTransformer implements DataTransformerInterface
{
    public function __construct(private TransportFactory $transportFactory)
    {
    }

    /**
     * @param Dsn $value
     */
    public function transform($value): Dsn
    {
        $canonical = $this->transportFactory->normalizeSingleCredentialDsn($value);
        if (null === $canonical) {
            return $value;
        }

        // Show legacy key-in-user configurations in the masked password field without
        // rewriting or regenerating the saved config. Accepting either input on save
        // preserves the established user workflow while keeping the key out of view.
        return $canonical->setUser(null)->setPassword($canonical->getUser() ?? $canonical->getPassword());
    }

    /**
     * @param Dsn $value
     */
    public function reverseTransform($value): Dsn
    {
        if (null !== $value->getPassword() && '' !== $value->getPassword()) {
            // Probe the submitted password in both native credential positions;
            // an inherited login must not decide whether the new key is valid.
            $passwordCanonical = $this->transportFactory->normalizeSingleCredentialDsn($value, preferPassword: true);
            if (null !== $passwordCanonical) {
                return $passwordCanonical;
            }

            $canonical = $this->transportFactory->normalizeSingleCredentialDsn($value);
            if (null !== $canonical) {
                // The old key establishes a single-credential shape, but the new
                // password failed its format check. Validate that new value in
                // the native position instead of silently restoring the old key.
                return null !== $canonical->getUser()
                    ? $canonical->setUser($value->getPassword())->setPassword(null)
                    : $canonical->setUser(null)->setPassword($value->getPassword());
            }

            return $value;
        }

        return $this->transportFactory->normalizeSingleCredentialDsn($value) ?? $value;
    }
}
