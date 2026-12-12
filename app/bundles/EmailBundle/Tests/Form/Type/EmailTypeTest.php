<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Form\Type;

use Doctrine\ORM\EntityManager;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\ThemeHelperInterface;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Form\Type\EmailType;
use Mautic\EmailBundle\Helper\EmailConfigInterface;
use Mautic\EmailBundle\Helper\EmailDefaultsHelper;
use Mautic\StageBundle\Entity\StageRepository;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EmailTypeTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @var MockObject&FormBuilderInterface
     */
    private MockObject $formBuilder;

    private EmailType $form;

    /**
     * @var MockObject&ThemeHelperInterface
     */
    private MockObject $themeHelper;

    protected function setUp(): void
    {
        parent::setUp();

        $translator                 = $this->createMock(TranslatorInterface::class);
        $this->formBuilder          = $this->createMock(FormBuilderInterface::class);
        $corePermissions            = $this->createMock(CorePermissions::class);
        $this->themeHelper          = $this->createMock(ThemeHelperInterface::class);
        $emailConfig                = $this->createMock(EmailConfigInterface::class);
        $this->form                 = new EmailType(
            $translator,
            $this->createStub(EntityManager::class),
            $this->createStub(CoreParametersHelper::class),
            $this->themeHelper,
            $corePermissions,
            $emailConfig,
            $this->createStub(EmailDefaultsHelper::class),
            $this->createStub(StageRepository::class),
        );

        $this->formBuilder->method('create')->willReturnSelf();
        $this->formBuilder->method('addModelTransformer')->willReturnSelf();
        $corePermissions->method('hasPublishAccessForEntity')->willReturn(true);
        $translator->method('trans')->willReturn('translated');
        $emailConfig->method('isDraftEnabled')->willReturn(false);
    }

    public function testBuildForm(): void
    {
        $options          = ['data' => new Email()];
        $names            = [];
        $sendToDncOptions = [];
        $customHtmlOptions = [];
        $this->expectThemeHelper();

        $this->formBuilder->method('add')
            ->willReturnCallback(
                function (string|FormBuilderInterface $name, ?string $type = null, array $fieldOptions = []) use (&$names, &$sendToDncOptions, &$customHtmlOptions): FormBuilderInterface {
                    $names[] = $name;
                    if ('customHtml' === $name) {
                        $customHtmlOptions = $fieldOptions;
                    }
                    if ('sendToDnc' === $name) {
                        $sendToDncOptions = $fieldOptions;
                    }

                    return $this->formBuilder;
                }
            );

        $this->form->buildForm($this->formBuilder, $options);

        $this->assertContains('buttons', $names);
        $this->assertTrue($customHtmlOptions['error_bubbling']);
        $this->assertSame('btn btn-danger', $sendToDncOptions['attr']['data-confirm-btn-class']);
    }

    private function expectThemeHelper(): void
    {
        $this->themeHelper
            ->expects($this->once())
            ->method('getCurrentTheme')
            ->with('blank', 'email')
            ->willReturn('blank');
    }
}
