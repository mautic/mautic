<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Form\Type;

use Mautic\CoreBundle\Factory\IpLookupFactory;
use Mautic\CoreBundle\Form\Type\ConfigType;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\LanguageHelper;
use Mautic\CoreBundle\IpLookup\InternetDataLookup;
use Mautic\CoreBundle\Shortener\Shortener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ConfigTypeIpLookupAttributionTest extends TestCase
{
    public function testAttributionIsTranslated(): void
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->expects($this->once())
            ->method('trans')
            ->with('mautic.core.ip_lookup.internetdata.attribution')
            ->willReturn('Translated attribution');

        $configType = new ConfigType(
            $translator,
            $this->createStub(LanguageHelper::class),
            $this->createStub(IpLookupFactory::class),
            new InternetDataLookup('mockApiKey'),
            $this->createStub(Shortener::class),
            $this->createStub(CoreParametersHelper::class),
        );

        $view = new FormView();
        $configType->buildView($view, $this->createStub(FormInterface::class), []);

        $this->assertSame('Translated attribution', $view->vars['ipLookupAttribution']);
    }
}
