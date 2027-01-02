<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional\ApiPlatform;

use Mautic\EmailBundle\Entity\Email;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Tests\Functional\ApiPlatform\OwnershipScopedApiAuthorizationTestBase;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

final class EmailVariantOwnershipApiV2AuthorizationRegressionTest extends OwnershipScopedApiAuthorizationTestBase
{
    private const PASSWORD = 'Maut1cR0cks!';

    private const OWN_SCOPE = ['viewown', 'editown', 'create'];

    private const FULL_SCOPE = ['viewown', 'viewother', 'editown', 'editother', 'create'];

    /**
     * The addresses of the stored records in the v2 API.
     *
     * @var array<string, string>
     */
    private array $addresses = [];

    /**
     * Test that a request with a foreign email as a variant is rejected and saves nothing.
     *
     * @param array<string, mixed> $body
     * @param string[]             $permissions
     */
    #[DataProvider('provideRequestsThatNameAForeignEmail')]
    public function testForeignEmailCannotBeChangedAsAVariant(string $method, string $uri, array $body, array $permissions = self::OWN_SCOPE): void
    {
        $this->createEmailsAndLogin($permissions);
        $storedEmails = $this->getStoredEmails();

        $this->sendRequest($method, $uri, $body);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, (string) $this->client->getResponse()->getContent());
        $this->assertSame($storedEmails, $this->getStoredEmails());
    }

    /**
     * Provide the requests that change a foreign email or take it as a variant.
     *
     * @return iterable<string, array{0: string, 1: string, 2: array<string, mixed>, 3?: string[]}>
     */
    public static function provideRequestsThatNameAForeignEmail(): iterable
    {
        $newContent = ['subject' => 'Changed', 'customHtml' => '<p>Changed</p>'];

        yield 'PATCH the content of a foreign email' => ['PATCH', '{own}', ['variantChildren' => [['id' => '{foreign}'] + $newContent]]];
        yield 'PATCH a foreign email below the own variant' => ['PATCH', '{own}', ['variantChildren' => [['id' => '{ownVariant}', 'variantChildren' => [['id' => '{foreign}'] + $newContent]]]]];
        yield 'PATCH a foreign variant of the own email' => ['PATCH', '{own}', ['variantChildren' => [['id' => '{foreignVariant}'] + $newContent]]];
        yield 'PATCH the segments of a foreign variant' => ['PATCH', '{own}', ['variantChildren' => [['id' => '{foreignVariant}', 'lists' => ['{segment}']]]]];
        yield 'PATCH the parent of a foreign email' => ['PATCH', '{own}', ['variantChildren' => [['id' => '{foreign}', 'variantParent' => '{own}']]]];
        yield 'PATCH a foreign email into the own variants' => ['PATCH', '{own}', ['variantChildren' => ['{foreign}']]];

        $newEmail = ['name' => 'New', 'subject' => 'New', 'variantChildren' => [['@id' => '{foreign}'] + $newContent]];

        yield 'POST the content of a foreign email' => ['POST', '/api/v2/emails', $newEmail];
        yield 'POST the content of a foreign email with only the right to create' => ['POST', '/api/v2/emails', $newEmail, ['create']];
        yield 'PUT the content of a foreign email' => ['PUT', '{own}', $newEmail];
        yield 'PUT a foreign email into the own variants' => ['PUT', '{own}', ['name' => 'New', 'subject' => 'New', 'variantChildren' => ['{foreign}']]];
        yield 'PUT a foreign email beside a stored foreign variant' => ['PUT', '{own}', ['name' => 'New', 'subject' => 'New', 'variantChildren' => ['{foreignVariant}', '{foreign}']]];

        $newVariant = ['name' => 'New', 'subject' => 'New', 'variantParent' => '{own}', 'variantSettings' => ['weight' => 20], 'variantChildren' => ['{foreignVariant}']];

        yield 'PUT a stored foreign variant into a new variant' => ['PUT', '{own}', ['name' => 'New', 'subject' => 'New', 'variantChildren' => [$newVariant]]];
    }

    /**
     * Test that a PUT may name the stored variants of the own email, also a foreign one.
     */
    public function testStoredForeignVariantDoesNotBlockAPut(): void
    {
        $this->createEmailsAndLogin(self::OWN_SCOPE);

        $this->sendRequest('PUT', '{own}', ['name' => 'New', 'subject' => 'New', 'variantChildren' => ['{ownVariant}', '{foreignVariant}']]);

        $this->assertNotSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
    }

    /**
     * Test that a stored foreign variant does not block a change of the own email.
     */
    public function testOwnEmailWithAForeignVariantCanBeChanged(): void
    {
        $this->createEmailsAndLogin(self::OWN_SCOPE);

        $this->sendRequest('PATCH', '{own}', ['subject' => 'Changed']);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->assertSame(['own'], $this->getNamesOfChangedEmails());
    }

    /**
     * Test that the own email and its own variant can be changed in one request.
     *
     * @param array<string, mixed> $variant
     */
    #[DataProvider('provideChangesOfTheOwnVariant')]
    public function testOwnVariantCanBeChangedWithItsParent(array $variant): void
    {
        $this->createEmailsAndLogin(self::OWN_SCOPE);

        $this->sendRequest('PATCH', '{own}', ['subject' => 'Changed', 'variantChildren' => [$variant]]);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->assertSame(['own', 'ownVariant'], $this->getNamesOfChangedEmails());
    }

    /**
     * Provide the changes of the own variant.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideChangesOfTheOwnVariant(): iterable
    {
        $variant = ['id' => '{ownVariant}', 'subject' => 'Changed'];

        yield 'the variant' => [$variant];
        yield 'the variant with its parent as a variant' => [$variant + ['variantChildren' => ['{own}']]];
    }

    /**
     * Test that a user who may edit the emails of others can change one as a variant.
     */
    public function testFullScopeCanChangeAForeignEmailAsAVariant(): void
    {
        $this->createEmailsAndLogin(self::FULL_SCOPE);

        $this->sendRequest('PATCH', '{own}', ['variantChildren' => [['id' => '{foreign}', 'subject' => 'Changed']]]);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->assertSame(['foreign'], $this->getNamesOfChangedEmails());
    }

    /**
     * Create an email with two variants for the user of the API, one of them made by a second user, and an email with a variant for that user.
     *
     * @param string[] $permissions
     */
    private function createEmailsAndLogin(array $permissions): void
    {
        $foreignUser = $this->createUserWithPermissions('foreign.user', 'foreign.user@example.test', self::PASSWORD, ['email:emails' => self::OWN_SCOPE]);
        $ownUser     = $this->createUserWithPermissions('own.user', 'own.user@example.test', self::PASSWORD, [
            'email:emails' => $permissions,
            'api:access'   => ['full'],
        ]);

        $own           = $this->createEmail('own', $ownUser);
        $foreignParent = $this->createEmail('foreignParent', $foreignUser);
        $emails        = [
            'own'            => $own,
            'ownVariant'     => $this->createEmail('ownVariant', $ownUser, $own),
            'foreignVariant' => $this->createEmail('foreignVariant', $foreignUser, $own),
            'foreign'        => $this->createEmail('foreign', $foreignUser, $foreignParent),
        ];

        $segment = new LeadList();
        $segment->setName('Segment');
        $segment->setPublicName('Segment');
        $segment->setAlias('segment');
        $this->em->persist($segment);
        $this->em->flush();

        $this->addresses['{segment}'] = '/api/v2/segments/'.$segment->getId();

        foreach ($emails as $name => $email) {
            $this->addresses['{'.$name.'}'] = '/api/v2/emails/'.$email->getId();
        }

        $this->em->clear();

        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'own.user']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);
        $this->client->setServerParameter('PHP_AUTH_USER', $user->getUserIdentifier());
        $this->client->setServerParameter('PHP_AUTH_PW', self::PASSWORD);
    }

    /**
     * Create an email of the given user, as a variant when a parent is given.
     */
    private function createEmail(string $name, User $creator, ?Email $variantParent = null): Email
    {
        $email = new Email();
        $email->setName($name);
        $email->setSubject('Subject');
        $email->setCustomHtml('<p>Content</p>');
        $email->setCreatedBy($creator);

        if ($variantParent instanceof Email) {
            $email->setVariantParent($variantParent);
            $email->setVariantSettings(['weight' => 20]);
        }

        $this->em->persist($email);

        return $email;
    }

    /**
     * Send a request, with the names in braces replaced by the addresses of the stored records.
     *
     * @param array<string, mixed> $body
     */
    private function sendRequest(string $method, string $uri, array $body): void
    {
        $this->client->request(
            $method,
            strtr($uri, $this->addresses),
            [],
            [],
            [
                'CONTENT_TYPE' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json',
                'HTTP_ACCEPT'  => 'application/ld+json',
            ],
            strtr(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $this->addresses)
        );
        $this->em->clear();
    }

    /**
     * Get the name, subject, content, variant parent and number of segments of every email.
     *
     * @return array<int, array{string, ?string, ?string, ?int, int}>
     */
    private function getStoredEmails(): array
    {
        return array_map(static fn (Email $email): array => [
            (string) $email->getName(),
            $email->getSubject(),
            $email->getCustomHtml(),
            $email->getVariantParent()?->getId(),
            count($email->getLists()),
        ], $this->em->getRepository(Email::class)->findBy([], ['id' => 'ASC']));
    }

    /**
     * Get the names of the emails that have the new subject.
     *
     * @return string[]
     */
    private function getNamesOfChangedEmails(): array
    {
        $changedEmails = $this->em->getRepository(Email::class)->findBy(['subject' => 'Changed'], ['id' => 'ASC']);

        return array_map(static fn (Email $email): string => (string) $email->getName(), $changedEmails);
    }
}
