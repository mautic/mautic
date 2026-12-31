<?php

declare(strict_types=1);

namespace Mautic\ConfigBundle\Form\DataTransformer;

use Mautic\ConfigBundle\Form\Type\EscapeTransformer;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\Dsn\Dsn;
use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\Exception\TransformationFailedException;

/**
 * @implements DataTransformerInterface<string, array>
 */
final readonly class DsnTransformer implements DataTransformerInterface
{
    private const PASSWORD_MASK = '🔒';

    /**
     * @param DataTransformerInterface<Dsn, Dsn>|null $credentialTransformer
     */
    public function __construct(
        private CoreParametersHelper $coreParametersHelper,
        private EscapeTransformer $escapeTransformer,
        private string $configKey,
        private bool $allowEmpty,
        // Optional per-form policy from the factory; this class is explicitly excluded from services.
        private ?DataTransformerInterface $credentialTransformer = null, // @phpstan-ignore mautic.noNullableServiceInConstructor
    ) {
    }

    /**
     * @param DataTransformerInterface<Dsn, Dsn>|null $credentialTransformer
     */
    public function withCredentialTransformer(?DataTransformerInterface $credentialTransformer): self
    {
        return new self($this->coreParametersHelper, $this->escapeTransformer, $this->configKey, $this->allowEmpty, $credentialTransformer);
    }

    /**
     * @return array<string, mixed>
     */
    public function transform($value): array
    {
        // unescape the DSN before the transformation to array
        $value = $this->escapeTransformer->transform((string) $value);

        try {
            $dsn = Dsn::fromString($value);
        } catch (\InvalidArgumentException) {
            return [];
        }

        $dsn = $this->credentialTransformer?->transform($dsn) ?? $dsn;

        return [
            'scheme'   => $dsn->getScheme(),
            'host'     => $dsn->getHost(),
            'user'     => $dsn->getUser(),
            'password' => null !== $dsn->getPassword() ? self::PASSWORD_MASK : null,
            'port'     => $dsn->getPort(),
            'path'     => $dsn->getEncodedPath(),
            'options'  => $dsn->getOptions(),
        ];
    }

    /**
     * @param array<string, mixed> $value
     */
    public function reverseTransform($value): string
    {
        if ($this->allowEmpty && !array_filter($value)) {
            return '';
        }

        // unescape the values as they are escaped by the escape transformer applied to the child elements
        $value = $this->escapeTransformer->transform($value);

        $dsn = new Dsn(
            (string) $value['scheme'],
            (string) $value['host'],
            $value['user'],
            $value['password'],
            $value['port'] ? (int) $value['port'] : null,
            null,
            $value['options'],
        );
        $dsn = $dsn->setEncodedPath($value['path']);

        if (self::PASSWORD_MASK === $dsn->getPassword()) {
            $savedNativeDsn = Dsn::fromString($this->coreParametersHelper->get($this->configKey));
            $previousDsn = $this->credentialTransformer?->transform($savedNativeDsn) ?? $savedNativeDsn;
            $userOnly    = $dsn->setPassword(null);
            $userInput   = $this->credentialTransformer?->transform($userOnly);
            $hasNewApiKey = null !== $dsn->getUser() && $dsn->getUser() !== $previousDsn->getUser() && null !== $userInput && null === $userInput->getUser() && null !== $userInput->getPassword();

            // A mask is a reference to a credential for the saved transport, not a
            // reusable secret for a different protocol or server. A newly supplied
            // API key in User is still accepted through the same normalization policy.
            if (null !== $this->credentialTransformer
                && ($previousDsn->getScheme() !== $dsn->getScheme()
                    || $previousDsn->getHost() !== $dsn->getHost()
                    || $previousDsn->getPort() !== $dsn->getPort())
            ) {
                if (!$hasNewApiKey) {
                    throw new TransformationFailedException('Saved credentials cannot be reused for a different transport or server.', invalidMessage: 'mautic.email.dsn.credentials_changed');
                }

                $dsn = $userOnly;
            } else {
                // An explicitly entered API key replaces the masked saved key. Ordinary
                // user/password transports still restore the saved password as before.
                $restored = $dsn->setPassword($previousDsn->getPassword());
                // Establish the saved factory's shape with the actual saved key,
                // independently of whether the replacement passes format validation.
                // A two-field/ambiguous factory retains both fields even when equal.
                $savedKey = $previousDsn->getPassword() ?? $previousDsn->getUser();
                $savedPair = $previousDsn->setUser($savedKey)->setPassword($savedKey);
                $savedCanonical = $this->credentialTransformer?->reverseTransform($savedPair);
                $savedInput = null !== $savedCanonical ? $this->credentialTransformer?->transform($savedCanonical) : null;
                $hasSavedSingleKeyPair = null !== $savedInput && null === $savedInput->getUser() && null !== $savedInput->getPassword();
                $hasEditedUser = null !== $dsn->getUser() && $dsn->getUser() !== $previousDsn->getUser();
                // A previously normalized one-key display may also come from a
                // factory accepting either slot; do not turn it into a pair.
                $savedSingleInput = $this->credentialTransformer?->transform($previousDsn->setUser($savedKey)->setPassword(null));
                $wasSingleKeyDisplay = null === $previousDsn->getUser() && null !== $savedSingleInput && null === $savedSingleInput->getUser() && null !== $savedSingleInput->getPassword();
                if (!$hasEditedUser && null === $previousDsn->getUser() && null !== $savedNativeDsn->getUser() && null === $savedNativeDsn->getPassword()) {
                    // The masked display does not identify a native position for
                    // ambiguous factories. Keep the saved User slot on no-op save;
                    // unique factories can still normalize it on the next step.
                    $restored = $restored->setUser($savedNativeDsn->getUser())->setPassword(null);
                }
                $dsn = $hasEditedUser && ($hasSavedSingleKeyPair || $wasSingleKeyDisplay) ? $userOnly : $restored;
            }
        }

        $dsn = $this->credentialTransformer?->reverseTransform($dsn) ?? $dsn;

        // escape the DSN to prevent "missing parameter" errors
        return $this->escapeTransformer->reverseTransform((string) $dsn);
    }
}
