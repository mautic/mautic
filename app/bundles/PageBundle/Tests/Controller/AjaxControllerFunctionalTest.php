<?php

declare(strict_types=1);

namespace Mautic\PageBundle\Tests\Controller;

use Mautic\CoreBundle\Event\EntityTogglePublishEvent;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PageBundle\Entity\Page;
use Mautic\PageBundle\Entity\PageRepository;
use Mautic\PageBundle\Event\PageBuilderEvent;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;

final class AjaxControllerFunctionalTest extends MauticMysqlTestCase
{
    public function testGetAbTestFormRendersForm(): void
    {
        $this->getService(EventDispatcherInterface::class)
            ->addListener(PageBuilderEvent::class, static function (PageBuilderEvent $event): void {
                $event->addAbTestWinnerCriteria('test.criteria', [
                    'group'    => 'test',
                    'label'    => 'test',
                    'event'    => 'test.event',
                    'formType' => TextType::class,
                ]);
            });

        $this->setCsrfHeader();
        $this->client->xmlHttpRequest(Request::METHOD_POST, '/s/ajax', [
            'action' => 'page:getAbTestForm',
            'abKey'  => 'test.criteria',
        ]);
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $response['success']);
        $this->assertStringContainsString('name="page[variantSettings][properties]"', (string) $response['html']);
        $this->assertStringNotContainsString('_token', (string) $response['html'], 'The main form has its own CSRF token.');
    }

    public function testGetBuilderTokensAction(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/ajax?action=page:getBuilderTokens');
        self::assertResponseIsSuccessful();
        $response = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertArrayHasKey('tokens', $response);
        $this->assertArrayHasKey('{pagetitle}', $response['tokens']);
        $this->assertArrayHasKey('{langbar}', $response['tokens']);
        $this->assertArrayHasKey('{today}', $response['tokens']);
    }

    public function testTogglePublishEventIsDispatched(): void
    {
        $dispatchedEvent = null;

        $this->getService(EventDispatcherInterface::class)
            ->addListener(EntityTogglePublishEvent::class, function (EntityTogglePublishEvent $event) use (&$dispatchedEvent): void {
                $dispatchedEvent = $event;
            });

        $page = new Page();
        $page->setTitle('TestPage');
        $page->setAlias($page->getTitle());
        $page->setIsPublished(true);
        $this->em->persist($page);
        $this->em->flush();
        $this->em->clear();

        $this->client->request(Request::METHOD_POST, '/s/ajax', [
            'action' => 'togglePublishStatus',
            'model'  => 'page',
            'id'     => $page->getId(),
        ]);
        $this->assertResponseIsSuccessful();

        $page = $this->getService(PageRepository::class)->find($page->getId());
        $this->assertInstanceOf(Page::class, $page);
        $this->assertFalse($page->isPublished(), 'The page should not be published.');
        $this->assertInstanceOf(EntityTogglePublishEvent::class, $dispatchedEvent, 'The event should have been dispatched.');
        $this->assertInstanceOf(Page::class, $dispatchedEvent->getEntity());
        $this->assertSame($page->getId(), $dispatchedEvent->getEntity()->getId(), 'The page entity should match the one in the request.');
    }
}
