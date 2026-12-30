<?php

declare(strict_types=1);

namespace Mautic\PageBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PageBundle\Entity\Page;
use Mautic\PageBundle\Entity\PageDraft;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;

final class PageDraftFunctionalTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        $this->configParams['page_draft_enabled'] = 'testPageDraftNotConfigured' !== $this->name();

        parent::setUp();
    }

    public function testPageDraftNotConfigured(): void
    {
        $page    = $this->createNewPage();
        $crawler = $this->client->request(Request::METHOD_GET, "/s/pages/edit/{$page->getId()}");
        $this->assertCount(0, $crawler->selectButton('Save as Draft'));
        $this->assertCount(0, $crawler->selectButton('Apply Draft'));
        $this->assertCount(0, $crawler->selectButton('Discard Draft'));
    }

    public function testPageDraftConfigured(): void
    {
        $page    = $this->createNewPage();
        $crawler = $this->client->request(Request::METHOD_GET, "/s/pages/edit/{$page->getId()}");

        $this->assertCount(1, $crawler->selectButton('Save as Draft'));
        $this->assertCount(0, $crawler->selectButton('Apply Draft'));
        $this->assertCount(0, $crawler->selectButton('Discard Draft'));
    }

    public function testCheckDraftInList(): void
    {
        $page    = $this->createNewPage();
        $crawler = $this->client->request(Request::METHOD_GET, '/s/pages');
        $this->assertStringNotContainsString('Has Draft', $crawler->filter('#app-content a[href="/s/pages/view/'.$page->getId().'"]')->html());
        $this->saveDraft($page);
        $crawler = $this->client->request(Request::METHOD_GET, '/s/pages');
        $this->assertStringContainsString('Has Draft', $crawler->filter('#app-content a[href="/s/pages/view/'.$page->getId().'"]')->html());
    }

    public function testPreviewDraft(): void
    {
        $page = $this->createNewPage();
        $this->saveDraft($page);
        $crawler = $this->client->request(Request::METHOD_GET, "/page/preview/{$page->getId()}");
        $this->assertSame('Test html', $crawler->filter('body')->text());

        $crawler = $this->client->request(Request::METHOD_GET, "/page/preview/{$page->getId()}/draft");
        $this->assertSame('Test html Draft', $crawler->filter('body')->text());
    }

    public function testSaveDraftAndApplyDraft(): void
    {
        $page = $this->createNewPage();
        $this->saveDraft($page);
        $this->applyDraft($page);
    }

    public function testDiscardDraft(): void
    {
        $page = $this->createNewPage();
        $this->saveDraft($page);
        $this->discardDraft($page);
    }

    /**
     * The HTML box and the Advanced tab follow the template of the draft being edited, not the template of the live page.
     */
    #[DataProvider('draftTemplateProvider')]
    public function testEditFormShowsCustomHtmlForCodeModeDraft(string $liveTemplate, string $draftTemplate, bool $isCustomHtmlShown): void
    {
        $page = $this->createNewPage();
        $page->setTemplate($liveTemplate);
        $draft = new PageDraft($page, 'Test html Draft', $draftTemplate);
        $page->setDraft($draft);
        $this->em->persist($draft);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, "/s/pages/edit/{$page->getId()}");

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('#custom-html-row'));
        $this->assertCount(1, $crawler->filter('#advanced-tab'));
        $this->assertCount($isCustomHtmlShown ? 0 : 1, $crawler->filter('#custom-html-row.hidden'));
        $this->assertCount($isCustomHtmlShown ? 0 : 1, $crawler->filter('#advanced-tab.hidden'));
    }

    /**
     * Live and draft templates, each pair with whether the HTML box and the Advanced tab are shown for it.
     *
     * @return iterable<string, array{string, string, bool}> the live template, the draft template, and whether the HTML box and the Advanced tab are shown
     */
    public static function draftTemplateProvider(): iterable
    {
        yield 'code mode draft of a theme page' => ['blank', 'mautic_code_mode', true];
        yield 'theme draft of a code mode page' => ['mautic_code_mode', 'blank', false];
    }

    private function applyDraft(Page $page): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, "/s/pages/edit/{$page->getId()}");
        $form    = $crawler->selectButton('Apply Draft')->form();
        $this->client->submit($form);
        self::assertResponseIsSuccessful();

        $pageDraft = $this->em->getRepository(PageDraft::class)->findOneBy(['page' => $page]);

        $this->assertNotInstanceOf(PageDraft::class, $pageDraft);
        $this->assertSame('Test html Draft', $page->getCustomHtml());
    }

    private function discardDraft(Page $page): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, "/s/pages/edit/{$page->getId()}");
        $form    = $crawler->selectButton('Discard Draft')->form();
        $this->client->submit($form);
        self::assertResponseIsSuccessful();

        $pageDraft = $this->em->getRepository(PageDraft::class)->findOneBy(['page' => $page]);

        $this->assertNotInstanceOf(PageDraft::class, $pageDraft);
        $this->assertSame('Test html', $page->getCustomHtml());
    }

    private function saveDraft(Page $page): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, "/s/pages/edit/{$page->getId()}");

        $form                          = $crawler->selectButton('Save as Draft')->form();
        $form['page[customHtml]']      = 'Test html Draft';
        $this->client->submit($form);
        self::assertResponseIsSuccessful();

        $pageDraft = $this->em->getRepository(PageDraft::class)->findOneBy(['page' => $page]);
        $this->assertInstanceOf(PageDraft::class, $pageDraft);
        $this->assertSame('Test html Draft', $pageDraft->getHtml());
        $this->assertSame('Test html', $page->getCustomHtml());
    }

    private function createNewPage(): Page
    {
        $pageObject = new Page();
        $pageObject->setIsPublished(true);
        $pageObject->setDateAdded(new \DateTime());
        $pageObject->setTitle('Page Test');
        $pageObject->setAlias('Page Test');
        $pageObject->setTemplate('blank');
        $pageObject->setCustomHtml('Test html');
        $pageObject->setLanguage('en');
        $this->em->persist($pageObject);
        $this->em->flush();

        return $pageObject;
    }
}
