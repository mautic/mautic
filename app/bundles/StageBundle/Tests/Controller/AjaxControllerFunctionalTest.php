<?php

declare(strict_types=1);

namespace Mautic\StageBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\StageBundle\Event\StageBuilderEvent;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;

final class AjaxControllerFunctionalTest extends MauticMysqlTestCase
{
    /**
     * Separate process, as StageModel::getStageActions() keeps the actions in a static variable.
     */
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testGetActionFormRendersForm(): void
    {
        $this->getService(EventDispatcherInterface::class)
            ->addListener(StageBuilderEvent::class, static function (StageBuilderEvent $event): void {
                $event->addAction('test.action', [
                    'group'    => 'test',
                    'label'    => 'test',
                    'formType' => TextType::class,
                ]);
            });

        $this->setCsrfHeader();
        $this->client->xmlHttpRequest(Request::METHOD_POST, '/s/ajax', [
            'action'     => 'stage:getActionForm',
            'actionType' => 'test.action',
        ]);
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $response['success']);
        $this->assertStringContainsString('name="stage[properties]"', (string) $response['html']);
        $this->assertStringNotContainsString('_token', (string) $response['html'], 'The main form has its own CSRF token.');
    }
}
