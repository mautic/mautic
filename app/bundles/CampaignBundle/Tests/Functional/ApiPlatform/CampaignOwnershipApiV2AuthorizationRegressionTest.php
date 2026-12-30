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
    public function testOwnScopeCanAddAnEventOnlyToTheOwnCampaign(string $campaignName, int $expectedStatus, int $expectedEvents): void
    {
        $campaign = $this->createCampaigns()[$campaignName];
        $this->em->clear();

        $this->sendAsOwnUser('POST', '/api/v2/events', [
            'name'      => 'Points',
            'type'      => 'lead.changepoints',
            'eventType' => 'action',
            'campaign'  => '/api/v2/campaigns/'.$campaign->getId(),
        ]);

        self::assertResponseStatusCodeSame($expectedStatus, (string) $this->client->getResponse()->getContent());
        $this->em->clear();
        $this->assertSame($expectedEvents, $this->em->getRepository(Event::class)->count(['campaign' => $campaign->getId()]));
    }

    /**
     * @return iterable<string, array{string, int, int}>
     */
    public static function provideCampaigns(): iterable
    {
        yield 'foreign campaign' => ['foreign', Response::HTTP_FORBIDDEN, 0];
        yield 'own campaign' => ['own', Response::HTTP_CREATED, 1];
    }

    /**
     * @param array<string, mixed> $body
     * @param string[]             $expectedEvents
     */
    #[DataProvider('provideLinkedEvents')]
    public function testOwnScopeCanLinkAnEventOnlyInsideTheOwnCampaign(array $body, int $expectedStatus, array $expectedEvents): void
    {
        $campaigns = $this->createCampaigns();
        $events    = $this->createEvents($campaigns);
        $this->em->flush();

        $this->sendToFirstOwnEvent('PATCH', $body, $campaigns, $events);

        self::assertResponseStatusCodeSame($expectedStatus, (string) $this->client->getResponse()->getContent());
        $this->assertSame($expectedEvents, $this->getStoredEvents());
    }

    /**
     * An own event can already redirect to an event of a foreign campaign. The user can still change it, but not that event or the link to another one.
     *
     * @param array<string, mixed> $body
     * @param string[]             $expectedEvents
     */
    #[DataProvider('provideChangesOfAnEventWithAForeignRedirectEvent')]
    public function testOwnScopeCanChangeAnEventWithAStoredForeignRedirectEvent(string $method, array $body, int $expectedStatus, array $expectedEvents): void
    {
        $campaigns = $this->createCampaigns();
        $events    = $this->createEvents($campaigns);
        $events['own first']->setRedirectEvent($events['foreign second']);
        $events['foreign second']->setParent($events['foreign first']);
        $this->em->flush();

        $this->sendToFirstOwnEvent($method, $body, $campaigns, $events);

        self::assertResponseStatusCodeSame($expectedStatus, (string) $this->client->getResponse()->getContent());
        $this->assertSame($expectedEvents, $this->getStoredEvents());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, int, string[]}>
     */
    public static function provideChangesOfAnEventWithAForeignRedirectEvent(): iterable
    {
        $unchanged = ['foreign first', 'foreign second with parent first', 'own first with redirect event second', 'own second'];
        $renamed   = ['foreign first', 'foreign second with parent first', 'own renamed with redirect event second', 'own second'];

        yield 'new name' => [
            'PATCH', ['name' => 'renamed'], Response::HTTP_OK, $renamed,
        ];
        yield 'new name and the stored redirect event' => [
            'PATCH', ['name' => 'renamed', 'redirectEvent' => 'foreign second'], Response::HTTP_OK, $renamed,
        ];
        yield 'new name and no redirect event' => [
            'PATCH', ['name' => 'renamed', 'redirectEvent' => null], Response::HTTP_OK, ['foreign first', 'foreign second with parent first', 'own renamed', 'own second'],
        ];
        yield 'new name for the redirect event' => [
            'PATCH', ['redirectEvent' => ['id' => 'foreign second', 'name' => 'renamed']], Response::HTTP_FORBIDDEN, $unchanged,
        ];
        yield 'new parent for the redirect event' => [
            'PATCH', ['redirectEvent' => ['id' => 'foreign second', 'parent' => 'own second']], Response::HTTP_FORBIDDEN, $unchanged,
        ];
        yield 'other foreign redirect event' => [
            'PATCH', ['redirectEvent' => 'foreign first'], Response::HTTP_FORBIDDEN, $unchanged,
        ];
        yield 'PUT with another foreign redirect event' => [
            'PUT', ['name' => 'renamed', 'type' => 'lead.changepoints', 'eventType' => 'action', 'campaign' => 'own campaign', 'redirectEvent' => 'foreign first'], Response::HTTP_FORBIDDEN, $unchanged,
        ];
        yield 'PUT with the stored redirect event' => [
            'PUT', ['name' => 'renamed', 'type' => 'lead.changepoints', 'eventType' => 'action', 'campaign' => 'own campaign', 'redirectEvent' => 'foreign second'], Response::HTTP_OK, $renamed,
        ];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int, string[]}>
     */
    public static function provideLinkedEvents(): iterable
    {
        $unchanged = ['foreign first', 'foreign second', 'own first', 'own second'];

        yield 'foreign parent' => [
            ['parent' => 'foreign first'], Response::HTTP_FORBIDDEN, $unchanged,
        ];
        yield 'foreign parent with a new name' => [
            ['parent' => ['id' => 'foreign first', 'name' => 'renamed']], Response::HTTP_FORBIDDEN, $unchanged,
        ];
        yield 'foreign redirect event' => [
            ['redirectEvent' => 'foreign first'], Response::HTTP_FORBIDDEN, $unchanged,
        ];
        yield 'foreign redirect event with a new name' => [
            ['redirectEvent' => ['id' => 'foreign first', 'name' => 'renamed']], Response::HTTP_FORBIDDEN, $unchanged,
        ];
        yield 'own parent moved to the foreign campaign' => [
            ['parent' => ['id' => 'own second', 'campaign' => 'foreign campaign']], Response::HTTP_FORBIDDEN, $unchanged,
        ];
        yield 'own parent with a foreign redirect event' => [
            ['parent' => ['id' => 'own second', 'redirectEvent' => ['id' => 'foreign first', 'name' => 'renamed']]], Response::HTTP_FORBIDDEN, $unchanged,
        ];
        yield 'own parent with a new name' => [
            ['parent' => ['id' => 'own second', 'name' => 'renamed']], Response::HTTP_OK, ['foreign first', 'foreign second', 'own first with parent renamed', 'own renamed'],
        ];
        yield 'own redirect event' => [
            ['redirectEvent' => 'own second'], Response::HTTP_OK, ['foreign first', 'foreign second', 'own first with redirect event second', 'own second'],
        ];
    }

    /**
     * @return array<string, Campaign>
     */
    private function createCampaigns(): array
    {
        $campaigns = [];
        foreach (['foreign', 'own'] as $name) {
            $user = $this->createUserWithPermissions($name.'.user', $name.'.user@example.test', self::PASSWORD, [
                'campaign:campaigns' => ['viewown', 'editown', 'create'],
                'api:access'         => ['full'],
            ]);
            $campaigns[$name] = new Campaign();
            $campaigns[$name]->setName($name);
            $campaigns[$name]->setCreatedBy($user);
            $this->em->persist($campaigns[$name]);
        }
        $this->em->flush();

        return $campaigns;
    }

    /**
     * @param array<string, Campaign> $campaigns
     *
     * @return array<string, Event> two events for each campaign, not flushed yet
     */
    private function createEvents(array $campaigns): array
    {
        $events = [];
        foreach ($campaigns as $campaignName => $campaign) {
            foreach (['first', 'second'] as $eventName) {
                $event = new Event();
                $event->setName($eventName);
                $event->setType('lead.changepoints');
                $event->setEventType('action');
                $event->setCampaign($campaign);
                $this->em->persist($event);
                $events[$campaignName.' '.$eventName] = $event;
            }
        }

        return $events;
    }

    /**
     * @return string[] each stored event with its campaign and its links
     */
    private function getStoredEvents(): array
    {
        $this->em->clear();

        return array_map(
            static fn (Event $event): string => $event->getCampaign()->getName().' '.$event->getName()
                .($event->getParent() ? ' with parent '.$event->getParent()->getName() : '')
                .($event->getRedirectEvent() ? ' with redirect event '.$event->getRedirectEvent()->getName() : ''),
            $this->em->getRepository(Event::class)->findBy([], ['id' => 'ASC'])
        );
    }

    /**
     * Sends a request to the first event of the own campaign. The names of events and campaigns in the body become their addresses.
     *
     * @param array<string, mixed>    $body
     * @param array<string, Campaign> $campaigns
     * @param array<string, Event>    $events
     */
    private function sendToFirstOwnEvent(string $method, array $body, array $campaigns, array $events): void
    {
        $addresses = array_map(static fn (Event $event): string => '/api/v2/events/'.$event->getId(), $events);
        foreach ($campaigns as $campaignName => $campaign) {
            $addresses[$campaignName.' campaign'] = '/api/v2/campaigns/'.$campaign->getId();
        }
        $this->em->clear();

        array_walk_recursive($body, static function (?string &$value) use ($addresses): void {
            $value = $addresses[$value ?? ''] ?? $value;
        });
        $this->sendAsOwnUser($method, $addresses['own first'], $body);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function sendAsOwnUser(string $method, string $uri, array $body): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'own.user']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);
        $this->client->setServerParameter('PHP_AUTH_USER', $user->getUserIdentifier());
        $this->client->setServerParameter('PHP_AUTH_PW', self::PASSWORD);

        $this->client->request(
            $method,
            $uri,
            [],
            [],
            [
                'CONTENT_TYPE' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json',
                'HTTP_ACCEPT'  => 'application/ld+json',
            ],
            json_encode($body, JSON_THROW_ON_ERROR)
        );
    }
}
