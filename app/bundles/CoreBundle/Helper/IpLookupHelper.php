<?php

namespace Mautic\CoreBundle\Helper;

use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Entity\IpAddressRepository;
use Mautic\CoreBundle\IpLookup\AbstractLookup;
use Mautic\LeadBundle\Tracker\Factory\DeviceDetectorFactory\DeviceDetectorFactoryInterface;
use Symfony\Component\HttpFoundation\Exception\ConflictingHeadersException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

class IpLookupHelper implements ResetInterface
{
    private const UNTRACKED_VISITOR = 'mautic_untracked_visitor';

    /**
     * Server keys that may hold the visitor's address when a proxy forwards the request, checked in this order.
     */
    private const FORWARDED_IP_HOLDERS = [
        'HTTP_CLIENT_IP',
        'HTTP_X_FORWARDED_FOR',
        'HTTP_X_FORWARDED',
        'HTTP_X_CLUSTER_CLIENT_IP',
        'HTTP_FORWARDED_FOR',
        'HTTP_FORWARDED',
    ];

    private const IP_ADDRESS_HOLDERS = [...self::FORWARDED_IP_HOLDERS, 'REMOTE_ADDR'];

    /**
     * @var array
     */
    protected $doNotTrackIps;

    /**
     * @var array
     */
    protected $doNotTrackBots;

    /**
     * @var array
     */
    protected $doNotTrackInternalIps;

    /**
     * @var array
     */
    protected $trackPrivateIPRanges;

    private ?string $realIp = null;

    private ?bool $requestDeviceDetectorCheck = null;

    private readonly CoreParametersHelper $coreParametersHelper;

    /**
     * @var array<string, IpAddress>
     */
    private static array $ipAddresses = [];

    public function __construct(
        protected RequestStack $requestStack,
        protected IpAddressRepository $ipAddressRepository,
        CoreParametersHelper $coreParametersHelper,
        private readonly DeviceDetectorFactoryInterface $deviceDetectorFactory,
        protected ?AbstractLookup $ipLookup = null,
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
        return $this->findIpAddressInServer($this->getRequest(), self::IP_ADDRESS_HOLDERS) ?? '127.0.0.1';
    }

