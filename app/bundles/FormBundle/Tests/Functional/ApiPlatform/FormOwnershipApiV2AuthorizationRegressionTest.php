<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Tests\Functional\ApiPlatform;

use Mautic\FormBundle\Entity\Action;
use Mautic\FormBundle\Entity\Field;
use Mautic\FormBundle\Entity\Form;
use Mautic\LeadBundle\Tests\Functional\ApiPlatform\OwnershipScopedApiAuthorizationTestBase;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

final class FormOwnershipApiV2AuthorizationRegressionTest extends OwnershipScopedApiAuthorizationTestBase
{
    private const PASSWORD = 'Maut1cR0cks!';

    private const OWN_SCOPE = ['viewown', 'editown', 'create'];

    private const VIEW_OTHER_SCOPE = ['viewown', 'viewother', 'editown', 'create'];

    private const FULL_SCOPE = ['viewown', 'viewother', 'editown', 'editother', 'create'];

    /**
     * @param array<string, string> $body
     */
    #[DataProvider('provideFieldsAndActions')]
    public function testOwnScopeCannotAddToAForeignForm(string $uri, array $body): void
    {
        $foreignForm = $this->createFormsAndLogin()['foreign.user'];

        $this->sendPost($uri, $body, $foreignForm);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, (string) $this->client->getResponse()->getContent());
        $this->assertSame(0, $this->countFieldsAndActions($foreignForm));
    }

    /**
     * Only the right to edit the form counts, not the right to view it.
     *
     * @param array<string, string> $body
     */
    #[DataProvider('provideFieldsAndActions')]
    public function testViewOtherScopeCannotAddToAForeignForm(string $uri, array $body): void
    {
        $foreignForm = $this->createFormsAndLogin(self::VIEW_OTHER_SCOPE)['foreign.user'];

        $this->sendPost($uri, $body, $foreignForm);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, (string) $this->client->getResponse()->getContent());
        $this->assertSame(0, $this->countFieldsAndActions($foreignForm));
    }

    /**
     * @param array<string, string> $body
     */
    #[DataProvider('provideFieldsAndActions')]
    public function testFullScopeCanAddToAForeignForm(string $uri, array $body): void
    {
        $foreignForm = $this->createFormsAndLogin(self::FULL_SCOPE)['foreign.user'];

        $this->sendPost($uri, $body, $foreignForm);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $this->assertSame(1, $this->countFieldsAndActions($foreignForm));
    }

    /**
     * @param array<string, string> $body
     */
    #[DataProvider('provideFieldsAndActions')]
    public function testOwnScopeCanAddToTheOwnForm(string $uri, array $body): void
    {
        $ownForm = $this->createFormsAndLogin()['own.user'];

        $this->sendPost($uri, $body, $ownForm);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $this->assertSame(1, $this->countFieldsAndActions($ownForm));
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function provideFieldsAndActions(): iterable
    {
        yield 'field' => ['/api/v2/fields', ['label' => 'City', 'alias' => 'city', 'type' => 'text']];
        yield 'action' => ['/api/v2/actions', ['name' => 'Points', 'type' => 'lead.pointschange']];
    }

    /**
     * @param string[] $permissions
     *
     * @return array<string, Form>
     */
    private function createFormsAndLogin(array $permissions = self::OWN_SCOPE): array
    {
        $forms = [];

        foreach (['foreign.user', 'own.user'] as $username) {
            $form = new Form();
            $form->setName($username);
            $form->setAlias($username);
            $form->setCreatedBy($this->createUserWithPermissions($username, $username.'@example.test', self::PASSWORD, [
                'form:forms' => $permissions,
                'api:access' => ['full'],
            ]));
            $this->em->persist($form);
            $forms[$username] = $form;
        }

        $this->em->flush();
        $this->em->clear();

        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'own.user']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);
        $this->client->setServerParameter('PHP_AUTH_USER', $user->getUserIdentifier());
        $this->client->setServerParameter('PHP_AUTH_PW', self::PASSWORD);

        return $forms;
    }

    /**
     * @param array<string, string> $body
     */
    private function sendPost(string $uri, array $body, Form $form): void
    {
        $this->client->request(
            'POST',
            $uri,
            [],
            [],
            ['CONTENT_TYPE' => 'application/ld+json', 'HTTP_ACCEPT' => 'application/ld+json'],
            json_encode($body + ['form' => '/api/v2/forms/'.$form->getId()], JSON_THROW_ON_ERROR)
        );
        $this->em->clear();
    }

    private function countFieldsAndActions(Form $form): int
    {
        return $this->em->getRepository(Field::class)->count(['form' => $form->getId()])
            + $this->em->getRepository(Action::class)->count(['form' => $form->getId()]);
    }
}
