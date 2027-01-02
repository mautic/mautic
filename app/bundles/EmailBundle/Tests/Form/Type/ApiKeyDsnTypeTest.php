<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Form\Type;

use Mautic\ConfigBundle\Form\DataTransformer\DsnTransformer;
use Mautic\ConfigBundle\Form\DataTransformer\DsnTransformerFactory;
use Mautic\ConfigBundle\Form\Type\DsnType;
use Mautic\ConfigBundle\Form\Type\EscapeTransformer;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\Dsn\Dsn as MauticDsn;
use Mautic\EmailBundle\Form\DataTransformer\ApiKeyDsnTransformer;
use Mautic\EmailBundle\Mailer\Transport\TransportFactory;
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
use Symfony\Component\Validator\Validation;

final class ApiKeyDsnTypeTest extends TypeTestCase
{
    private string $savedDsn = '';

    private ApiKeyDsnTransformer $credentialTransformer;

    protected function getExtensions(): array
    {
        $parameters = $this->createMock(CoreParametersHelper::class);
        $parameters->method('get')->willReturnCallback(fn (): string => $this->savedDsn);
        $transportFactory = new TransportFactory(new SymfonyTransportFactory([
            new CredentialShapeTransportFactory('future+api', 'user'),
            new CredentialShapeTransportFactory('formatted+api', 'formatted-user'),
            new CredentialShapeTransportFactory('formatted-either+api', 'formatted-either'),
            new CredentialShapeTransportFactory('password+api', 'password'),
            new CredentialShapeTransportFactory('ses+api', 'both'),
            new CredentialShapeTransportFactory('smtp', 'both'),
            new CredentialShapeTransportFactory('future+smtp', 'user'),
            new CredentialShapeTransportFactory('anonymous+api', 'anonymous'),
            new CredentialShapeTransportFactory('either+api', 'either'),
        ]));
        $this->credentialTransformer = new ApiKeyDsnTransformer($transportFactory);
        $defaultValidators = new \Symfony\Component\Validator\ConstraintValidatorFactory();
        $validators = $this->createStub(\Symfony\Component\Validator\ConstraintValidatorFactoryInterface::class);
        $validators->method('getInstance')->willReturnCallback(static fn (\Symfony\Component\Validator\Constraint $constraint): \Symfony\Component\Validator\ConstraintValidatorInterface => $constraint instanceof \Mautic\EmailBundle\Validator\Dsn ? new \Mautic\EmailBundle\Validator\DsnValidator($transportFactory) : $defaultValidators->getInstance($constraint));

        return [new ValidatorExtension(Validation::createValidatorBuilder()->setConstraintValidatorFactory($validators)->getValidator()), new PreloadedExtension([
            new DsnType(new DsnTransformerFactory($parameters, new EscapeTransformer([])), $parameters),
        ], [])];
    }

    #[DataProvider('singleKeys')]
    public function testExistingConfigIsHiddenWithoutRewritingIt(string $scheme, string $key): void
    {
        $stored = $this->nativeDsn($scheme, $key);
        $form   = $this->createDsnForm($stored);
        $view   = $form->createView();

        $this->assertSame('', $view['user']->vars['value']);
        $this->assertSame('🔒', $view['password']->vars['value']);
        $this->assertSame($this->nativeDsn($scheme, 'SECRET'), (string) $view->vars['currentDsn']);
        $nativeFactory = new SymfonyTransportFactory([new CredentialShapeTransportFactory($scheme, 'future+api' === $scheme ? 'user' : 'password')]);
        $this->assertInstanceOf(NullTransport::class, $nativeFactory->fromString((string) $view->vars['currentDsn']));
        $this->assertSame($stored, $this->savedDsn);
        $this->assertSame($stored, $form->getData());

        $form->submit($this->inputValues($form));
        $this->assertTrue($form->isSynchronized());
        $this->assertSame($this->escape($stored), $form->getData());
    }

    #[DataProvider('singleKeys')]
    public function testEitherInputProducesTheSameCanonicalDsn(string $scheme, string $key): void
    {
        $expected = $this->escape($this->nativeDsn($scheme, $key));
        foreach (['user', 'password'] as $input) {
            $form   = $this->createDsnForm($scheme.'://default?region=eu');
            $values = $this->inputValues($form);
            $values[$input] = $key;
            $form->submit($values);

            $this->assertTrue($form->isSynchronized());
            $this->assertSame($expected, $form->getData());
            $this->assertSame($scheme.'://default?region=eu', $this->savedDsn);
        }
    }

