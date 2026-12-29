<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Controller;

use Mautic\CategoryBundle\Entity\Category;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PageBundle\Entity\Page;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

final class SecurityControllerTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        if (strpos($this->name(), 'WithSaml') > 0) {
            $this->configParams['saml_idp_metadata'] = 'any_string';
        }

        $this->configParams['cat_in_page_url'] = true;

        parent::setUp();
        $this->logoutUser();
    }

    public function testLoginRetryPageShowsErrorWithSaml(): void
    {
        $this->client->request(Request::METHOD_GET, '/saml/login_retry');

        $clientResponse = $this->client->getResponse();

        $this->assertResponseIsSuccessful();

        $validationError = self::getContainer()->get(TranslatorInterface::class)->trans('mautic.user.security.saml.clearsession', [], 'flashes');
        $this->assertStringContainsString($validationError, (string) $clientResponse->getContent());
    }

    public function testLoginRetryPageRedirectsToLoginWithoutSaml(): void
    {
        $this->client->request(Request::METHOD_GET, '/saml/login_retry');

        $clientResponse = $this->client->getResponse();
        $this->assertResponseIsSuccessful();

        $validationError = self::getContainer()->get(TranslatorInterface::class)->trans('mautic.user.security.saml.clearsession', [], 'flashes');
        $this->assertStringNotContainsString($validationError, (string) $clientResponse->getContent());

        $loginText = self::getContainer()->get(TranslatorInterface::class)->trans('mautic.user.auth.form.loginbtn', [], 'messages');
        $this->assertStringContainsString($loginText, (string) $clientResponse->getContent());
    }

    /**
     * Lists SAML URLs.
     *
     * @return iterable<string, array{string}>
     */
    public static function samlUrls(): iterable
    {
        yield 'login' => ['/s/saml/login'];
        yield 'login check' => ['/s/saml/login_check'];
        yield 'discovery' => ['/saml/discovery'];
        yield 'metadata' => ['/saml/metadata.xml'];
    }

    /**
     * Checks that a SAML URL is sent to the login page when SAML is disabled.
     *
     * @param string $url the SAML URL to open
     */
    #[DataProvider('samlUrls')]
    public function testSamlUrlRedirectsToLoginWithoutSaml(string $url): void
    {
        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, $url);

        $this->assertResponseRedirects('/s/login');
    }

    public function testLandingPageInSamlCategoryStaysPublic(): void
    {
        $category = new Category();
        $category->setTitle('SAML');
        $category->setAlias('saml');
        $category->setBundle('page');
        $this->em->persist($category);

        $page = new Page();
        $page->setIsPublished(true);
        $page->setTitle('Guide');
        $page->setAlias('guide');
        $page->setCategory($category);
        $page->setCustomHtml('How to sign in');
        $this->em->persist($page);
        $this->em->flush();

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, '/saml/guide');

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('How to sign in', (string) $this->client->getResponse()->getContent());
    }

    public function testLoginPageDoesNotLoadEditorAssets(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/login');

        $this->assertResponseIsSuccessful();

        $clientResponse = (string) $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('ckeditor.js', $clientResponse);
    }
}
