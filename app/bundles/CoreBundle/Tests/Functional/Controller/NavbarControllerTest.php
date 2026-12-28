<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;
use Twig\Error\RuntimeError;

final class NavbarControllerTest extends MauticMysqlTestCase
{
    public function testGlobalSearchButtonTargetsItsModal(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/dashboard');

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('button.search-button[data-bs-toggle="modal"][data-bs-target="#gsearchModal"]'));
        $this->assertCount(1, $crawler->filter('#gsearchModal.modal'));
    }

    public function testSearchCommandsOpenInNamedOffcanvas(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/dashboard');

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('[data-bs-toggle="offcanvas"][data-bs-target="#searchCommandsPanel"]'));
        $this->assertCount(1, $crawler->filter('#searchCommandsPanel.offcanvas[aria-labelledby="searchCommandsPanel-heading"] #specificCommandsAccordion'));
        $this->assertNotSame('', trim($crawler->filter('#searchCommandsPanel-heading')->text()));
    }

    public function testOffcanvasWithoutHeadingUsesItsAriaLabel(): void
    {
        $html = $this->renderOffcanvas(['offcanvasAriaLabel' => 'Details']);

        $this->assertSame('Details', new Crawler($html)->filter('#panel')->attr('aria-label'));
    }

    public function testOffcanvasWithoutAnyNameFailsToRender(): void
    {
        $this->expectException(RuntimeError::class);
        $this->expectExceptionMessageMatches('/offcanvasAriaLabel/');

        $this->renderOffcanvas([]);
    }

    /**
     * @param array<string, string> $variables
     */
    private function renderOffcanvas(array $variables): string
    {
        return self::getContainer()->get(Environment::class)->render(
            '@MauticCore/Components/offcanvas.html.twig',
            ['id' => 'panel'] + $variables
        );
    }
}