    public static function singleKeys(): iterable
    {
        foreach (['future+api', 'password+api'] as $scheme) {
            foreach (['TEST_KEY', 'part one+two:%/@', '0'] as $key) {
                yield $scheme.' '.$key => [$scheme, $key];
            }
        }
    }

    public function testNewUserKeyReplacesTheMaskedLegacyKey(): void
    {
        $form             = $this->createDsnForm('future+api://OLD_KEY@default?region=eu');
        $values           = $this->inputValues($form);
        $values['user']   = 'NEW_KEY';
        $form->submit($values);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame('future+api://NEW_KEY@default?region=eu', $form->getData());
    }

    #[DataProvider('transportChanges')]
    public function testNewUserKeyReplacesMaskWhenChangingTransport(string $previous, string $scheme): void
    {
        $form             = $this->createDsnForm($previous);
        $values           = $this->inputValues($form);
        $values['scheme'] = $scheme;
        $values['user']   = 'NEW_KEY';
        $form->submit($values);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame($this->nativeDsn($scheme, 'NEW_KEY'), $form->getData());
    }

    #[DataProvider('transportChanges')]
    public function testNewPasswordKeyReplacesInheritedUserWhenChangingTransport(string $previous, string $scheme): void
    {
        $form               = $this->createDsnForm($previous);
        $values             = $this->inputValues($form);
        $values['scheme']   = $scheme;
        $values['password'] = 'NEW_KEY';
        $form->submit($values);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame($this->nativeDsn($scheme, 'NEW_KEY'), $form->getData());
    }

    #[DataProvider('formattedReplacementKeys')]
    public function testFormattedSingleKeyValidatesFreshPasswordWithoutUserFallback(string $previousUser, string $password, bool $valid): void
    {
        $form               = $this->createDsnForm('smtp://'.$previousUser.':OLD_PASSWORD@default?region=eu', validateDsn: true);
        $values             = $this->inputValues($form);
        $values['scheme']   = 'formatted+api';
        $values['password'] = $password;
        $form->submit($values);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame('formatted+api://'.$password.'@default?region=eu', $form->getData());
        $this->assertSame($valid, $form->isValid());
        if (!$valid) {
            $this->assertSame(['Malformed API key'], array_map(
                static fn (\Symfony\Component\Form\FormError $error): string => $error->getMessage(),
                iterator_to_array($form->getErrors(true)),
            ));
        }
    }

    public static function formattedReplacementKeys(): iterable
    {
        yield 'valid password overrides malformed inherited login' => ['alice', 'KEY_NEW', true];
        yield 'valid password overrides an old valid key' => ['KEY_OLD', 'KEY_NEW', true];
        yield 'invalid password cannot reuse old valid key' => ['KEY_OLD', 'bad', false];
    }

    public function testFormattedKeyPreviewMasksTheActualNativeUserSlot(): void
    {
        $form = $this->createDsnForm('formatted+api://KEY_EXISTING@default');
        $view = $form->createView();
        $this->assertSame('', $view['user']->vars['value']);
        $this->assertSame('🔒', $view['password']->vars['value']);
        $this->assertSame('formatted+api://SECRET@default', (string) $view->vars['currentDsn']);
        $this->assertSame('formatted+api://KEY_EXISTING@default', $this->savedDsn);
    }

    public function testPreviewCannotExposePasswordMovedFromATwoFieldDisplay(): void
    {
        $stored = 'formatted+api://old:KEY_EXISTING@default';
        $form = $this->createDsnForm($stored);
        $view = $form->createView();
        $this->assertSame('🔒', $view['password']->vars['value']);
        $this->assertSame('formatted+api://SECRET@default', (string) $view->vars['currentDsn']);
        $this->assertStringNotContainsString('KEY_EXISTING', (string) $view->vars['currentDsn']);
        $this->assertSame($stored, $this->savedDsn);
    }

    public function testExplicitUserKeyReplacesMaskWhenDisplayRetainsBothFields(): void
    {
        $form = $this->createDsnForm('formatted+api://old:KEY_OLD@default', validateDsn: true);
        $values = $this->inputValues($form);
        $this->assertSame('old', $values['user']);
        $this->assertSame('🔒', $values['password']);
        $values['user'] = 'KEY_NEW';
        $form->submit($values);

        $this->assertTrue($form->isValid());
        $this->assertSame('formatted+api://KEY_NEW@default', $form->getData());
    }

