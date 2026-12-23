<?php

namespace Mautic\CoreBundle\Helper;

use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Entity\IpAddressRepository;
use Mautic\CoreBundle\IpLookup\AbstractLookup;
use Mautic\LeadBundle\Tracker\Factory\DeviceDetectorFactory\DeviceDetectorFactoryInterface;
use Symfony\Component\HttpFoundation\Exception\ConflictingHeadersException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class IpLookupHelper
{
    private const string UNTRACKED_VISITOR = 'mautic_untracked_visitor';

    /**
     * Routes the tracking script calls: its page views and the contact lookup that follows a pixel. Anywhere else the same parameters are part of a link
     * someone else wrote, so they say nothing about the visitor's browser.
     */
    private const array TRACKING_SCRIPT_ROUTES = ['mautic_page_tracker', 'mautic_page_tracker_cors', 'mautic_page_tracker_getcontact'];

    private const string RESPECT_GLOBAL_PRIVACY_CONTROL = 'respect_global_privacy_control';

    private const string RESPECT_DO_NOT_TRACK = 'respect_do_not_track';

    /**
     * Server keys that may hold the visitor's address when a proxy forwards the request, checked in this order.
     */
    private const array FORWARDED_IP_HOLDERS = [
        'HTTP_CLIENT_IP',
        'HTTP_X_FORWARDED_FOR',
        'HTTP_X_FORWARDED',
        'HTTP_X_CLUSTER_CLIENT_IP',
        'HTTP_FORWARDED_FOR',
        'HTTP_FORWARDED',
    ];

    /**
     * @var array
     */
    private $doNotTrackIps;

    /**
     * @var array
     */
    private $doNotTrackBots;

    /**
     * @var array
     */
    private $doNotTrackInternalIps;

    /**
     * @var array
     */
    private $trackPrivateIPRanges;

    private ?string $realIp = null;

    private readonly CoreParametersHelper $coreParametersHelper;

    /**
     * @var array<string, IpAddress>
     */
    private static array $ipAddresses = [];

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly IpAddressRepository $ipAddressRepository,
        CoreParametersHelper $coreParametersHelper,
        private readonly DeviceDetectorFactoryInterface $deviceDetectorFactory,
        private readonly ?AbstractLookup $ipLookup = null,
    ) {
        $this->doNotTrackIps         = $coreParametersHelper->get('do_not_track_ips');
        $this->doNotTrackBots        = $coreParametersHelper->get('do_not_track_bots');
        $this->doNotTrackInternalIps = $coreParametersHelper->get('do_not_track_internal_ips');
        $this->trackPrivateIPRanges  = $coreParametersHelper->get('track_private_ip_ranges');
        $this->coreParametersHelper  = $coreParametersHelper;
    }

    /**
     * Guess the IP address from current session.
     *
     * @return string
     */
    public function getIpAddressFromRequest()
    {
        // 127.0.0.1 if everything else fails
        return $this->findIpAddressInServer([...self::FORWARDED_IP_HOLDERS, 'REMOTE_ADDR']) ?? '127.0.0.1';
    }

    /**
     * @param string[] $ipHolders
     */
    private function findIpAddressInServer(array $ipHolders): ?string
    {
        $request = $this->getRequest();

        if (null === $request) {
            return null;
        }

        foreach ($ipHolders as $key) {
            if ($request->server->get($key)) {
                $ip = trim($request->server->get($key));

                if (str_contains($ip, ',')) {
                    $ip = $this->getClientIpFromProxyList($ip);
                }

                // Validate IP
                if (null !== $ip && $this->ipIsValid($ip)) {
                    return $ip;
                }
            }
        }

        return null;
    }

    /**
     * Get an IpAddress entity for current session or for passed in IP address.
     *
     * @return IpAddress
     */
    public function getIpAddress(mixed $ip = null)
    {
        $isIpAnonymizationEnabled = (bool) $this->coreParametersHelper->get('anonymize_ip');

        $ip ??= $this->getIpAddressFromRequest();

        if (empty($ip) || !is_string($ip) || !$this->ipIsValid($ip)) {
            // assume local as the ip is empty
            $ip = '127.0.0.1';
        }

        $this->realIp = $ip;

        if ($isIpAnonymizationEnabled) {
            $ip = '*.*.*.*';
        }

        if (!isset(self::$ipAddresses[$ip])) {
            $ipAddress = $this->ipAddressRepository->findOneByIpAddress($ip);
            $saveIp    = (null === $ipAddress);

            if (null === $ipAddress) {
                $ipAddress = new IpAddress();
                $ipAddress->setIpAddress($ip);
            }

            $this->setDoNotTrackList($ipAddress, $ip);

            $details = $ipAddress->getIpDetails();
            if ($ipAddress->isTrackable() && !$isIpAnonymizationEnabled && empty($details['city'])) {
                // Get the IP lookup service

                // Fetch the data
                if ($this->ipLookup) {
                    $details = $this->getIpDetails($ip);

                    $ipAddress->setIpDetails($details);

                    // Save new details
                    $saveIp = true;
                }
            }

            if ($saveIp) {
                $this->ipAddressRepository->saveEntity($ipAddress);
            }

            self::$ipAddresses[$ip] = $ipAddress;
        }

        return self::$ipAddresses[$ip];
    }

    /**
     * Marks the visitor of the current request as not tracked, so the contact events it causes keep no IP address.
     */
    public function markVisitorAsUntracked(): void
    {
        $this->getRequest()?->attributes->set(self::UNTRACKED_VISITOR, true);
    }

    public function isVisitorUntracked(): bool
    {
        return true === $this->getRequest()?->attributes->get(self::UNTRACKED_VISITOR);
    }

    /**
     * @param string $ip
     */
    public function getIpDetails($ip): array
    {
        if ($this->ipLookup) {
            return $this->ipLookup->setIpAddress($ip)->getDetails();
        }

        return [];
    }

    /**
     * Validates if an IP address if valid.
     */
    public function ipIsValid(string $ip): string|bool
    {
        $filterFlagNoPrivRange = $this->trackPrivateIPRanges ? 0 : FILTER_FLAG_NO_PRIV_RANGE;

        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6 | $filterFlagNoPrivRange | FILTER_FLAG_NO_RES_RANGE
        );
    }

    /**
     * Resets cache.
     */
    public function reset(): void
    {
        self::$ipAddresses = [];
    }

    private function getClientIpFromProxyList(string $ip): ?string
    {
        // Proxies are included
        $ips = explode(',', $ip);
        array_walk(
            $ips,
            function (&$val): void {
                $val = trim($val);
            }
        );

        if ($this->doNotTrackInternalIps) {
            $ips = array_diff($ips, $this->doNotTrackInternalIps);
        }

        // https://en.wikipedia.org/wiki/X-Forwarded-For
        // X-Forwarded-For: client, proxy1, proxy2
        foreach ($ips as $ip) {
            if ($this->ipIsValid($ip)) {
                return $ip;
            }
        }

        return null;
    }

    public function getRealIp(): ?string
    {
        return $this->realIp;
    }

    /**
     * Determine if the current request should be tracked.
     *
     * Checks for privacy signals and bot indicators:
     * - HEAD requests (bots/monitoring tools)
     * - Prefetch/prerender requests (browser speculation)
     * - Sec-GPC: 1 (Global Privacy Control - an opt-out of sale/sharing under 11 CCR § 7025, a privacy preference everywhere)
     * - DNT: 1 (Do Not Track - user preference)
     * - the same two signals reported by the tracking script as request parameters, on the tracking routes only
     * - each of the two signals can be turned off in the Privacy Centre, and then neither its header nor its parameter stops tracking
     * - Known bots (existing IP/User-Agent filtering)
     */
    public function isRequestTrackable(): bool
    {
        $request = $this->requestStack->getCurrentRequest();

        if (null === $request) {
            return $this->isCurrentIpTrackable();
        }

        // Skip HEAD requests - often used by bots/monitoring tools
        if ($request->isMethod('HEAD')) {
            return false;
        }

        // Skip prefetch requests (browser prefetching links)
        if ($this->isPrefetch($request)) {
            return false;
        }

        // Respect privacy signals - Global Privacy Control (an opt-out of sale/sharing under 11 CCR § 7025).
        // The tracking script reports the signal as a parameter too, which still arrives when a proxy drops the header
        if ($this->isSignalRespected(self::RESPECT_GLOBAL_PRIVACY_CONTROL)) {
            $secGpc = trim((string) ($request->headers->get('Sec-GPC') ?? $request->server->get('HTTP_SEC_GPC')));
            if ('1' === $secGpc || $this->isSignalReportedByScript($request, 'global_privacy_control')) {
                return false;
            }
        }

        // Respect Do Not Track, from the header or reported by the tracking script
        if ($this->isSignalRespected(self::RESPECT_DO_NOT_TRACK)) {
            $dnt = trim((string) ($request->headers->get('DNT') ?? $request->server->get('HTTP_DNT')));
            if ('1' === $dnt || $this->isSignalReportedByScript($request, 'do_not_track')) {
                return false;
            }
        }

        // Use existing IP/User-Agent based bot filtering
        return $this->isCurrentIpTrackable();
    }

    /**
     * Whether the request may count toward aggregate analytics, which aren't linked to anyone.
     * Unlike isRequestTrackable(), Do Not Track and Global Privacy Control don't stop it,
     * but bots, excluded IP addresses and HEAD or prefetch requests do. The IP address isn't stored.
     */
    public function isRequestCountable(): bool
    {
        $request = $this->getRequest();

        if (null === $request || $request->isMethod('HEAD') || $this->isPrefetch($request)) {
            return false;
        }

        try {
            // Unlike getIpAddressFromRequest(), forwarded headers only count from a trusted proxy, so a visitor
            // can't send one to get past the exclusion list, and a private address is kept so it can be excluded
            $clientAddress = $request->getClientIp();
        } catch (ConflictingHeadersException) {
            // A trusted proxy sent forwarded headers that disagree, so the visitor can't be told apart
            return false;
        }

        if (null === $clientAddress) {
            return false;
        }

        // A forwarded address that isRequestTrackable() found excluded stays excluded, so a proxy missing from the
        // trusted proxies can't turn an excluded visitor into a counted one. The 127.0.0.1 fallback isn't an address
        // the visitor sent, so it isn't checked.
        $forwardedAddress = $this->findIpAddressInServer(self::FORWARDED_IP_HOLDERS);

        foreach (array_unique(array_filter([$clientAddress, $forwardedAddress])) as $address) {
            // Checked on an unsaved entity, so nothing about the visitor is stored
            $ipAddress = new IpAddress($address);
            $this->setDoNotTrackList($ipAddress, $address);

            if (!$ipAddress->isTrackable()) {
                return false;
            }
        }

        return true;
    }

    private function isPrefetch(Request $request): bool
    {
        return array_any([$request->headers->get('Purpose'), $request->headers->get('Sec-Purpose')], fn(?string $purpose): bool => null !== $purpose && [] !== array_intersect(array_map(trim(...), explode(';', strtolower($purpose))), ['prefetch', 'prerender']));
    }

    private function isBot(Request $request): bool
    {
        $userAgent = (string) $request->headers->get('User-Agent', '');
        foreach ((array) $this->doNotTrackBots as $bot) {
            if (str_contains($userAgent, $bot)) {
                return true;
            }
        }

        // second check for bots  https://github.com/matomo-org/device-detector
        $deviceDetector = $this->deviceDetectorFactory->create($userAgent);
        $deviceDetector->parse();

        return $deviceDetector->isBot();
    }

    private function getRequest(): ?Request
    {
        return $this->requestStack->getCurrentRequest();
    }

    /**
     * Both signals stop tracking unless an administrator turned that off, so a setting that was never saved or was saved empty keeps them respected.
     */
    private function isSignalRespected(string $setting): bool
    {
        $respected = $this->coreParametersHelper->get($setting);

        return null === $respected || '' === $respected || (bool) $respected;
    }

    /**
     * Same check as getIpAddress()->isTrackable(), but a new address is not saved,
     * so bots and IPs on the do-not-track lists don't end up in the database.
     */
    private function isCurrentIpTrackable(): bool
    {
        $ip = $this->coreParametersHelper->get('anonymize_ip') ? '*.*.*.*' : $this->getIpAddressFromRequest();

        if (isset(self::$ipAddresses[$ip])) {
            return self::$ipAddresses[$ip]->isTrackable();
        }

        $ipAddress = new IpAddress($ip);
        $this->setDoNotTrackList($ipAddress, $ip);

        return $ipAddress->isTrackable();
    }

    private function isSignalReportedByScript(Request $request, string $parameter): bool
    {
        if (!in_array($request->attributes->get('_route'), self::TRACKING_SCRIPT_ROUTES, true)) {
            return false;
        }

        // The signal counts from either place, so a false in the body can't hide a true in the query
        foreach ([$request->request->all(), $request->query->all()] as $parameters) {
            $value = $parameters[$parameter] ?? null;

            if (is_scalar($value) && in_array(strtolower(trim((string) $value)), ['1', 'true'], true)) {
                return true;
            }
        }

        return false;
    }

    private function setDoNotTrackList(IpAddress $ipAddress, string $ip): void
    {
        // Ensure the do not track list is inserted
        if (!is_array($this->doNotTrackIps)) {
            $this->doNotTrackIps = [];
        }

        if (!is_array($this->doNotTrackBots)) {
            $this->doNotTrackBots = [];
        }

        if (!is_array($this->doNotTrackInternalIps)) {
            $this->doNotTrackInternalIps = [];
        }

        $doNotTrack = array_merge($this->doNotTrackIps, $this->doNotTrackInternalIps);

        $ipAddress->setDoNotTrackList($doNotTrack);

        if ($ipAddress->isTrackable() && ($request = $this->getRequest()) && $this->isBot($request)) {
            $doNotTrack[] = $ip;
            $ipAddress->setDoNotTrackList($doNotTrack);
        }
    }
}
