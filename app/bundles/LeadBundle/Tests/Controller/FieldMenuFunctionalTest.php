<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\UserEntityTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// MenuBuilder caches menus in a static variable, so each role needs a fresh process.
#[PreserveGlobalState(false)]
#[RunTestsInSeparateProcesses]
final class FieldMenuFunctionalTest extends MauticMysqlTestCase
{
    use UserEntityTrait;

    #[DataProvider('provideFieldPermissions')]
    public function testCustomFieldsSettingsMenu(int $permission, bool $canView, bool $canManage): void
    {
        $role = $this->createRole('Custom fields');
        $this->createPermission($role, 'lead:leads', 2);
        $this->createPermission($role, 'lead:fields', $permission);
        $user = $this->createUser('fields@example.com', 'fields', 'Fields', 'User', $role);
        $this->em->flush();

        $this->loginUser($user);
        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorCount($canView ? 1 : 0, '#admin-menu');
        $this->assertSelectorCount($canView ? 1 : 0, '#mautic_lead_field');

        if ($canView) {
            $this->client->click($crawler->filter('#mautic_lead_field')->link());
            $this->assertResponseIsSuccessful();
            $this->assertSelectorTextContains('h1', 'Custom Fields');
        }

        $this->client->request(Request::METHOD_GET, '/s/contacts/fields/new');
        $this->assertResponseStatusCodeSame($canManage ? Response::HTTP_OK : Response::HTTP_FORBIDDEN);
    }

    /**
     * @return iterable<string, array{int, bool, bool}>
     */
    public static function provideFieldPermissions(): iterable
    {
        yield 'view only' => [1, true, false];
        yield 'full access' => [1024, true, true];
        yield 'no field access' => [0, false, false];
    }
}
