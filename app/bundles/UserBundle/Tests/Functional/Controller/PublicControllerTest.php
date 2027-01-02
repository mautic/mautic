<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserInvite;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PublicControllerTest extends MauticMysqlTestCase
{
    private const PASSWORD_RESET_URI = '/passwordreset';

    protected function setUp(): void
    {
        if (strpos($this->name(), 'WithSaml') > 0) {
            $this->configParams['saml_idp_metadata'] = 'any_string';
        }
        parent::setUp();
    }

    /**
     * Tests to ensure that xss is prevented on password reset page.
     */
    public function testXssFilterOnPasswordReset(): void
    {
        $this->client->request(Request::METHOD_GET, self::PASSWORD_RESET_URI.'?bundle=%27-alert("XSS%20TEST%20Mautic")-%27');
        $clientResponse = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        $responseData = $clientResponse->getContent();
        // Tests that actual string is not present.
        $this->assertStringNotContainsString('-alert("xss test mautic")-', (string) $responseData, 'XSS injection attempt is filtered.');
        // Tests that sanitized string is passed.
        $this->assertStringContainsString('alertxsstestmautic', (string) $responseData, 'XSS sanitized string is present.');
    }

    public function testPasswordResetPage(): void
    {
        $this->client->request(Request::METHOD_GET, self::PASSWORD_RESET_URI);
        $clientResponse = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        $responseData = $clientResponse->getContent();
        $this->assertStringContainsString('Enter either your username or email to reset your password. Instructions to reset your password will be sent to the email in your profile.', (string) $responseData);
    }

    /**
     * @param string[] $fieldNames
     */
    #[DataProvider('provideInPageForms')]
    public function testFormIsShownOnInPageRequest(string $uri, array $fieldNames): void
    {
        $this->client->xmlHttpRequest(Request::METHOD_GET, $uri);

        $this->assertResponseIsSuccessful();
        $this->assertInPageFormHasFields($fieldNames);
    }

    /**
     * @return iterable<string, array{string, string[]}>
     */
    public static function provideInPageForms(): iterable
    {
        yield 'password reset' => [self::PASSWORD_RESET_URI, ['passwordreset[identifier]']];
        yield 'new password' => ['/passwordresetconfirm', [
            'passwordresetconfirm[identifier]',
            'passwordresetconfirm[plainPassword][password]',
            'passwordresetconfirm[plainPassword][confirm]',
        ]];
    }

    public function testInPagePasswordResetAsksForTheMissingName(): void
    {
        $this->client->xmlHttpRequest(Request::METHOD_GET, self::PASSWORD_RESET_URI);
        $form = $this->getInPageContent()->filter('form')->form(['passwordreset[identifier]' => '']);

        $this->client->xmlHttpRequest($form->getMethod(), $form->getUri(), $form->getPhpValues());

        $this->assertResponseIsSuccessful();
        $this->assertInPageFormHasFields(['passwordreset[identifier]']);
        $errors = $this->getInPageContent()->filter('form .alert-danger')->each(static fn (Crawler $error): string => $error->text());
        $this->assertSame(
            [self::getContainer()->get(TranslatorInterface::class)->trans('mautic.user.user.passwordreset.notblank', [], 'validators')],
            $errors
        );
    }

    public function testPasswordResetConfirmationHasOneStrengthMeter(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/passwordresetconfirm');

        $this->assertResponseIsSuccessful();
        $this->assertCount(2, $crawler->filter('input[type="password"]'));
        $this->assertCount(1, $crawler->filter('input[type="password"][data-password-strength]'));
        $this->assertCount(4, $crawler->filter('.password-strength__segment'));
    }

    public function testPasswordResetAction(): void
    {
        $crawler    = $this->client->request(Request::METHOD_GET, self::PASSWORD_RESET_URI);
        $saveButton = $crawler->selectButton('Reset password');
        $form       = $saveButton->form();
        $form['passwordreset[identifier]']->setValue('test@example.com');

        $this->client->submit($form);
        $clientResponse = $this->client->getResponse();
        $this->assertResponseIsSuccessful();

        $responseData = $clientResponse->getContent();
        $this->assertStringContainsString('A new password has been generated and will be emailed to you, if this user exists. If you do not receive it within a few minutes, check your spam box and/or contact the system administrator.', (string) $responseData);
    }

    public function testPasswordResetActionWithoutUserWithSaml(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, self::PASSWORD_RESET_URI);

        // Get the form
        $form = $crawler->filter('form')->form();

        $form->setValues([
            'passwordreset[identifier]' => 'test2@example.com',
        ]);
        $this->client->submit($form);

        $clientResponse = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('A new password has been generated and will be emailed to you, if this user exists. If you do not receive it within a few minutes, check your spam box and/or contact the system administrator.', (string) $clientResponse->getContent());
    }

    public function testInviteRedirectsToLoginWhenTokenIsInvalid(): void
    {
        $this->client->request(Request::METHOD_GET, '/invite/invalid-token');

        $clientResponse = $this->client->getResponse();

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Dashboard', (string) $clientResponse->getContent());
    }

    public function testInviteShowsRegistrationFormForValidToken(): void
    {
        [, $token] = $this->createInvite('invitee@example.com', 'valid-invite-token');

        $this->client->request(Request::METHOD_GET, '/invite/'.$token);

        $clientResponse = $this->client->getResponse();

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Create Account', (string) $clientResponse->getContent());
    }

    public function testInviteShowsRegistrationFormOnInPageRequest(): void
    {
        [, $token] = $this->createInvite('invitee@example.com', 'in-page-invite-token');

        $this->client->xmlHttpRequest(Request::METHOD_GET, '/invite/'.$token);

        $this->assertResponseIsSuccessful();
        $this->assertInPageFormHasFields([
            'user_invite_registration[username]',
            'user_invite_registration[firstName]',
            'user_invite_registration[lastName]',
            'user_invite_registration[plainPassword][password]',
            'user_invite_registration[plainPassword][confirm]',
        ]);
    }

    public function testInviteShowsErrorWhenInvitedEmailAlreadyExists(): void
    {
        $user = $this->em->getRepository(User::class)->find(1);
        $this->assertInstanceOf(User::class, $user);

        [, $token] = $this->createInvite($user->getEmail(), 'existing-user-invite-token');

        $this->client->request(Request::METHOD_POST, '/invite/'.$token);

        $clientResponse = $this->client->getResponse();

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Email is already in use. Please contact your system administrator.', (string) $clientResponse->getContent());
    }

    /**
     * Returns the HTML that the last in-page request puts into the page.
     */
    private function getInPageContent(): Crawler
    {
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return new Crawler($response['newContent'], $this->client->getInternalRequest()->getUri());
    }

    /**
     * Checks the fields of the form that the last in-page request puts into the page.
     *
     * @param string[] $fieldNames
     */
    private function assertInPageFormHasFields(array $fieldNames): void
    {
        $form = $this->getInPageContent()->filter('form');
        foreach ($fieldNames as $fieldName) {
            $this->assertCount(1, $form->filter('input[name="'.$fieldName.'"]'), $fieldName);
        }
    }

    /**
     * @return array{UserInvite, string}
     */
    private function createInvite(string $email, string $token): array
    {
        $role = (new Role())
            ->setName('Invite role '.$token)
            ->setIsPublished(true);
        $tokenVerifier = $token.'-verifier';

        $invite = (new UserInvite($role))
            ->setEmail($email)
            ->setTokenSelector($token)
            ->setTokenVerifierHash(password_hash($tokenVerifier, PASSWORD_DEFAULT))
            ->setExpiration(new \DateTime('+1 day'));

        $this->em->persist($role);
        $this->em->persist($invite);
        $this->em->flush();

        return [$invite, $token.'.'.$tokenVerifier];
    }
}