    public function testMalformedUserReplacementCannotFallBackToTheSavedKey(): void
    {
        $form = $this->createDsnForm('formatted+api://old:KEY_OLD@default', validateDsn: true);
        $values = $this->inputValues($form);
        $values['user'] = 'bad';
        $form->submit($values);

        $this->assertTrue($form->isSynchronized());
        $this->assertFalse($form->isValid());
        $this->assertSame('formatted+api://bad@default', $form->getData());
        $this->assertSame(['Malformed API key'], array_map(
            static fn (\Symfony\Component\Form\FormError $error): string => $error->getMessage(),
            iterator_to_array($form->getErrors(true)),
        ));
    }

    public function testAmbiguousUserEditMatchingSavedPasswordPreservesBothFields(): void
    {
        $form = $this->createDsnForm('either+api://first:second@default');
        $values = $this->inputValues($form);
        $values['user'] = 'second';
        $form->submit($values);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame('either+api://second:second@default', $form->getData());
    }

    #[DataProvider('ambiguousSingleKeyConfigurations')]
    public function testSingleSavedKeyInAmbiguousTransportIsReplacedFromUser(string $saved): void
    {
        $form = $this->createDsnForm($saved);
        $values = $this->inputValues($form);
        $this->assertSame('', $values['user']);
        $this->assertSame('🔒', $values['password']);
        $values['user'] = 'NEW_KEY';
        $form->submit($values);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame('either+api://NEW_KEY@default', $form->getData());
    }

    public static function ambiguousSingleKeyConfigurations(): iterable
    {
        yield 'saved User only' => ['either+api://OLD_KEY@default'];
        yield 'saved Password only' => ['either+api://:OLD_KEY@default'];
    }

    #[DataProvider('formattedAmbiguousSingleKeyEdits')]
    public function testAmbiguousSingleKeyReplacementUsesSavedShapeBeforeValidation(string $saved, string $replacement, bool $valid): void
    {
        $form = $this->createDsnForm($saved, validateDsn: true);
        $values = $this->inputValues($form);
        $values['user'] = $replacement;
        $form->submit($values);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame('formatted-either+api://'.$replacement.'@default', $form->getData());
        $this->assertSame($valid, $form->isValid());
        if (!$valid) {
            $this->assertSame(['Malformed API key'], array_map(
                static fn (\Symfony\Component\Form\FormError $error): string => $error->getMessage(),
                iterator_to_array($form->getErrors(true)),
            ));
        }
    }

    public static function formattedAmbiguousSingleKeyEdits(): iterable
    {
        foreach (['KEY_OLD', ':KEY_OLD'] as $saved) {
            yield $saved.' valid' => ['formatted-either+api://'.$saved.'@default', 'KEY_NEW', true];
            yield $saved.' invalid' => ['formatted-either+api://'.$saved.'@default', 'bad', false];
        }
    }

    #[DataProvider('ambiguousSingleKeyConfigurations')]
    public function testUneditedAmbiguousSingleKeyKeepsItsSavedNativeSlot(string $saved): void
    {
        $form = $this->createDsnForm($saved);
        $this->assertSame(str_replace('OLD_KEY', 'SECRET', $saved), (string) $form->createView()->vars['currentDsn']);
        $values = $this->inputValues($form);
        $this->assertSame('', $values['user']);
        $this->assertSame('🔒', $values['password']);
        $form->submit($values);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame($saved, $form->getData());
    }

    public function testAmbiguousTwoFieldUserEditRetainsItsSavedPassword(): void
    {
        $form = $this->createDsnForm('either+api://first:second@default');
        $values = $this->inputValues($form);
        $values['user'] = 'changed';
        $form->submit($values);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame('either+api://changed:second@default', $form->getData());
    }

    public function testChangingOnlyPortCannotReuseThePasswordMask(): void
    {
        $form           = $this->createDsnForm('future+api://OLD_KEY@default:443?region=eu');
        $values         = $this->inputValues($form);
        $values['port'] = '8443';
        $form->submit($values);

        $this->assertFalse($form->isSynchronized());
        $this->assertSame('future+api://OLD_KEY@default:443?region=eu', $this->savedDsn);
    }

