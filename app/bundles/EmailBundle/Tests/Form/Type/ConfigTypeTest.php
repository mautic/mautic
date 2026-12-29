<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Form\Type;

use Mautic\ConfigBundle\Form\DataTransformer\DsnTransformer;
use Mautic\ConfigBundle\Form\DataTransformer\DsnTransformerFactory;
use Mautic\ConfigBundle\Form\Type\DsnType;
use Mautic\ConfigBundle\Form\Type\EscapeTransformer;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\EmailBundle\Form\Type\ConfigMonitoredEmailType;
use Mautic\EmailBundle\Form\Type\ConfigMonitoredMailboxesType;
use Mautic\EmailBundle\Form\Type\ConfigType;
use Mautic\EmailBundle\Helper\EmailValidator;
use Mautic\EmailBundle\Mailer\Transport\TransportFactory;
use Mautic\EmailBundle\MonitoredEmail\Mailbox;
use Mautic\EmailBundle\Validator\DsnValidator;
use Mautic\EmailBundle\Validator\EmailOrEmailTokenListValidator;
use Mautic\LeadBundle\Validator\CustomFieldValidator;
use Mautic\PageBundle\Entity\PageRepository;
use Mautic\PageBundle\Form\Type\PreferenceCenterListType;
use Mautic\PageBundle\Model\PageModel;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\PreloadedExtension;
use Symfony\Component\Form\Test\TypeTestCase;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ConfigTypeTest extends TypeTestCase
{
    private Mailbox&MockObject $mailbox;

    protected function getExtensions(): array
    {
        // Some local environments do not have ext-imap loaded, but Mailbox uses these
        // constants in method signatures and class loading fails without them.
        defined('SORTARRIVAL') || define('SORTARRIVAL', 0);
        defined('SE_UID') || define('SE_UID', 1);
        defined('FT_PEEK') || define('FT_PEEK', 2);

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $repoMock = $this->createMock(PageRepository::class);
        $repoMock->method('getPageList')->willReturn([]);

        $pageModelMock = $this->createMock(PageModel::class);
        $pageModelMock->method('getRepository')->willReturn($repoMock);

        $permsMock = $this->createMock(CorePermissions::class);
        $permsMock->method('isGranted')->willReturn(false);

        $dsnTransformerFactoryMock = $this->createMock(DsnTransformerFactory::class);
        $dsnTransformerFactoryMock->method('create')->willReturnCallback(
            fn (string $configKey, bool $allowEmpty): DsnTransformer => new DsnTransformer(
                $this->createStub(CoreParametersHelper::class),
                new EscapeTransformer([]),
                '',
                false
            )
        );

        $dsnType              = new DsnType(
            $dsnTransformerFactoryMock,
            $this->createStub(CoreParametersHelper::class),
        );

        $configType                     = new ConfigType($translator);
        $preferenceCenterList           = new PreferenceCenterListType($pageModelMock, $permsMock);
        $configMonitoredEmail           = new ConfigMonitoredEmailType(new EventDispatcher());
        $this->mailbox                  = $this->createMock(Mailbox::class);
        $this->mailbox->method('isConfigured')->willReturn(true);
        $this->mailbox->expects($this->never())->method('getListingFolders');
        $configMonitoredMailboxes       = new ConfigMonitoredMailboxesType($this->mailbox);
        $dsnValidator                   = new DsnValidator($this->createStub(TransportFactory::class));
        $emailOrEmailTokenListValidator = new EmailOrEmailTokenListValidator($this->createStub(EmailValidator::class), $this->createStub(CustomFieldValidator::class));
        $validator                      = Validation::createValidatorBuilder()
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([
                DsnValidator::class                   => $dsnValidator,
                EmailOrEmailTokenListValidator::class => $emailOrEmailTokenListValidator,
            ]))
            ->getValidator();

        return [
            new ValidatorExtension($validator),
            new PreloadedExtension([$configType, $dsnType, $preferenceCenterList, $configMonitoredEmail, $configMonitoredMailboxes], []),
        ];
    }

    public function testNewConfigFieldsArePresentInForm(): void
    {
        $form = $this->factory->create(ConfigType::class, []);

        $this->assertTrue($form->has('email_default_preference_center_id'), 'email_default_preference_center_id field is missing');
        $this->assertTrue($form->has('email_default_utm_source'), 'email_default_utm_source field is missing');
        $this->assertTrue($form->has('email_default_utm_medium'), 'email_default_utm_medium field is missing');
        $this->assertTrue($form->has('email_default_utm_campaign'), 'email_default_utm_campaign field is missing');
        $this->assertTrue($form->has('email_default_utm_content'), 'email_default_utm_content field is missing');
    }

    public function testUtmFieldsAreTextTypeAndNotRequired(): void
    {
        $form = $this->factory->create(ConfigType::class, []);

        foreach (['email_default_utm_source', 'email_default_utm_medium', 'email_default_utm_campaign', 'email_default_utm_content'] as $field) {
            $child = $form->get($field);
            $this->assertInstanceOf(TextType::class, $child->getConfig()->getType()->getInnerType(), "{$field} should be TextType");
            $this->assertFalse($child->getConfig()->getOption('required'), "{$field} should not be required");
        }
    }

    public function testPreferenceCenterFieldIsNotMultipleAndNotRequired(): void
    {
        $form  = $this->factory->create(ConfigType::class, []);
        $field = $form->get('email_default_preference_center_id');

        $this->assertFalse($field->getConfig()->getOption('multiple'), 'preference center field should have multiple=false');
        $this->assertFalse($field->getConfig()->getOption('required'), 'preference center field should not be required');
    }

    public function testFormSubmitsUtmValuesCorrectly(): void
    {
        $form = $this->factory->create(ConfigType::class, []);

        $form->submit([
            'email_default_utm_source'   => 'newsletter',
            'email_default_utm_medium'   => 'email',
            'email_default_utm_campaign' => 'spring-promo',
            'email_default_utm_content'  => 'header-link',
        ]);

        $this->assertTrue($form->isSynchronized());
        $data = $form->getData();

        $this->assertSame('newsletter', $data['email_default_utm_source']);
        $this->assertSame('email', $data['email_default_utm_medium']);
        $this->assertSame('spring-promo', $data['email_default_utm_campaign']);
        $this->assertSame('header-link', $data['email_default_utm_content']);
    }

    public function testEscapedPasswordIsResolvedBeforeMailboxConfiguration(): void
    {
        $mailboxSettings = [];

        $this->mailbox
            ->expects($this->once())
            ->method('setMailboxSettings')
            ->willReturnCallback(function (array $settings) use (&$mailboxSettings): void {
                $mailboxSettings = $settings;
            });

        $this->factory->create(
            ConfigMonitoredMailboxesType::class,
            [
                'address'          => 'bounce@example.invalid',
                'host'             => '',
                'port'             => '993',
                'user'             => 'monitor',
                'password'         => 'abc%%def%%ghi',
                'override_settings' => true,
                'folder'           => 'INBOX',
            ],
            [
                'mailbox'          => 'EmailBundle_bounces',
                'default_folder'   => 'INBOX',
                'general_settings' => [],
            ]
        );

        $this->assertSame('abc%def%ghi', $mailboxSettings['password']);
    }

    public function testBuildingMonitoredMailboxFormKeepsTheExistingFolderWithoutConnectingToImap(): void
    {
        $form = $this->factory->create(
            ConfigMonitoredMailboxesType::class,
            [
                'host'     => 'imap.example.invalid',
                'port'     => '993',
                'user'     => 'monitor@example.invalid',
                'password' => 'invalid-password',
                'folder'   => 'Custom',
            ],
            [
                'mailbox'          => 'EmailBundle_bounces',
                'default_folder'   => 'INBOX',
                'general_settings' => [],
            ]
        );

        $this->assertTrue($form->has('folder'));
        $this->assertSame(
            ['INBOX' => 'INBOX', 'Trash' => 'Trash', 'Custom' => 'Custom'],
            $form->get('folder')->getConfig()->getOption('choices')
        );
    }

    public function testSubmittedFolderDiscoveredByConnectionTestCanBeSaved(): void
    {
        $form = $this->factory->create(
            ConfigMonitoredMailboxesType::class,
            [],
            [
                'mailbox'          => 'EmailBundle_bounces',
                'default_folder'   => 'INBOX',
                'general_settings' => [],
            ]
        );

        $form->submit(['folder' => 'Archive']);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame('Archive', $form->getData()['folder']);
    }

    public function testWhitespaceOnlyFolderDiscoveredByConnectionTestCanBeSaved(): void
    {
        $form = $this->factory->create(
            ConfigMonitoredMailboxesType::class,
            [],
            [
                'mailbox'          => 'EmailBundle_bounces',
                'default_folder'   => 'INBOX',
                'general_settings' => [],
            ]
        );

        $form->submit(['folder' => '   ']);

        $this->assertTrue($form->get('folder')->isSynchronized());
        $this->assertSame('   ', $form->getData()['folder']);
    }

    public function testConfiguredDefaultFolderIsAvailableWithoutConnectingToImap(): void
    {
        $form = $this->factory->create(
            ConfigMonitoredMailboxesType::class,
            [],
            [
                'mailbox'          => 'EmailBundle_bounces',
                'default_folder'   => 'Archive',
                'general_settings' => [],
            ]
        );

        $this->assertArrayHasKey('Archive', $form->get('folder')->getConfig()->getOption('choices'));
    }

    public function testSavedPercentFolderIsSelectedUsingItsUnescapedValue(): void
    {
        $builder = $this->factory->createBuilder(ConfigMonitoredMailboxesType::class, ['folder' => 'Archive%%2024%%'], [
            'mailbox' => 'EmailBundle_bounces', 'default_folder' => 'INBOX', 'general_settings' => [],
        ]);
        $builder->get('folder')->addModelTransformer(new EscapeTransformer([]));
        $form = $builder->getForm();
        $this->assertTrue($form->get('folder')->isSynchronized());
        $this->assertSame('Archive%2024%', $form->get('folder')->getViewData());
        $form->submit(['folder' => 'Archive%2024%']);
        $this->assertSame('Archive%%2024%%', $form->getData()['folder']);
    }

    public function testNewPercentFolderRetainsTheConfigurationTransformer(): void
    {
        $builder = $this->factory->createBuilder(ConfigMonitoredMailboxesType::class, [], [
            'mailbox' => 'EmailBundle_bounces', 'default_folder' => 'INBOX', 'general_settings' => [],
        ]);
        $transformer = new EscapeTransformer([]);
        $builder->get('folder')->addModelTransformer($transformer);
        $form = $builder->getForm();
        $form->submit(['folder' => 'Archive%unknown%']);
        $this->assertTrue($form->get('folder')->isSynchronized());
        $this->assertContains($transformer, $form->get('folder')->getConfig()->getModelTransformers());
        $this->assertSame('Archive%%unknown%%', $form->getData()['folder']);
    }

    public function testFolderNamedZeroIsAvailableWithoutConnectingToImap(): void
    {
        $savedFolderForm = $this->factory->create(
            ConfigMonitoredMailboxesType::class,
            ['folder' => '0'],
            [
                'mailbox'          => 'EmailBundle_bounces',
                'default_folder'   => 'INBOX',
                'general_settings' => [],
            ]
        );

        $defaultFolderForm = $this->factory->create(
            ConfigMonitoredMailboxesType::class,
            [],
            [
                'mailbox'          => 'EmailBundle_bounces',
                'default_folder'   => '0',
                'general_settings' => [],
            ]
        );

        $this->assertArrayHasKey('0', $savedFolderForm->get('folder')->getConfig()->getOption('choices'));
        $this->assertArrayHasKey('0', $defaultFolderForm->get('folder')->getConfig()->getOption('choices'));
    }
}
