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
        $canonical = $this->transportFactory->normalizeSingleCredentialDsn($value);
        if (null === $canonical) {
            return $value;
        }

        // A submitted password is an explicit replacement, while User may still
        // contain the previous transport's login. Prefer it only when the actual
        // factory confirms that this is a single-credential transport.
        if (null !== $value->getPassword() && '' !== $value->getPassword()) {
            $passwordOnly = $this->transportFactory->normalizeSingleCredentialDsn($value->setUser(null));
            if (null !== $passwordOnly) {
                return $passwordOnly;
            }
        }

        return $canonical;
    }
}
