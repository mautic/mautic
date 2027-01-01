<?php

declare(strict_types=1);

namespace Mautic\IntegrationsBundle\EventListener;

use Doctrine\ORM\EntityNotFoundException;
use Mautic\EmailBundle\Event\EmailDisplayEvent;
use Mautic\EmailBundle\Event\EmailOnBuildEvent;
use Mautic\EmailBundle\Event\EmailSendEvent;
use Mautic\IntegrationsBundle\DTO\IntegrationObjectToken as Token;
use Mautic\IntegrationsBundle\Entity\ObjectMappingRepository;
use Mautic\IntegrationsBundle\Event\MappedIntegrationObjectTokenEvent;
use Mautic\IntegrationsBundle\Helper\TokenParser;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * This class subscribes to events related to building and providing
 * tokens for emails, particularly the IntegrationObjectToken.
 */
final readonly class EmailSubscriber
{
    public function __construct(
        private EventDispatcherInterface $eventDispatcher,
        private TokenParser $tokenParser,
        private ObjectMappingRepository $objectMappingRepository,
    ) {
    }

    #[AsEventListener(
        event: EmailOnBuildEvent::class,
    )]
    public function onEmailBuild(EmailOnBuildEvent $event): void
    {
        $tokens = [];

        $mappedObjectTokens = new MappedIntegrationObjectTokenEvent();
        $this->eventDispatcher->dispatch($mappedObjectTokens);

        foreach ($mappedObjectTokens->getTokens() as $integration => $t) {
            foreach ($t as $integrationObject => $objectData) {
                $token = $this->tokenParser->buildTokenWithDefaultOptions(
                    $integrationObject,
                    $integration,
                    $objectData['default'],
                    $objectData['link_text'],
                    $objectData['base_url']
                );

                $tokens[$token] = $objectData['token_title'];
            }
        }

        if ($event->tokensRequested(array_keys($tokens))) {
            $event->addTokens(
                $event->filterTokens($tokens)
            );
        }
    }

    #[AsEventListener(
        event: EmailSendEvent::class,
    )]
    #[AsEventListener(
        event: EmailDisplayEvent::class,
    )]
    public function decodeTokens(EmailSendEvent $event): void
    {
        $tokens = $this->tokenParser->findTokens($event->getContent());

        if (0 === $tokens->count()) {
            return;
        }

        $contact   = $event->getLead();
        $contactId = is_array($contact) ? ($contact['id'] ?? null) : $contact?->getId();

        if (null === $contactId) {
            // Nobody to look the object up for, such as on the copy of an email that a recipient passes on
            $tokens->map(static function (Token $token) use ($event): void {
                $event->addToken($token->getToken(), '');
            });

            return;
        }

        $tokens->map(function (Token $token) use ($event, $contactId): void {
            try {
                $integrationObject = $this->objectMappingRepository->getIntegrationObject(
                    $token->getIntegration(),
                    'lead',
                    $contactId,
                    $token->getObjectName()
                );

                $url  = $token->getBaseURL().'/'.$integrationObject['integration_object_id'];
                $link = "<a href=\"{$url}\" >".$token->getLinkText().'</a>';
                $event->addToken($token->getToken(), $link);
            } catch (EntityNotFoundException) {
                return;
            }
        });
    }
}
