<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Form\Type;

use Mautic\ConfigBundle\Form\DataTransformer\DsnTransformerFactory;
use Mautic\ConfigBundle\Form\Type\DsnType;
use Mautic\ConfigBundle\Form\Type\EscapeTransformer;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Form\DataTransformer\ApiKeyDsnTransformer;
use Mautic\EmailBundle\Mailer\Transport\TransportFactory;
use Mautic\EmailBundle\Validator\Dsn as DsnConstraint;
use Mautic\EmailBundle\Validator\DsnValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\PreloadedExtension;
use Symfony\Component\Form\Test\TypeTestCase;
use Symfony\Component\Mailer\Exception\IncompleteDsnException;
use Symfony\Component\Mailer\Transport as SymfonyTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;

final class ThirdPartyDsnCompatibilityTest extends TypeTestCase
{
    private string $savedDsn = '';

    private ApiKeyDsnTransformer $credentialTransformer;

    protected function getExtensions(): array
    {
        $parameters = $this->createStub(CoreParametersHelper::class);
        $parameters->method('get')->willReturnCallback(fn (): string => $this->savedDsn);
        $transportFactory = new TransportFactory(new SymfonyTransportFactory([new TypedCredentialTransportFactory()]));
        $this->credentialTransformer = new ApiKeyDsnTransformer($transportFactory);
        $validatorFactory = new ConstraintValidatorFactory([
            DsnValidator::class => new DsnValidator($transportFactory),
        ]);
        $validator = Validation::createValidatorBuilder()->setConstraintValidatorFactory($validatorFactory)->getValidator();

        return [new ValidatorExtension($validator), new PreloadedExtension([
            new DsnType(new DsnTransformerFactory($parameters, new EscapeTransformer([])), $parameters),
        ], [])];
    }

    #[DataProvider('credentialPairs')]
    public function testFactoryCredentialErrorsDoNotBreakFormSubmission(string $dsn, bool $valid): void
    {
        $this->savedDsn = $dsn;
        $form = $this->factory->createNamed('mailer_dsn', DsnType::class, $dsn, [
            'credential_transformer' => $this->credentialTransformer,
            'constraints'            => [new DsnConstraint()],
        ]);
        $form->createView();
        $values = $this->inputValues($form);
        $form->submit($values);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame($valid, $form->isValid());
        $this->assertSame($dsn, $form->getData());
        $this->assertSame($dsn, $this->savedDsn);
        if (!$valid) {
            $this->assertGreaterThan(0, $form->getErrors(true)->count());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function inputValues(FormInterface $form): array
    {
        $values = [];
        foreach ($form as $name => $child) {
            $values[$name] = $child->getConfig()->getCompound() ? $this->inputValues($child) : $child->getViewData();
        }

        return $values;
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function credentialPairs(): iterable
    {
        yield 'full pair, no anonymous type error' => ['typed+api://user:secret@default', true];
        yield 'full pair, anonymous type error' => ['typed+api://user:secret@default?typed_user=1', true];
        yield 'user without password' => ['typed+api://user@default', false];
        yield 'password without user' => ['typed+api://:secret@default', false];
        yield 'empty credentials' => ['typed+api://default', false];
        yield 'unknown transport' => ['unknown+api://user:secret@default', false];
        foreach (['runtime', 'invalid_argument', 'value'] as $error) {
            yield $error.' during probing' => ['typed+api://user:secret@default?probe_failure='.$error, true];
        }
    }
}

/**
 * Reproduces factories that pass nullable DSN credentials to string parameters.
 */
final class TypedCredentialTransportFactory implements TransportFactoryInterface
{
    public function create(Dsn $dsn): TransportInterface
    {
        if ($dsn->getOption('probe_failure') && (null === $dsn->getUser() || null === $dsn->getPassword())) {
            throw match ($dsn->getOption('probe_failure')) {
                'runtime'          => new \RuntimeException('Incomplete probe.'),
                'invalid_argument' => new \InvalidArgumentException('Incomplete probe.'),
                default            => new \ValueError('Incomplete probe.'),
            };
        }
        if ($dsn->getOption('typed_user') && '' === $this->requireString($dsn->getUser())) {
            throw new IncompleteDsnException('A user is required.');
        }
        if (null === $dsn->getUser()) {
            throw new IncompleteDsnException('A user is required.');
        }
        if ('' === $this->requireString($dsn->getPassword())) {
            throw new IncompleteDsnException('A password is required.');
        }

        return new NullTransport();
    }

    private function requireString(string $credential): string
    {
        return trim($credential);
    }

    public function supports(Dsn $dsn): bool
    {
        return 'typed+api' === $dsn->getScheme();
    }
}
