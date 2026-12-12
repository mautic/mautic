<?php

declare(strict_types=1);

namespace Mautic\ConfigBundle\Tests\Event;

use Mautic\ConfigBundle\Event\ConfigBuilderEvent;
use Mautic\CoreBundle\Tests\CommonMocks;
use PHPUnit\Framework\Attributes\DataProvider;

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

    /**
     * @param array<string, mixed> $bundles
     * @param array<string, mixed> $expected
     */
    #[DataProvider('provideBundleParameters')]
    public function testGetParametersFromConfig(array $bundles, string $bundle, array $expected): void
    {
        $bundleHelper = $this->getBundleHelperMock();
        $bundleHelper->method('getMauticBundles')->willReturn($bundles);
        $event = new ConfigBuilderEvent($bundleHelper);

        $this->assertSame($expected, $event->getParametersFromConfig($bundle));
        $this->assertSame($expected, $event->getParametersFromConfig($bundle));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, array<string, mixed>}>
     */
    public static function provideBundleParameters(): iterable
    {
        yield 'missing parameters' => [['TestBundle' => ['config' => []]], 'TestBundle', []];
        yield 'missing config' => [['TestBundle' => []], 'TestBundle', []];
        yield 'unknown bundle' => [[], 'UnknownBundle', []];
        yield 'preserves parameters' => [
            ['TestBundle' => ['config' => ['parameters' => ['enabled' => false, 'limit' => 0]]]],
            'TestBundle',
            ['enabled' => false, 'limit' => 0],
        ];
    }

    protected function initEvent(): ConfigBuilderEvent
    {
        return new ConfigBuilderEvent($this->getBundleHelperMock());
    }
}
