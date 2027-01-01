<?php

namespace Mautic\LeadBundle\EventListener;

use Mautic\CoreBundle\Event\TokenReplacementEvent;
use Mautic\EmailBundle\Event\EmailDisplayEvent;
use Mautic\EmailBundle\Event\EmailOnBuildEvent;
use Mautic\EmailBundle\Event\EmailSendEvent;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\PageBundle\Event\UrlTokenReplaceEvent;
use Mautic\SmsBundle\Event\TokensBuildEvent;
use Mautic\SmsBundle\SmsEvents;
use Mautic\UserBundle\Entity\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Translation\TranslatorInterface;

final class OwnerSubscriber
{
    private const array OWNER_COLUMNS = ['email', 'firstname', 'lastname', 'position', 'signature'];

    private string $ownerFieldSprintf = '{ownerfield=%s}';

    /**
     * @var array<int, mixed>|null
     */
    private ?array $owners = null;

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly LeadRepository $leadRepository,
    ) {
    }

    #[AsEventListener(
        event: EmailOnBuildEvent::class,
    )]
    public function onEmailBuild(EmailOnBuildEvent $event): void
    {
        $event->addTokens($this->getTokens());
    }

    #[AsEventListener(
        event: EmailDisplayEvent::class,
    )]
    public function onEmailDisplay(EmailSendEvent $event): void
    {
        $this->onEmailGenerate($event);
    }

    #[AsEventListener(
        event: EmailSendEvent::class,
    )]
    public function onEmailGenerate(EmailSendEvent $event): void
    {
        $event->addTokens($this->getGeneratedTokens($event));
    }

    #[AsEventListener(
        event: TokensBuildEvent::class,
    )]
    public function onSmsTokensBuild(TokensBuildEvent $event): void
    {
        $tokens = array_merge($event->getTokens(), $this->getTokens());
        $event->setTokens($tokens);
    }

    #[AsEventListener(
        event: SmsEvents::TOKEN_REPLACEMENT,
    )]
    public function onSmsTokenReplacement(TokenReplacementEvent $event): void
    {
        $contact             = $event->getLead()->getProfileFields();
        $contact['owner_id'] = $event->getLead()->getOwner() instanceof User ? $event->getLead()->getOwner()->getId() : null;
        if (empty($contact['id']) && $event->getEntity()) {
            return;
        }
        $ownerTokens = $this->getOwnerTokens($contact, $event->getContent());
        $content     = str_replace(array_keys($ownerTokens), $ownerTokens, $event->getContent());
        $event->setContent($content);
    }

    #[AsEventListener(
        event: UrlTokenReplaceEvent::class,
    )]
    public function onUrlTokenReplace(UrlTokenReplaceEvent $event): void
    {
        $contact             = $event->getLead()->getProfileFields();
        $contact['owner_id'] = $event->getLead()->getOwner()?->getId();
        $ownerTokens         = $this->getOwnerTokens($contact, $event->getContent());
        $content             = str_replace(array_keys($ownerTokens), $ownerTokens, $event->getContent());

        $event->setContent($content);
    }

    /**
     * Generates an array of tokens based on the given token.
     *
     * * If contact[owner_id] === 0, then we need fake data
     * * If contact[owner_id] === null, then we should blank out tokens
     * * If contact[owner_id] > 0 AND User exists, then we should fill in tokens
     */
    private function getGeneratedTokens(EmailSendEvent $event): array
    {
        if ($event->isForwardedCopy()) {
            // A forwarded copy has no contact, so it names no owner either
            return $this->getEmptyTokens();
        }

        if ($event->isInternalSend()) {
            return $this->getFakeTokens();
        }

        $contact = $event->getLead();

        return $this->getOwnerTokens($contact, $event->getCombinedContent());
    }

    /**
     * Used to replace all owner tokens with emptiness so not to email out tokens.
     */
    private function getEmptyTokens(): array
    {
        $tokens = [];

        foreach (self::OWNER_COLUMNS as $ownerColumn) {
            $tokens[$this->buildToken($ownerColumn)] = '';
        }

        return $tokens;
    }

    /**
     * Used to replace all owner tokens with emptiness so not to email out tokens.
     */
    private function getFakeTokens(): array
    {
        $tokens = [];

        foreach (self::OWNER_COLUMNS as $ownerColumn) {
            $tokens[$this->buildToken($ownerColumn)] = '['.$this->buildLabel($ownerColumn).']';
        }

        return $tokens;
    }

    /**
     * Creates a token using defined pattern.
     */
    private function buildToken(string $field): string
    {
        return sprintf($this->ownerFieldSprintf, $field);
    }

    /**
     * Creates translation ready label Owner: Firstname etc.
     */
    private function buildLabel(string $field): string
    {
        return sprintf(
            '%s: %s',
            $this->translator->trans('mautic.lead.list.filter.owner'),
            $this->translator->trans('mautic.core.'.$field)
        );
    }

    /**
     * @return mixed[]|null
     */
    private function getOwner(int $ownerId): ?array
    {
        $this->owners[$ownerId] ??= $this->leadRepository->getLeadOwner($ownerId);

        return $this->owners[$ownerId];
    }

    /**
     * @param array<int|string>|null $contact
     *
     * @return array|string[]
     */
    private function getOwnerTokens(?array $contact, string $content): array
    {
        if (empty($contact['owner_id'])) {
            return $this->getEmptyTokens();
        }

        $owner = $this->getOwner($contact['owner_id']);
        if (!$owner) {
            return $this->getEmptyTokens();
        }

        $tokens = [];
        foreach (self::OWNER_COLUMNS as $ownerColumn) {
            $token = $this->buildToken($ownerColumn);
            if (str_contains($content, $token)) {
                $ownerColumnNormalized = $this->getOwnerColumnNormalized($ownerColumn);
                $tokens[$token]        = $owner[$ownerColumnNormalized] ?? null;
            }
        }

        return $tokens;
    }

    /**
     * @return array<string>
     */
    private function getTokens(): array
    {
        $tokens = [];
        foreach (self::OWNER_COLUMNS as $ownerColumn) {
            $tokens[$this->buildToken($ownerColumn)] = $this->buildLabel($ownerColumn);
        }

        return $tokens;
    }

    private function getOwnerColumnNormalized(string $ownerColumn): string
    {
        return str_replace(['firstname', 'lastname'], ['first_name', 'last_name'], $ownerColumn);
    }
}
