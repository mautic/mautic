<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;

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

    /**
     * @param array<string, string> $variables
     */
    #[DataProvider('provideOffcanvasLabels')]
    public function testOffcanvasWithoutHeadingNeverHasEmptyLabel(array $variables, ?string $expected): void
    {
        $html = self::getContainer()->get(Environment::class)->render(
            '@MauticCore/Components/offcanvas.html.twig',
            ['id' => 'panel'] + $variables
        );

        $this->assertSame($expected, new Crawler($html)->filter('#panel')->attr('aria-label'));
    }

    /**
     * @return iterable<string, array{array<string, string>, ?string}>
     */
    public static function provideOffcanvasLabels(): iterable
    {
        yield 'with a label' => [['offcanvasAriaLabel' => 'Details'], 'Details'];
        yield 'without a label' => [[], null];
    }
}
