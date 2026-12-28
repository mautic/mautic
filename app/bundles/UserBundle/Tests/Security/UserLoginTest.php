<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Security;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Tests\Traits\CreateEntityTrait;
use Ramsey\Uuid\Uuid;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

final class UserLoginTest extends MauticMysqlTestCase
{
    use CreateEntityTrait;

    protected function setUp(): void
    {
        if (strpos($this->name(), 'WithSaml') > 0) {
            $this->configParams['saml_idp_metadata'] = 'any_string';
        }
        // Explicitly disable OIDC for this test - config/local.php might have it enabled
        $this->configParams['open_id_is_enabled'] = 0;
        $this->configParams['open_id_is_required'] = 0;
        parent::setUp();
    }

    /**
     * User can login with acquia email.
     */
    public function testSuccessfulLoginWithAcquiaUserWithSaml(): void
    {
        $this->logoutUser();
        $password = Uuid::uuid4()->toString();
        $this->createUser($this->createRole(), 'test@acquia.com', $password);
        $this->em->flush();
        $this->em->clear();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/login');

        // Get the form
        $form = $crawler->filter('form')->form();
        $form->setValues([
            '_username' => 'test@acquia.com',
            '_password' => $password,
        ]);
        $crawler = $this->client->submit($form);

        $this->assertResponseIsSuccessful();

        // user has logged in
        $title = $crawler->filterXPath('//head/title')->text();
        $this->assertStringContainsString('Dashboard |', $title);
    }

    /**
     * The login is shown inside the page when the session has expired.
     */
    public function testInPageLoginWithWeakPasswordShowsPasswordReset(): void
    {
        $this->logoutUser();
        $user = $this->createUser($this->createRole(), 'weak@example.com', '123456');
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/login');
        $form    = $crawler->filter('form')->form([
            '_username' => $user->getUserIdentifier(),
            '_password' => '123456',
        ]);
        $this->client->xmlHttpRequest(Request::METHOD_POST, $form->getUri(), $form->getPhpValues());

        $this->assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Your password is too weak. Please reset it.', (string) $response['flashes']);

        $content = new Crawler($response['newContent']);
        $this->assertCount(1, $content->filter('form[name="passwordreset"]'));
        $this->assertSame('Reset password', $content->filter('h1.page-header-title')->text());
    }
}
