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
        return $this->transportFactory->normalizeSingleCredentialDsn($value) ?? $value;
    }
}
