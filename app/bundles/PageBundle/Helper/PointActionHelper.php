<?php

namespace Mautic\PageBundle\Helper;

use Mautic\EmailBundle\Helper\UrlMatcher;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\PageBundle\Entity\HitRepository;
use Mautic\PageBundle\Entity\Page;

class PointActionHelper
{
    public function __construct(
        private readonly HitRepository $hitRepository,
    ) {
    }

    public static function validatePageHit($eventDetails, array $action): bool
    {
        $pageHit = $eventDetails->getPage();

        if ($pageHit instanceof Page) {
            [$parent, $children] = $pageHit->getVariants();
            // use the parent (self or configured parent)
            $pageHitId = $parent->getId();
        } else {
            $pageHitId = 0;
        }

        // If no pages are selected, the pages array does not exist
        if (isset($action['properties']['pages'])) {
            $limitToPages = $action['properties']['pages'];
        }

        // no points change
        return empty($limitToPages) || in_array($pageHitId, $limitToPages);
    }

    public function validateUrlHit($eventDetails, array $action): bool
    {
        $changePoints = [];
        $url          = $eventDetails->getUrl();
        $limitToUrl   = html_entity_decode(trim($action['properties']['page_url']));

        if (!$limitToUrl) {
            return false;
        }

        $urlMatches   = UrlMatcher::hasMatch([$limitToUrl], $url);
        $lead         = $eventDetails->getLead();
        $urlWithSqlWC = $this->getSqlLikePattern($limitToUrl);
        $now          = new \DateTime();

        $hasAccumulativeTime    = !empty($action['properties']['accumulative_time']);
        $hasPageHits            = !empty($action['properties']['page_hits']);
        $hasDwellTimeConditions = $hasAccumulativeTime || $hasPageHits;
        $limitsThisVisit        = (isset($action['properties']['first_time']) && true === $action['properties']['first_time'])
            || !empty($action['properties']['returns_within'])
            || !empty($action['properties']['returns_after']);
        // Accumulative time is stored when the next hit closes the visit, including a repeat view of the same URL.
        // The total does not reset, so a later hit must not award that same visit again.
        // A page-hit threshold can become true on the return itself, before another hit closes it.
        // Return and first-time conditions still apply only to a hit on the configured URL.
        // See https://github.com/mautic/mautic/issues/12336
        $justClosedConfiguredUrl = $hasAccumulativeTime
            && !$limitsThisVisit
            && $this->justLeftConfiguredUrl($limitToUrl, $lead, $eventDetails->getId());
        $returnCanMeetPageHits = $urlMatches && $hasPageHits && !$justClosedConfiguredUrl;

        if ($hasAccumulativeTime && !$limitsThisVisit && !$justClosedConfiguredUrl && !$returnCanMeetPageHits) {
            return false;
        }

        $closedConfiguredVisit = !$urlMatches && $justClosedConfiguredUrl;

        if (!$urlMatches && !$closedConfiguredVisit) {
            return false;
        }

        if ($hasDwellTimeConditions && ($urlMatches || $closedConfiguredVisit)) {
            $hitStats = $this->hitRepository->getDwellTimesForUrl($urlWithSqlWC, ['leadId' => $lead->getId()]);

            if (!empty($action['properties']['accumulative_time'])) {
                if (isset($hitStats['sum'])) {
                    $changePoints['accumulative_time'] = $action['properties']['accumulative_time'] <= $hitStats['sum'];
                } else {
                    $changePoints['accumulative_time'] = false;
                }
            }
            if (!empty($action['properties']['page_hits'])) {
                if (isset($hitStats['count'])) {
                    $changePoints['page_hits'] = $hitStats['count'] >= $action['properties']['page_hits'];
                } else {
                    $changePoints['page_hits'] = false;
                }
            }

            // The hit that closed the visit already saw this time total. Skip the return when that hit
            // also had enough page views. This return is the first one that reaches the page-view threshold.
            $hitsBeforeThisOne = (int) ($hitStats['count'] ?? 0) - 1;
            if ($hasAccumulativeTime && $returnCanMeetPageHits && $hitsBeforeThisOne >= (int) $action['properties']['page_hits']) {
                return false;
            }
        }

        // first_time requires the current URL to match (it's about THIS visit being the first)
        // returns_within/returns_after require the current URL to match (they compare with the current hit)
        if ($urlMatches) {
            if (isset($action['properties']['first_time']) && true === $action['properties']['first_time']) {
                if (!isset($hitStats)) {
                    $hitStats = $this->hitRepository->getDwellTimesForUrl($urlWithSqlWC, ['leadId' => $lead->getId()]);
                }
                if (isset($hitStats['count']) && $hitStats['count']) {
                    $changePoints['first_time'] = false;
                } else {
                    $changePoints['first_time'] = true;
                }
            }

            if ($action['properties']['returns_within'] || $action['properties']['returns_after']) {
                $latestHit = $this->hitRepository->getLatestHit(['leadId' => $lead->getId(), 'urls' => [$urlWithSqlWC], 'second_to_last' => $eventDetails->getId()]);
            } else {
                $latestHit = null;
            }

            if ($action['properties']['returns_within']) {
                $changePoints['returns_within'] = $latestHit && $now->getTimestamp() - $latestHit->getTimestamp() <= $action['properties']['returns_within'];
            }
            if ($action['properties']['returns_after']) {
                $changePoints['returns_after'] = $latestHit && $now->getTimestamp() - $latestHit->getTimestamp() >= $action['properties']['returns_after'];
            }
        } else {
            // These conditions describe the current visit to the configured URL.
            // Omitting them lets a satisfied dwell-time condition award points on its own.
            if (isset($action['properties']['first_time']) && true === $action['properties']['first_time']) {
                $changePoints['first_time'] = false;
            }
            if (!empty($action['properties']['returns_within'])) {
                $changePoints['returns_within'] = false;
            }
            if (!empty($action['properties']['returns_after'])) {
                $changePoints['returns_after'] = false;
            }
        }

        if ($urlMatches && [] === $changePoints) {
            return true;
        }

        return !in_array(false, $changePoints) && [] !== $changePoints;
    }

    private function getSqlLikePattern(string $url): string
    {
        $url = \addcslashes($url, '\\_%');

        if (false !== \strpbrk($url, '*?')) {
            return \str_replace(['*', '?'], ['%', '_'], $url);
        }

        return '%'.$url.'%';
    }

    private function justLeftConfiguredUrl(string $limitToUrl, ?Lead $lead, mixed $currentHitId): bool
    {
        if (!$lead instanceof Lead || !$lead->getId()) {
            return false;
        }

        $previousUrl = $this->hitRepository->getPreviousHitUrl(
            (int) $lead->getId(),
            is_numeric($currentHitId) ? (int) $currentHitId : null
        );

        return null !== $previousUrl && UrlMatcher::hasMatch([$limitToUrl], $previousUrl);
    }
}