    /**
     * @param string[] $ipHolders
     */
    private function findIpAddressInServer(?Request $request, array $ipHolders): ?string
    {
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
     * @param string $ip
     *
     * @return IpAddress
     */
    public function getIpAddress($ip = null)
    {
        return $this->lookupAddress($ip ?? $this->getIpAddressFromRequest(), $this->getRequest(), $this->requestDeviceDetectorCheck ?? true, null !== $this->requestDeviceDetectorCheck);
    }

    public function getIpAddressForRequest(Request $request, bool $checkDeviceDetector = true): IpAddress
    {
        if ($request === $this->getRequest()) {
            // Existing plugin overrides still own the address of a live request.
            $previous                         = $this->requestDeviceDetectorCheck;
            $this->requestDeviceDetectorCheck = $checkDeviceDetector;

            try {
                return $this->getIpAddress();
            } finally {
                $this->requestDeviceDetectorCheck = $previous;
            }
        }

        return $this->lookupAddress($this->getRequestIp($request), $request, $checkDeviceDetector, true);
    }

    /**
     * An address for the final queued-open bot check, without repository or enrichment side effects.
     */
    public function getUnstoredIpAddressForRequest(Request $request): IpAddress
    {
        return new IpAddress($this->coreParametersHelper->get('anonymize_ip') ? '*.*.*.*' : $this->getRequestIp($request));
    }

    private function getRequestIp(Request $request, bool $includePrivate = false): string
    {
        if ($request === $this->getRequest()) {
            return $this->getIpAddressFromRequest();
        }

        // Queued public requests must not turn untrusted forwarding headers into visitor identity.
        // Console workers do not run TrustMiddleware, so scope the saved proxy configuration here.
        $trustedProxies   = Request::getTrustedProxies();
        $trustedHeaderSet = Request::getTrustedHeaderSet();

        try {
            Request::setTrustedProxies((array) $this->coreParametersHelper->get('trusted_proxies', []), $trustedHeaderSet);
            $ip = $request->getClientIp();
        } finally {
            Request::setTrustedProxies($trustedProxies, $trustedHeaderSet);
        }

        return null !== $ip && ($this->ipIsValid($ip) || ($includePrivate && false !== filter_var($ip, FILTER_VALIDATE_IP))) ? $ip : '127.0.0.1';
    }

    private function lookupAddress(?string $ip, ?Request $request, bool $checkDeviceDetector = true, bool $recheckTrackability = false): IpAddress
    {
        $isIpAnonymizationEnabled = (bool) $this->coreParametersHelper->get('anonymize_ip');

        if (empty($ip) || !$this->ipIsValid($ip)) {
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

            $this->setDoNotTrackList($ipAddress, $ip, $request, $checkDeviceDetector);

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
        } elseif ($recheckTrackability) {
            // The cached entity can be reused by another request with a different user agent.
            $this->setDoNotTrackList(self::$ipAddresses[$ip], $ip, $request, $checkDeviceDetector);
        }

        if (!$checkDeviceDetector) {
            // Relaxed email checks may permit lookup/enrichment, but the shared
            // managed entity must retain the ordinary bot policy for other callers.
            $this->setDoNotTrackList(self::$ipAddresses[$ip], $ip, $request, true);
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
     *
     * @return array
     */
    public function getIpDetails($ip)
    {
        if ($this->ipLookup) {
            return $this->ipLookup->setIpAddress($ip)->getDetails();
        }

        return [];
    }

    /**
     * Validates if an IP address if valid.
     */
    public function ipIsValid($ip): string|bool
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
        $this->realIp = null;
    }

    protected function getClientIpFromProxyList($ip)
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

    /**
     * @return string|null
     */
    public function getRealIp()
    {
        return $this->realIp;
    }

    /**
     * Determine if the current request should be tracked.
     *
     * Checks for privacy signals and bot indicators:
     * - HEAD requests (bots/monitoring tools)
     * - Prefetch/prerender requests (browser speculation)
     * - Sec-GPC: 1 (Global Privacy Control - legally required by CCPA)
     * - DNT: 1 (Do Not Track - user preference)
     * - Known bots (existing IP/User-Agent filtering)
     */
    public function isRequestTrackable(): bool
    {
        $request = $this->requestStack->getCurrentRequest();

        return (null === $request || $this->passesPrivacyChecks($request)) && $this->isCurrentIpTrackable($request);
    }

    public function isRequestTrackableForRequest(Request $request, bool $checkDeviceDetector = true): bool
    {
        if ($request === $this->getRequest()) {
            // Preserve a plugin's decision while scoping the mail-proxy detector policy to this call.
            $previous                         = $this->requestDeviceDetectorCheck;
            $this->requestDeviceDetectorCheck = $checkDeviceDetector;

            try {
                return $this->isRequestTrackable();
            } finally {
                $this->requestDeviceDetectorCheck = $previous;
            }
        }

        if (!$this->passesPrivacyChecks($request)) {
            return false;
        }

        // Check the request's original address without saving an IP record.
        try {
            $ip = $this->getRequestIp($request, true);
        } catch (ConflictingHeadersException) {
            return false;
        }

        $ipAddress = new IpAddress($ip);
        $this->setDoNotTrackList($ipAddress, $ip, $request, $checkDeviceDetector);

        return $ipAddress->isTrackable();
    }

    private function passesPrivacyChecks(Request $request): bool
    {
        // Skip HEAD requests - often used by bots/monitoring tools
        if ($request->isMethod('HEAD')) {
            return false;
        }

        // Skip prefetch requests (browser prefetching links)
        if ($this->isPrefetch($request)) {
            return false;
        }

        // Respect privacy signals - Global Privacy Control (legally required in California/CCPA)
        $secGpc = trim((string) ($request->headers->get('Sec-GPC') ?? $request->server->get('HTTP_SEC_GPC')));
        if ('1' === $secGpc) {
            return false;
        }

        // Respect Do Not Track header
        $dnt = trim((string) ($request->headers->get('DNT') ?? $request->server->get('HTTP_DNT')));

        return '1' !== $dnt;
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
        $forwardedAddress = $this->findIpAddressInServer($request, self::FORWARDED_IP_HOLDERS);

        foreach (array_unique(array_filter([$clientAddress, $forwardedAddress])) as $address) {
            // Checked on an unsaved entity, so nothing about the visitor is stored
            $ipAddress = new IpAddress($address);
            $this->setDoNotTrackList($ipAddress, $address, $request);

            if (!$ipAddress->isTrackable()) {
                return false;
            }
        }

        return true;
    }

    private function isPrefetch(Request $request): bool
    {
        // Either header can say it, and neither takes precedence
        foreach ([$request->headers->get('Purpose'), $request->headers->get('Sec-Purpose')] as $purpose) {
            if (null !== $purpose && [] !== array_intersect(array_map(trim(...), explode(';', strtolower($purpose))), ['prefetch', 'prerender'])) {
                return true;
            }
        }

        return false;
    }

    private function isBot(Request $request, bool $checkDeviceDetector): bool
    {
        $userAgent = (string) $request->headers->get('User-Agent', '');
        foreach ((array) $this->doNotTrackBots as $bot) {
            if (str_contains($userAgent, $bot)) {
                return true;
            }
        }

        if (!$checkDeviceDetector) {
            return false;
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
     * Same check as getIpAddress()->isTrackable(), but a new address is not saved,
     * so bots and IPs on the do-not-track lists don't end up in the database.
     */
    private function isCurrentIpTrackable(?Request $request): bool
    {
        $ip = null === $this->requestDeviceDetectorCheck && $this->coreParametersHelper->get('anonymize_ip') ? '*.*.*.*' : $this->getIpAddressFromRequest();

        if (null === $this->requestDeviceDetectorCheck && isset(self::$ipAddresses[$ip])) {
            return self::$ipAddresses[$ip]->isTrackable();
        }

        $ipAddress = new IpAddress($ip);
        $this->setDoNotTrackList($ipAddress, $ip, $request, $this->requestDeviceDetectorCheck ?? true);

        return $ipAddress->isTrackable();
    }

    private function setDoNotTrackList(IpAddress $ipAddress, string $ip, ?Request $request, bool $checkDeviceDetector = true): void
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

        if ($ipAddress->isTrackable() && null !== $request && $this->isBot($request, $checkDeviceDetector)) {
            $doNotTrack[] = $ip;
            $ipAddress->setDoNotTrackList($doNotTrack);
        }
    }
}