    public function testFreshPasswordCanReplaceTheKeyWhenOnlyPortChanges(): void
    {
        $form               = $this->createDsnForm('future+api://OLD_KEY@default:443?region=eu');
        $values             = $this->inputValues($form);
        $values['port']     = '8443';
        $values['password'] = 'NEW_KEY';
        $form->submit($values);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame('future+api://NEW_KEY@default:8443?region=eu', $form->getData());
    }

    #[DataProvider('transportChanges')]
    public function testAnInheritedUserIsNotAReplacementApiKey(string $previous, string $scheme): void
    {
        $form             = $this->createDsnForm($previous);
        $values           = $this->inputValues($form);
        $values['scheme'] = $scheme;
        $form->submit($values);

        $this->assertFalse($form->isSynchronized());
        $this->assertSame($previous, $this->savedDsn);
    }

    public function testChangingApiTransportToSmtpRequiresFreshCredentials(): void
    {
        $form = $this->createDsnForm('future+api://OLD_KEY@default?region=eu');
        $values = $this->inputValues($form);
        $values['scheme'] = 'smtp';
        $values['user'] = 'alice';
        $form->submit($values);

        $this->assertFalse($form->isSynchronized());
        $this->assertSame('future+api://OLD_KEY@default?region=eu', $this->savedDsn);
    }

    public function testChangingServerRequiresFreshCredentials(): void
    {
        $form = $this->createDsnForm('future+api://OLD_KEY@default?region=eu');
        $values = $this->inputValues($form);
        $values['host'] = 'other.example.invalid';
        $form->submit($values);

        $this->assertFalse($form->isSynchronized());
    }

    public function testFreshSmtpCredentialsCanReplaceAnApiTransport(): void
    {
        $form = $this->createDsnForm('future+api://OLD_KEY@default?region=eu');
        $values = $this->inputValues($form);
        $values['scheme'] = 'smtp';
        $values['user'] = 'alice';
        $values['password'] = 'FRESH_PASSWORD';
        $form->submit($values);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame('smtp://alice:FRESH_PASSWORD@default?region=eu', $form->getData());
    }

    public static function transportChanges(): iterable
    {
        foreach (['smtp://alice:OLD_PASSWORD@default?region=eu', 'ses+api://alice:OLD_PASSWORD@default?region=eu'] as $previous) {
            foreach (['future+api', 'password+api'] as $scheme) {
                yield [$previous, $scheme];
            }
        }
    }

    public function testFactoryCreateRemainsOverridable(): void
    {
        $parameters = $this->createStub(CoreParametersHelper::class);
        $factory    = new class($parameters, new EscapeTransformer([])) extends DsnTransformerFactory {
            public int $calls = 0;

            public function create(string $configKey, bool $allowEmpty): DsnTransformer
            {
                ++$this->calls;

                return parent::create($configKey, $allowEmpty);
            }
        };
        $formFactory = \Symfony\Component\Form\Forms::createFormFactoryBuilder()
            ->addExtensions([new ValidatorExtension(Validation::createValidator()), new PreloadedExtension([
                new DsnType($factory, $parameters),
            ], [])])->getFormFactory();
        $form = $formFactory->createNamed('mailer_dsn', DsnType::class, 'future+api://KEY@default', [
            'credential_transformer' => $this->credentialTransformer,
        ]);

        $this->assertSame(1, $factory->calls);
        $this->assertNull($form->get('user')->getData());
        $this->assertSame('🔒', $form->get('password')->getData());
    }

    public function testNewPasswordKeyReplacesTheMaskedLegacyKey(): void
    {
        $form               = $this->createDsnForm('future+api://OLD_KEY@default?region=eu');
        $values             = $this->inputValues($form);
        $values['password'] = 'NEW_KEY';
        $form->submit($values);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame('future+api://NEW_KEY@default?region=eu', $form->getData());
    }

    public function testOldPasswordOnlyConfigIsHiddenAndCanonicalizedOnlyOnSave(): void
    {
        $stored = 'future+api://:KEY@default?region=eu';
        $form   = $this->createDsnForm($stored);
        $this->assertSame($stored, $this->savedDsn);
        $this->assertNull($form->get('user')->getData());
        $this->assertSame('🔒', $form->get('password')->getData());
        $form->submit($this->inputValues($form));

        $this->assertSame('future+api://KEY@default?region=eu', $form->getData());
    }

    #[DataProvider('ordinaryDsns')]
    public function testOtherCredentialsAreNotReclassified(string $stored, ?string $user): void
    {
        $form = $this->createDsnForm($stored);
        $this->assertSame($user, $form->get('user')->getData());
        $form->submit($this->inputValues($form));

        $this->assertTrue($form->isSynchronized());
        $this->assertSame($stored, $form->getData());
    }

