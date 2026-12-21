<?php

namespace Mautic\PageBundle\Model;

use Mautic\CoreBundle\Helper\UrlHelper;
use Mautic\CoreBundle\Model\FormModel;
use Mautic\CoreBundle\Shortener\Shortener;
use Mautic\PageBundle\Entity\Redirect;
use Mautic\PageBundle\Entity\RedirectRepository;
use Mautic\PageBundle\Event\RedirectGenerationEvent;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @extends FormModel<Redirect>
 */
final class RedirectModel extends FormModel
{
    public static function getName(): string
    {
        return 'page.redirect';
    }

    private Shortener $shortener;

    private RedirectRepository $redirectRepository;

    #[Required]
    public function autowireRedirectModel(
        Shortener $shortener,
        RedirectRepository $redirectRepository,
    ): void {
        $this->shortener          = $shortener;
        $this->redirectRepository = $redirectRepository;
    }

    public function getRepository(): RedirectRepository
    {
        return $this->redirectRepository;
    }

    /**
     * @return Redirect|null
     */
    public function getRedirectById(string $identifier): ?object
    {
        return $this->redirectRepository->findOneBy(['redirectId' => $identifier]);
    }

    /**
     * Generate a Mautic redirect/passthrough URL.
     *
     * @return string
     */
    public function generateRedirectUrl(
        Redirect $redirect,
        array $clickthrough = [],
    ) {
        if ($this->dispatcher->hasListeners(RedirectGenerationEvent::class)) {
            $event = new RedirectGenerationEvent($redirect, $clickthrough);
            $this->dispatcher->dispatch($event);

            $clickthrough = $event->getClickthrough();
        }

        return $this->buildUrl(
            'mautic_url_redirect',
            ['redirectId' => $redirect->getRedirectId()],
            true,
            $clickthrough
        );
    }

    /**
     * Generate UTMs params for url.
     */
    public function getUtmTagsForUrl(array $rawUtmTags): array
    {
        $utmTags = [];
        foreach ($rawUtmTags as $utmTag => $value) {
            $utmTags[str_replace('utm', 'utm_', strtolower($utmTag))] = $value;
        }

        return $utmTags;
    }

    /**
     * Get a Redirect entity by URL.
     *
     * Use Mautic\PageBundle\Model\TrackableModel::getTrackableByUrl() if associated with a channel
     */
    public function getRedirectByUrl(string $url): Redirect
    {
        // Ensure the URL saved to the database does not have encoded ampersands
        $url = UrlHelper::decodeAmpersands($url);

        $redirect = $this->redirectRepository->findOneBy(['url' => $url]);

        if (null == $redirect) {
            return $this->createRedirectEntity($url);
        }

        return $redirect;
    }

    /**
     * Get Redirect entities by an array of URLs.
     *
     * @return array<Redirect>
     */
    public function getRedirectsByUrls(array $urls): array
    {
        return $this->findOrBuildRedirectsByUrls($urls, true);
    }

    /**
     * Same as getRedirectsByUrls(), for links that won't be tracked: Redirect entities are built for the URLs that
     * aren't known yet, but not saved.
     *
     * @param array<string> $urls
     *
     * @return array<Redirect>
     */
    public function getRedirectsByUrlsWithoutSaving(array $urls): array
    {
        return $this->findOrBuildRedirectsByUrls($urls, false);
    }

    /**
     * @param array<string> $urls
     *
     * @return array<Redirect>
     */
    private function findOrBuildRedirectsByUrls(array $urls, bool $persistRedirects): array
    {
        /** @var array<Redirect> $redirects */
        $redirects   = $this->redirectRepository->findByUrls(array_values($urls));
        $newEntities = [];

        /** @var array<string, Redirect> $return */
        $return = [];

        /** @var array<string, Redirect> $byUrl */
        $byUrl = [];

        foreach ($redirects as $redirect) {
            $byUrl[$redirect->getUrl()] = $redirect;
        }

        foreach ($urls as $key => $url) {
            if (empty($url)) {
                continue;
            }

            if (isset($byUrl[$url])) {
                $return[$key] = $byUrl[$url];
            } else {
                $redirect      = $persistRedirects ? $this->createRedirectEntity($url) : $this->createUnsavedRedirectEntity($url);
                $newEntities[] = $redirect;
                $return[$key]  = $redirect;
            }
        }

        // Save new entities
        if ($persistRedirects && count($newEntities)) {
            $this->redirectRepository->saveEntities($newEntities);
        }

        unset($redirects, $newEntities, $byUrl);

        return $return;
    }

    /**
     * Create a Redirect entity for URL.
     */
    public function createRedirectEntity(string $url): Redirect
    {
        $redirect = new Redirect();
        $redirect->setUrl($url);
        $redirect->setRedirectId();

        $this->setTimestamps($redirect, true);

        return $redirect;
    }

    /**
     * A Redirect entity that is only used to build a token for a link that won't be tracked. Its ID comes from
     * the URL, so the same content gets the same token, and the same stored copy, every time it is sent.
     */
    public function createUnsavedRedirectEntity(string $url): Redirect
    {
        $redirect = $this->createRedirectEntity($url);
        $redirect->setRedirectId(substr(hash('sha1', $url), 0, 25));

        return $redirect;
    }

    /**
     * @param array<mixed> $utmTags
     */
    public function applyUtmTags(string $url, array $utmTags): string
    {
        // An empty UTM value would only leave a stray "?" or "&" on the URL
        $utmTags = array_filter(
            $this->getUtmTagsForUrl($utmTags),
            static fn ($value): bool => null !== $value && '' !== $value
        );

        if ([] === $utmTags) {
            return $url;
        }

        $appendUtmString = http_build_query($utmTags, '', '&');

        return UrlHelper::appendQueryToUrl($url, $appendUtmString);
    }

    public function shortenUrl(string $url): string
    {
        return $this->shortener->shortenUrl($url);
    }
}
