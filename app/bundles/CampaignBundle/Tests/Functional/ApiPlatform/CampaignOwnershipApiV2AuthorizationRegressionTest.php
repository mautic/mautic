<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Functional\ApiPlatform;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\LeadBundle\Tests\Functional\ApiPlatform\OwnershipScopedApiAuthorizationTestBase;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

final class CampaignOwnershipApiV2AuthorizationRegressionTest extends OwnershipScopedApiAuthorizationTestBase
{
    private const PASSWORD = 'Maut1cR0cks!';

    #[DataProvider('provideCampaigns')]
    public function testOwnScopeCanAddAnEventOnlyToTheOwnCampaign(string $creator, int $expectedStatus, int $expectedEvents): void
    {
        $permissions = [
            'campaign:campaigns' => ['viewown', 'editown', 'create'],
            'api:access'         => ['full'],
        ];
        $users = [
            'foreign.user' => $this->createUserWithPermissions('foreign.user', 'foreign.user@example.test', self::PASSWORD, $permissions),
            'own.user'     => $this->createUserWithPermissions('own.user', 'own.user@example.test', self::PASSWORD, $permissions),
        ];

        $campaign = new Campaign();
        $campaign->setName('Campaign');
        $campaign->setCreatedBy($users[$creator]);
        $this->em->persist($campaign);
        $this->em->flush();
        $this->em->clear();

        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'own.user']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);
        $this->client->setServerParameter('PHP_AUTH_USER', $user->getUserIdentifier());
        $this->client->setServerParameter('PHP_AUTH_PW', self::PASSWORD);

        $this->client->request(
            'POST',
            '/api/v2/events',
            [],
            [],
            ['CONTENT_TYPE' => 'application/ld+json', 'HTTP_ACCEPT' => 'application/ld+json'],
            json_encode([
                'name'      => 'Points',
                'type'      => 'lead.changepoints',
                'eventType' => 'action',
                'campaign'  => '/api/v2/campaigns/'.$campaign->getId(),
            ], JSON_THROW_ON_ERROR)
        );

        self::assertResponseStatusCodeSame($expectedStatus, (string) $this->client->getResponse()->getContent());
        $this->em->clear();
        $this->assertSame($expectedEvents, $this->em->getRepository(Event::class)->count(['campaign' => $campaign->getId()]));
    }

    /**
     * @return iterable<string, array{string, int, int}>
     */
    public static function provideCampaigns(): iterable
    {
        yield 'foreign campaign' => ['foreign.user', Response::HTTP_FORBIDDEN, 0];
        yield 'own campaign' => ['own.user', Response::HTTP_CREATED, 1];
    }
}