    public static function ordinaryDsns(): iterable
    {
        yield 'SMTP' => ['smtp://user:secret@default', 'user'];
        yield 'SMTP suffix' => ['future+smtp://user@default', 'user'];
        yield 'two credentials' => ['ses+api://user:secret@default', 'user'];
        yield 'unknown factory' => ['unknown+api://KEY@default', 'KEY'];
        yield 'anonymous transport' => ['anonymous+api://value@default', 'value'];
    }

    public function testTwoCredentialTransportRetainsSavedPasswordWhenUserChanges(): void
    {
        $form           = $this->createDsnForm('ses+api://old:secret@default');
        $values         = $this->inputValues($form);
        $values['user'] = 'new';
        $form->submit($values);

        $this->assertSame('ses+api://new:secret@default', $form->getData());
    }

    #[DataProvider('legacyBothFields')]
    public function testLegacyBothFieldsKeepTheNativeEffectiveKey(string $stored, string $expected): void
    {
        $form = $this->createDsnForm($stored);
        $this->assertSame($stored, $this->savedDsn);
        $this->assertNull($form->get('user')->getData());
        $form->submit($this->inputValues($form));

        $this->assertSame($expected, $form->getData());
    }

    public static function legacyBothFields(): iterable
    {
        yield ['future+api://LIVE:unused@default', 'future+api://LIVE@default'];
        yield ['password+api://unused:LIVE@default', 'password+api://:LIVE@default'];
    }

    public function testAmbiguousFactoryDoesNotDiscardDistinctCredentials(): void
    {
        $stored = 'either+api://first:second@default';
        $form   = $this->createDsnForm($stored);
        $form->submit($this->inputValues($form));

        $this->assertSame($stored, $form->getData());
    }

    public function testOtherDsnFieldsRequireExplicitOptIn(): void
    {
        $this->savedDsn = 'future+api://KEY@default';
        $form = $this->factory->createNamed('other_dsn', DsnType::class, $this->savedDsn);

        $this->assertSame('KEY', $form->get('user')->getData());
        $this->assertNull($form->get('password')->getData());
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

    private function createDsnForm(string $stored, bool $validateDsn = false): FormInterface
    {
        $this->savedDsn = $stored;

        return $this->factory->createNamed('mailer_dsn', DsnType::class, $stored, [
            'credential_transformer' => $this->credentialTransformer,
            'constraints' => $validateDsn ? [new \Mautic\EmailBundle\Validator\Dsn()] : [],
        ]);
    }

    private function nativeDsn(string $scheme, string $key): string
    {
        return (string) new MauticDsn($scheme, 'default', 'future+api' === $scheme ? $key : null, 'password+api' === $scheme ? $key : null, options: ['region' => 'eu']);
    }

    private function escape(string $dsn): string
    {
        return (new EscapeTransformer([]))->reverseTransform($dsn);
    }
}

final readonly class CredentialShapeTransportFactory implements TransportFactoryInterface
{
    public function __construct(
        private string $scheme,
        private string $mode,
    ) {
    }

    public function supports(Dsn $dsn): bool
    {
        return $dsn->getScheme() === $this->scheme;
    }

    public function create(Dsn $dsn): TransportInterface
    {
        if (in_array($this->mode, ['either', 'formatted-either'], true) && null === $dsn->getUser() && null === $dsn->getPassword()) {
            throw new IncompleteDsnException('Credential is not set');
        }
        if (in_array($this->mode, ['user', 'both', 'formatted-user'], true) && null === $dsn->getUser()) {
            throw new IncompleteDsnException('User is not set');
        }
        if (in_array($this->mode, ['password', 'both'], true) && null === $dsn->getPassword()) {
            throw new IncompleteDsnException('Password is not set');
        }

        if ('formatted-user' === $this->mode && !str_starts_with((string) $dsn->getUser(), 'KEY_')) {
            throw new \Symfony\Component\Mailer\Exception\InvalidArgumentException('Malformed API key');
        }

        if ('formatted-either' === $this->mode && !str_starts_with((string) ($dsn->getPassword() ?? $dsn->getUser()), 'KEY_')) {
            throw new \Symfony\Component\Mailer\Exception\InvalidArgumentException('Malformed API key');
        }

        return new NullTransport();
    }
}
