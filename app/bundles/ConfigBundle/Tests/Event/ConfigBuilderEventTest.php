<?php

declare(strict_types=1);

namespace Mautic\ConfigBundle\Tests\Event;

use Mautic\ConfigBundle\Event\ConfigBuilderEvent;
use Mautic\CoreBundle\Tests\CommonMocks;

final class ConfigBuilderEventTest extends CommonMocks
{
    public function testAddForm(): void
    {
        $event = $this->initEvent();
        $form  = ['formAlias' => 'testform'];
        $event->addForm($form);

        $forms = $event->getForms();

        $this->assertEquals($form, $forms[$form['formAlias']]);
    }

    public function testRemoveForm(): void
    {
        $event = $this->initEvent();
        $form  = ['formAlias' => 'testform'];

        $event->addForm($form);

        $result = $event->removeForm($form['formAlias']);
        $forms  = $event->getForms();

        $this->assertSame([], $forms);
        $this->assertTrue($result);
    }

    public function testGetParametersFromConfigHandlesBundlesWithoutParameters(): void
    {
        $bundleHelper = $this->getBundleHelperMock();
        $bundleHelper->expects($this->once())
            ->method('getMauticBundles')
            ->with(true)
            ->willReturn([
                'MauticConfigBundleTestMissingParameters' => ['config' => []],
                'MauticConfigBundleTestWithParameters'    => ['config' => ['parameters' => ['foo' => 'bar']]],
            ]);

        $event = new ConfigBuilderEvent($bundleHelper);

        $this->assertSame([], $event->getParametersFromConfig('MauticConfigBundleTestMissingParameters'));
        $this->assertSame(['foo' => 'bar'], $event->getParametersFromConfig('MauticConfigBundleTestWithParameters'));
    }

    protected function initEvent(): ConfigBuilderEvent
    {
        return new ConfigBuilderEvent($this->getBundleHelperMock());
    }
}
