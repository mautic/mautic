<?php

declare(strict_types=1);

namespace Mautic\ChannelBundle\Tests\Functional\ApiPlatform;

use Mautic\ChannelBundle\Entity\Channel;
use Mautic\ChannelBundle\Entity\Message;
use Mautic\LeadBundle\Tests\Functional\ApiPlatform\OwnershipScopedApiAuthorizationTestBase;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

final class ChannelOwnershipApiV2AuthorizationRegressionTest extends OwnershipScopedApiAuthorizationTestBase
{
    private const PASSWORD = 'Maut1cR0cks!';

    private const OWN_SCOPE = ['viewown', 'editown', 'create'];

    private const FULL_SCOPE = ['viewown', 'viewother', 'editown', 'editother', 'create'];

    private Message $ownMessage;

    private Channel $ownChannel;

    private Message $foreignMessage;

    private Channel $foreignChannel;

    /**
     * @param array<string, string|array<string, string>> $body
     */
    #[DataProvider('provideRequestsThatReachAForeignMessage')]
    public function testOwnScopeCannotChangeTheChannelsOfAForeignMessage(string $method, string $uri, array $body): void
    {
        $this->createMessagesAndLogin(self::OWN_SCOPE);

        $this->sendRequest($method, $uri, $body);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, (string) $this->client->getResponse()->getContent());
        $this->assertSame(['email'], $this->getStoredChannels($this->foreignMessage));
        $this->assertSame(['sms'], $this->getStoredChannels($this->ownMessage));
        $this->assertSame(2, $this->em->getRepository(Message::class)->count([]));
    }

    /**
     * @return iterable<string, array{string, string, array<string, string|array<string, string>>}>
     */
    public static function provideRequestsThatReachAForeignMessage(): iterable
    {
        $foreignChannel = ['name' => 'Message', 'channels' => ['email' => '{foreignChannel}']];

        yield 'POST a message with a foreign channel' => ['POST', '/api/v2/messages', $foreignChannel];
        yield 'PUT a foreign channel into the own message' => ['PUT', '{ownMessage}', $foreignChannel];
        yield 'PATCH a foreign channel into the own message' => ['PATCH', '{ownMessage}', $foreignChannel];

        $foreignMessage = ['channel' => 'notification', 'message' => '{foreignMessage}'];

        yield 'POST a channel into a foreign message' => ['POST', '/api/v2/channels', $foreignMessage];
        yield 'PUT the own channel into a foreign message' => ['PUT', '{ownChannel}', $foreignMessage];
        yield 'PATCH the own channel into a foreign message' => ['PATCH', '{ownChannel}', $foreignMessage];
    }

    public function testOwnScopeCanAddAChannelToTheOwnMessage(): void
    {
        $this->createMessagesAndLogin(self::OWN_SCOPE);

        $this->sendRequest('POST', '/api/v2/channels', ['channel' => 'email', 'message' => '{ownMessage}']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $this->assertSame(['email', 'sms'], $this->getStoredChannels($this->ownMessage));
    }

    public function testOwnScopeCanSendTheChannelsOfTheOwnMessage(): void
    {
        $this->createMessagesAndLogin(self::OWN_SCOPE);

        $this->sendRequest('PATCH', '{ownMessage}', ['name' => 'New name', 'channels' => ['sms' => '{ownChannel}']]);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->assertSame(['sms'], $this->getStoredChannels($this->ownMessage));
        $this->assertSame('New name', $this->em->find(Message::class, $this->ownMessage->getId())?->getName());
    }

    public function testOwnScopeCanCreateAMessageWithTheOwnChannel(): void
    {
        $this->createMessagesAndLogin(self::OWN_SCOPE);

        $this->sendRequest('POST', '/api/v2/messages', ['name' => 'New message', 'channels' => ['sms' => '{ownChannel}']]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $newMessage = $this->em->getRepository(Message::class)->findOneBy(['name' => 'New message']);
        $this->assertInstanceOf(Message::class, $newMessage);
        $this->assertSame(['sms'], $this->getStoredChannels($newMessage));
    }

    public function testFullScopeCanMoveAChannelBetweenMessages(): void
    {
        $this->createMessagesAndLogin(self::FULL_SCOPE);

        $this->sendRequest('PATCH', '{ownChannel}', ['message' => '{foreignMessage}']);

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->assertSame(['email', 'sms'], $this->getStoredChannels($this->foreignMessage));
        $this->assertSame([], $this->getStoredChannels($this->ownMessage));
    }

    /**
     * Create a message with a channel for the user of the API and another one for a second user.
     *
     * @param string[] $permissions
     */
    private function createMessagesAndLogin(array $permissions): void
    {
        $foreignUser = $this->createUserWithPermissions('foreign.user', 'foreign.user@example.test', self::PASSWORD, ['channel:messages' => self::OWN_SCOPE]);
        $ownUser     = $this->createUserWithPermissions('own.user', 'own.user@example.test', self::PASSWORD, [
            'channel:messages' => $permissions,
            'api:access'       => ['full'],
        ]);

        $this->foreignChannel = new Channel();
        $this->foreignMessage = $this->createMessage($foreignUser, $this->foreignChannel, 'email');
        $this->ownChannel     = new Channel();
        $this->ownMessage     = $this->createMessage($ownUser, $this->ownChannel, 'sms');
        $this->em->flush();
        $this->em->clear();

        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'own.user']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);
        $this->client->setServerParameter('PHP_AUTH_USER', $user->getUserIdentifier());
        $this->client->setServerParameter('PHP_AUTH_PW', self::PASSWORD);
    }

    private function createMessage(User $creator, Channel $channel, string $channelName): Message
    {
        $channel->setChannel($channelName);

        $message = new Message();
        $message->setName('Message');
        $message->setCreatedBy($creator);
        $message->addChannel($channel);
        $this->em->persist($message);

        return $message;
    }

    /**
     * Send a request, with the names in braces replaced by the addresses of the stored records.
     *
     * @param array<string, string|array<string, string>> $body
     */
    private function sendRequest(string $method, string $uri, array $body): void
    {
        $addresses = [
            '{ownMessage}'     => '/api/v2/messages/'.$this->ownMessage->getId(),
            '{ownChannel}'     => '/api/v2/channels/'.$this->ownChannel->getId(),
            '{foreignMessage}' => '/api/v2/messages/'.$this->foreignMessage->getId(),
            '{foreignChannel}' => '/api/v2/channels/'.$this->foreignChannel->getId(),
        ];

        $this->client->request(
            $method,
            strtr($uri, $addresses),
            [],
            [],
            [
                'CONTENT_TYPE' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json',
                'HTTP_ACCEPT'  => 'application/ld+json',
            ],
            strtr(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $addresses)
        );
        $this->em->clear();
    }

    /**
     * @return string[]
     */
    private function getStoredChannels(Message $message): array
    {
        $channels = $this->em->getRepository(Channel::class)->findBy(['message' => $message->getId()], ['channel' => 'ASC']);

        return array_map(static fn (Channel $channel): string => (string) $channel->getChannel(), $channels);
    }
}
