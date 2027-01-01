<?php

namespace Mautic\DynamicContentBundle\EventListener;

use Masterminds\HTML5;
use Mautic\AssetBundle\Helper\TokenHelper as AssetTokenHelper;
use Mautic\CoreBundle\Event as MauticEvents;
use Mautic\CoreBundle\Model\AuditLogModel;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\DynamicContentBundle\DynamicContentEvents;
use Mautic\DynamicContentBundle\Entity\DynamicContent;
use Mautic\DynamicContentBundle\Event as Events;
use Mautic\DynamicContentBundle\Helper\DynamicContentHelper;
use Mautic\DynamicContentBundle\Model\DynamicContentModel;
use Mautic\EmailBundle\EventListener\MatchFilterForLeadTrait;
use Mautic\FormBundle\Helper\TokenHelper as FormTokenHelper;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Exception\PrimaryCompanyNotFoundException;
use Mautic\LeadBundle\Helper\TokenHelper;
use Mautic\LeadBundle\Model\CompanyModel;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Mautic\PageBundle\Entity\Trackable;
use Mautic\PageBundle\Event\PageDisplayEvent;
use Mautic\PageBundle\Helper\TokenHelper as PageTokenHelper;
use Mautic\PageBundle\Model\TrackableModel;
use Mautic\PageBundle\PageEvents;
use MauticPlugin\MauticFocusBundle\Helper\TokenHelper as FocusTokenHelper;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class DynamicContentSubscriber implements EventSubscriberInterface
{
    use MatchFilterForLeadTrait;

    public function __construct(
        private TrackableModel $trackableModel,
        private PageTokenHelper $pageTokenHelper,
        private AssetTokenHelper $assetTokenHelper,
        private FormTokenHelper $formTokenHelper,
        private FocusTokenHelper $focusTokenHelper,
        private AuditLogModel $auditLogModel,
        private DynamicContentHelper $dynamicContentHelper,
        private DynamicContentModel $dynamicContentModel,
        private CorePermissions $security,
        private ContactTracker $contactTracker,
        private CompanyModel $companyModel,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            DynamicContentEvents::POST_SAVE         => ['onPostSave', 0],
            DynamicContentEvents::POST_DELETE       => ['onDelete', 0],
            DynamicContentEvents::TOKEN_REPLACEMENT => ['onTokenReplacement', 0],
            PageEvents::PAGE_ON_DISPLAY             => ['decodeTokens', 254],
        ];
    }

    /**
     * Add an entry to the audit log.
     */
    public function onPostSave(Events\DynamicContentEvent $event): void
    {
        $entity = $event->getDynamicContent();
        if ($details = $event->getChanges()) {
            $log = [
                'bundle'   => 'dynamicContent',
                'object'   => 'dynamicContent',
                'objectId' => $entity->getId(),
                'action'   => ($event->isNew()) ? 'create' : 'update',
                'details'  => $details,
            ];
            $this->auditLogModel->writeToLog($log);
        }
    }

    /**
     * Add a delete entry to the audit log.
     */
    public function onDelete(Events\DynamicContentEvent $event): void
    {
        $entity = $event->getDynamicContent();
        $log    = [
            'bundle'   => 'dynamicContent',
            'object'   => 'dynamicContent',
            'objectId' => $entity->deletedId,
            'action'   => 'delete',
            'details'  => ['name' => $entity->getName()],
        ];
        $this->auditLogModel->writeToLog($log);
    }

    public function onTokenReplacement(MauticEvents\TokenReplacementEvent $event): void
    {
        /** @var Lead $lead */
        $lead         = $event->getLead();
        $content      = $event->getContent();
        $clickthrough = $event->getClickthrough();

        if ($lead instanceof Lead && $content) {
            $leadArray = $lead->getProfileFields();
            try {
                $primaryCompany         = $this->companyModel->getCompanyLeadRepository()->getPrimaryCompanyByLeadId($lead->getId());
                $leadArray['companies'] = [$primaryCompany];
            } catch (PrimaryCompanyNotFoundException) {
            }
            $tokens = array_merge(
                TokenHelper::findLeadTokens($content, $leadArray),
                $this->pageTokenHelper->findPageTokens($content, $clickthrough),
                $this->assetTokenHelper->findAssetTokens($content, $clickthrough),
                $this->formTokenHelper->findFormTokens($content),
                $this->focusTokenHelper->findFocusTokens($content)
            );

            [$content, $trackables] = $this->trackableModel->parseContentForTrackables(
                $content,
                $tokens,
                'dynamicContent',
                $clickthrough['dynamic_content_id']
            );

            $dwc     =  $this->dynamicContentModel->getEntity($clickthrough['dynamic_content_id']);
            $utmTags = [];

            if ($dwc instanceof DynamicContent) {
                $utmTags = $dwc->getUtmTags();
            }

            /**
             * @var string    $token
             * @var Trackable $trackable
             */
            foreach ($trackables as $token => $trackable) {
                $tokens[$token] = $this->trackableModel->generateTrackableUrl($trackable, $clickthrough, false, $utmTags);
            }

            $content = str_replace(array_keys($tokens), array_values($tokens), $content);

            $event->setContent($content);
        }
    }

    public function decodeTokens(PageDisplayEvent $event): void
    {
        if (!$lead = $event->getLead()) {
            $lead = $this->security->isAnonymous() ? $this->contactTracker->getContact() : null;
        }

        if (!$lead) {
            return;
        }

        $content = $event->getContent();
        if (empty($content)) {
            return;
        }

        $hasLiteralOpener = str_contains($content, '{dwc=');
        if (!$hasLiteralOpener && false === stripos($content, '%7Bdwc=') && false === stripos($content, 'data-slot')) {
            $event->setContent($content);

            return;
        }

        // replace slots
        $dom = new \DOMDocument('1.0', 'utf-8');
        $dom->loadHTML(mb_encode_numericentity($content, [0x80, 0x10FFFF, 0, 0xFFFFF], 'UTF-8'), LIBXML_NOERROR);
        $xpath = new \DOMXPath($dom);

        $contentSlots = $xpath->query('//*[@data-slot="dwc"]');
        if (!$hasLiteralOpener && 0 === $contentSlots->length) {
            // Parsing decodes HTML-escaped examples into literal braces. They
            // must not activate DWC; encoded tokens activate only in attributes.
            $hasEncodedAttribute = false;
            $attributes = $xpath->query('//@*');
            if (false !== $attributes) {
                foreach ($attributes as $attribute) {
                    if (preg_match('/%7Bdwc=[^}]*?%7D/i', $attribute->nodeValue)) {
                        $hasEncodedAttribute = true;
                        break;
                    }
                }
            }
            if (!$hasEncodedAttribute) {
                $event->setContent($content);

                return;
            }
        }

        $slotContents = [];
        for ($i = 0; $i < $contentSlots->length; ++$i) {
            $slot = $contentSlots->item($i);
            if (!$slot instanceof \DOMElement || !$slotName = $slot->getAttribute('data-param-slot-name')) {
                continue;
            }
            if ($slotContent = $this->dynamicContentHelper->getDynamicContentForLead($slotName, $lead)) {
                $slotContents[$i] = $slotContent;
            }
        }

        $escapedOpeners = [];
        $rawInputs = [$content, ...array_values($slotContents)];
        $hasEscapedInput = false;
        foreach ($rawInputs as $rawInput) {
            if (str_contains($rawInput, '&')) {
                $hasEscapedInput = true;
                break;
            }
        }
        if ($hasEscapedInput) {
            // Reserve against all original page/slot source before parsing its
            // escaped openers. Later token results are restored in one pass and
            // cannot be rescanned as one of these markers.
            // Entity references can spell a literal marker after HTML parsing.
            // Reserve against what the same HTML parsers actually produce,
            // including numeric references without a trailing semicolon.
            $markerInputs = [$content, $dom->saveHTML(), ...array_values($slotContents)];
            $html5 = new HTML5(['disable_html_ns' => true]);
            foreach ($slotContents as $slotContent) {
                $markerInputs[] = $html5->saveHTML($html5->loadHTMLFragment($slotContent));
            }
            $escapedPrefix = $this->getOpaqueMarkerPrefix(implode(' ', $markerInputs));
            $protected = $this->protectEscapedOpeningBraces($content, $escapedPrefix, $escapedOpeners);
            if (null === $protected) {
                $event->setContent($content);

                return;
            }
            if ($protected !== $content) {
                $dom->loadHTML(mb_encode_numericentity($protected, [0x80, 0x10FFFF, 0, 0xFFFFF], 'UTF-8'), LIBXML_NOERROR);
                $xpath = new \DOMXPath($dom);
                $contentSlots = $xpath->query('//*[@data-slot="dwc"]');
            }
            foreach ($slotContents as $i => $slotContent) {
                $protected = $this->protectEscapedOpeningBraces($slotContent, $escapedPrefix, $escapedOpeners);
                if (null === $protected) {
                    $event->setContent($content);

                    return;
                }
                $slotContents[$i] = $protected;
            }
        }
        foreach ($slotContents as $i => $slotContent) {
            $slot = $contentSlots->item($i);
            if (!$slot instanceof \DOMElement) {
                continue;
            }
            // Insert actual slot markup before discovering tokens. Fallback
            // content that is replaced must not render or count impressions.
            $newnode = $dom->createDocumentFragment();
            $fragment = (new HTML5(['disable_html_ns' => true]))->loadHTMLFragment($slotContent);
            foreach ($fragment->childNodes as $child) {
                $newnode->appendChild($dom->importNode($child, true));
            }
            if ($slot->parentNode instanceof \DOMNode) {
                $slot->parentNode->replaceChild($newnode, $slot);
            }
        }

        $content = $dom->saveHTML();
        $tokens = $this->findContentTokens($dom, $lead, $escapedOpeners);
        if ([] === $tokens) {
            $event->setContent(strtr($content, $escapedOpeners));

            return;
        }

        // These tokens need to be replaced after the content, because otherwise the replaced tokens will have encoded
        // HTML entities, which do not conform the tests.
        $result = [];
        foreach ($tokens as $token => $dwc) {
            $result[$token] = $dwc['content'];
        }

        // Work with actual DOM attributes, not quoted strings in script/text.
        // Insert every replacement only after serialization, so replacement
        // content cannot be parsed again or collide with a restored attribute.
        $opaqueReplacements = [];
        $attributeReplacements = [];
        $encodedLookup = [];
        foreach ($result as $token => $replacement) {
            $encoded = str_replace(['{', '}'], ['%7B', '%7D'], $token);
            $safeReplacement = htmlspecialchars(strip_tags($replacement), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
            $attributeReplacements[strtolower($token)] ??= $safeReplacement;
            $attributeReplacements[strtolower($encoded)] ??= $safeReplacement;
            foreach ($this->getEncodedTokenSpellings($token) as $spelling) {
                $encodedLookup[strtolower($spelling)] ??= $token;
            }
        }
        // Only existing page text can collide: strtr never scans inserted
        // values again. Reserve a generation once without copying replacements.
        $markerPrefix = $this->getOpaqueMarkerPrefix($content);
        $encodedTrie = $this->buildEncodedTokenTrie($encodedLookup);
        $resolvedTokenLookup = array_fill_keys(array_keys($result), true);
        $attributes = $xpath->query('//@*');
        if (false !== $attributes) {
            foreach ($attributes as $attribute) {
                if (!$attribute instanceof \DOMAttr || null === $attribute->ownerElement) {
                    continue;
                }
                $value = $attribute->nodeValue;
                $matches = $this->getDwcTokenMatches($value, $encodedLookup, true, $encodedTrie, $escapedOpeners, knownTokens: $resolvedTokenLookup, recoverMixedOpeners: true);
                if (null === $matches) {
                    continue;
                }
                $parts = '';
                $position = 0;
                foreach ($matches as $match) {
                    $replacement = $attributeReplacements[strtolower($match['token'])] ?? null;
                    if (null === $replacement) {
                        continue;
                    }
                    $placeholder = $markerPrefix.'attribute_'.count($opaqueReplacements).'__';
                    $opaqueReplacements[$placeholder] = $replacement;
                    $parts .= substr($value, $position, $match['offset'] - $position).$placeholder;
                    $position = $match['offset'] + $match['length'];
                }
                $value = $parts.substr($value, $position);
                if ($value !== $attribute->nodeValue) {
                    // Mutate the existing attribute rather than looking it up by
                    // local name, which can address a different SVG namespace.
                    while ($attribute->firstChild) {
                        $attribute->removeChild($attribute->firstChild);
                    }
                    $attribute->appendChild($dom->createTextNode($value));
                }
            }
        }

        $textReplacements = [];
        foreach ($result as $token => $replacement) {
            $placeholder = $markerPrefix.'replacement_'.count($opaqueReplacements).'__';
            $textReplacements[$token] = $placeholder;
            $opaqueReplacements[$placeholder] = $replacement;
        }
        $textNodes = $xpath->query('//text()');
        if (false !== $textNodes) {
            foreach ($textNodes as $textNode) {
                $value = $textNode->nodeValue;
                $matches = $this->getDwcTokenMatches($value, [], false, $encodedTrie, $escapedOpeners, 'text');
                if (null === $matches) {
                    continue;
                }
                $parts = [];
                $position = 0;
                foreach ($matches as $match) {
                    $replacement = $textReplacements[$match['value']] ?? null;
                    if (null === $replacement) {
                        continue;
                    }
                    $parts[] = substr($value, $position, $match['offset'] - $position);
                    $parts[] = $replacement;
                    $position = $match['offset'] + $match['length'];
                }
                $updatedText = implode('', $parts).substr($value, $position);
                if ($updatedText !== $value) {
                    $textNode->nodeValue = $updatedText;
                }
            }
        }

        $event->setContent(strtr($dom->saveHTML(), $opaqueReplacements + $escapedOpeners));
    }

    /**
     * @param array<string, string> $escapedOpeners
     *
     * @return array<string, array{content: string, filters: mixed}>
     */
    private function findContentTokens(\DOMDocument $content, Lead $lead, array $escapedOpeners): array
    {
        $source = $this->getTokenDiscoveryContent($content, escapedOpeners: $escapedOpeners);
        preg_match_all(DynamicContentHelper::DYNAMIC_WEB_CONTENT_REGEX, $source, $matches);
        if ([] === $matches[0]) {
            return [];
        }
        $tokens = $this->dynamicContentHelper->findDwcTokens(implode(' ', $matches[0]), $lead);

        // A failed outer name must not hide a later complete name. Collect all
        // ambiguous candidates first, then resolve them in one lookup. The
        // matcher still runs longest-first in the second pass, but candidate
        // discovery no longer performs one database lookup per slot boundary.
        $candidates = [];
        $collect = static function (string $token) use (&$candidates, $tokens): bool {
            if (isset($tokens[$token])) {
                return true;
            }
            $candidates[$token] = true;

            return false;
        };
        $this->getTokenDiscoveryContent($content, recoverEncodedOpeners: true, resolvedTokens: array_keys($tokens), escapedOpeners: $escapedOpeners, recoverMixedOpeners: true, resolve: $collect);
        $recoveredTokens = [];
        if ([] !== $candidates) {
            $slotNames = array_map(static fn (string $token): string => substr($token, strlen('{dwc='), -1), array_keys($candidates));
            // Fetch metadata in one query; resolve content only after the
            // longest recovered token has been selected.
            $recoveredTokens = $this->dynamicContentHelper->findDwcTokensBySlotNames($slotNames, null);
        }
        $selectedRecoveredTokens = [];
        $resolve = static function (string $token) use (&$selectedRecoveredTokens, $tokens, $recoveredTokens): bool {
            if (!isset($tokens[$token]) && !isset($recoveredTokens[$token])) {
                return false;
            }

            if (isset($recoveredTokens[$token])) {
                $selectedRecoveredTokens[$token] = true;
            }

            return true;
        };
        $this->getTokenDiscoveryContent($content, recoverEncodedOpeners: true, resolvedTokens: array_keys($tokens), escapedOpeners: $escapedOpeners, recoverMixedOpeners: true, resolve: $resolve);

        $selectedRecoveredTokens = array_intersect_key($recoveredTokens, $selectedRecoveredTokens);
        foreach ($selectedRecoveredTokens as $token => &$dwc) {
            $slotName = substr($token, strlen('{dwc='), -1);
            $dwc['content'] = $this->dynamicContentHelper->getDynamicContentSlotForLead($slotName, $lead);
        }
        unset($dwc);

        return $tokens + $selectedRecoveredTokens;
    }

    /**
     * @param array<string, string>                                                   $encodedLookup
     * @param array{children: array<int, array<string, int>>, ends: array<int, true>} $encodedTrie
     * @param array<string, string>                                                   $escapedOpeners
     * @param 'attribute'|'literal'|'text'                                            $context
     * @param array<string, true>                                                     $knownTokens
     * @param \Closure(string): bool|null                                             $resolve
     *
     * @return list<array{value: string, token: string, offset: int, length: int}>|null
     */
    private function getDwcTokenMatches(string $value, array $encodedLookup, bool $recoverEncodedOpeners, array $encodedTrie, array $escapedOpeners = [], string $context = 'attribute', array $knownTokens = [], bool $recoverMixedOpeners = false, ?\Closure $resolve = null): ?array
    {
        $logical = $this->getEscapedValueContext($value, $escapedOpeners);
        if (null === $logical) {
            return null;
        }
        $value = $logical['value'];
        $pattern = match ($context) {
            'text' => DynamicContentHelper::DYNAMIC_WEB_CONTENT_REGEX,
            'literal' => '/\{dwc=[^\r\n}]*\}/i',
            default => '/\{dwc=[^\r\n}]*\}|%7Bdwc=[^}]*?%7D/i',
        };
        $result = [];
        $offset = 0;
        $lowerValue = strtolower($value);
        $mixedBoundary = 0;
        $mixedEnd = null;
        $mixedBrace = null;
        $closingEnds = [];
        if (null !== $resolve) {
            $close = 0;
            while (false !== ($close = strpos($lowerValue, '%7d', $close))) {
                $closingEnds[] = $close += 3;
            }
        }
        while ($offset < strlen($value)) {
            // Constant size: slot names are looked up, never inserted into PCRE.
            $matched = preg_match($pattern, $value, $match, PREG_OFFSET_CAPTURE, $offset);
            if (false === $matched) {
                return null;
            }
            if (0 === $matched) {
                break;
            }
            [$raw, $start] = $match[0];
            $literal = str_starts_with($raw, '{');
            if ($literal && isset($logical['escaped'][$start])) {
                // An escaped opener owns the whole literal example, including
                // nested raw openers. Never recover a token from inside it.
                $offset = $start + strlen($raw);
                continue;
            }
            if (!$literal) {
                // A known name can contain literal percent-closing text. Match
                // its longest complete prefix before treating %7D as a delimiter.
                $knownEnd = $this->getKnownEncodedTokenEnd($encodedTrie, $lowerValue, $start);
                if (null !== $knownEnd) {
                    $raw = substr($value, $start, $knownEnd - $start);
                } elseif (!$recoverEncodedOpeners) {
                    // A real inner brace marks a mixed spelling. Try its complete
                    // encoded extent first, including literal %7D in the name;
                    // unresolved extents use the ordinary short recovery pass.
                    // Cache one boundary window, never rescan the tail per token.
                    if ($start >= $mixedBoundary) {
                        $mixedBoundary = $start + strcspn($value, "\r\n}", $start);
                        $window = substr($value, $start, $mixedBoundary - $start);
                        $lastClose = strripos($window, '%7D');
                        $lastBrace = false === $lastClose ? false : strrpos(substr($window, 0, $lastClose + 3), '{');
                        $mixedEnd = false === $lastClose ? null : $start + $lastClose + 3;
                        $mixedBrace = false === $lastBrace ? null : $start + $lastBrace;
                    }
                    if (null !== $mixedBrace && $mixedBrace >= $start && null !== $mixedEnd) {
                        $raw = substr($value, $start, $mixedEnd - $start);
                    }
                }
            }
            if (!$literal && null !== $resolve && null === $knownEnd) {
                // Additional recovery candidates obey the persisted slot-name
                // length. The original complete-name pass remains unchanged.
                // UTF-8 needs at most four bytes per character; binary search
                // avoids scanning every later closing delimiter for each token.
                if ($start >= $mixedBoundary) {
                    $mixedBoundary = $start + strcspn($value, "\r\n}", $start);
                }
                $limit = min($mixedBoundary, $start + 4 * DynamicContent::SLOT_NAME_MAX_LENGTH + strlen('%7Bdwc=%7D'));
                $low = 0;
                $high = count($closingEnds);
                while ($low < $high) {
                    $middle = intdiv($low + $high, 2);
                    if ($closingEnds[$middle] <= $limit) {
                        $low = $middle + 1;
                    } else {
                        $high = $middle;
                    }
                }
                $selected = false;
                for ($i = $low - 1; $i >= 0 && $closingEnds[$i] > $start + strlen('%7Bdwc='); --$i) {
                    $candidate = substr($value, $start, $closingEnds[$i] - $start);
                    $name = substr($candidate, strlen('%7Bdwc='), -strlen('%7D'));
                    if (!str_contains($name, '{')) {
                        continue;
                    }
                    if (mb_strlen($name, 'UTF-8') <= DynamicContent::SLOT_NAME_MAX_LENGTH && $resolve('{dwc='.$name.'}')) {
                        $raw = $candidate;
                        $selected = true;
                        break;
                    }
                }
                if (!$selected) {
                    $name = substr($raw, strlen('%7Bdwc='), -strlen('%7D'));
                    $token = '{dwc='.(str_contains($name, '{') ? $name : str_ireplace('%7B', '{', $name)).'}';
                    if (!$resolve($token)) {
                        $offset = $start + strlen('%7Bdwc=');
                        continue;
                    }
                }
            }
            $inner = $literal ? '' : substr($raw, strlen('%7Bdwc='), -strlen('%7D'));
            $hasRealInnerBrace = str_contains($inner, '{');
            $token = $literal ? $raw : ($encodedLookup[strtolower($raw)] ?? '{dwc='.($hasRealInnerBrace ? $inner : str_ireplace('%7B', '{', $inner)).'}');
            // Encoding a real inner brace can collide with literal %7B text in
            // another name. Resolve logical names in their own exact namespace.
            $resolved = isset($knownTokens[$token]) || (null !== $resolve && $resolve($token));
            if (!$literal && (!$hasRealInnerBrace || $recoverMixedOpeners) && $recoverEncodedOpeners && !$resolved && !isset($encodedLookup[strtolower($raw)])) {
                $inner = substr($raw, strlen('%7Bdwc='));
                if (false !== stripos($inner, '%7Bdwc=') || false !== stripos($inner, '{dwc=')) {
                    $offset = $start + strlen('%7Bdwc=');
                    continue;
                }
            }
            $protectedStart = $this->getProtectedOffset($start, $logical['offsets']);
            $protectedEnd = $this->getProtectedOffset($start + strlen($raw), $logical['offsets']);
            $result[] = ['value' => $raw, 'token' => $token, 'offset' => $protectedStart, 'length' => $protectedEnd - $protectedStart];
            $offset = $start + strlen($raw);
        }

        return $result;
    }

    /** @return list<string> */
    private function getEncodedTokenSpellings(string $token): array
    {
        // A URI can encode the outer delimiters while an HTML entity supplies
        // a real inner brace. Keep literal percent text in that known name.
        return array_values(array_unique([
            str_replace(['{', '}'], ['%7B', '%7D'], $token),
            '%7B'.substr($token, 1, -1).'%7D',
        ]));
    }

    /**
     * @param array<string, string> $encodedLookup
     *
     * @return array{children: array<int, array<string, int>>, ends: array<int, true>}
     */
    private function buildEncodedTokenTrie(array $encodedLookup): array
    {
        $children = [[]];
        $ends = [];
        foreach ($encodedLookup as $encoded => $token) {
            $node = 0;
            for ($i = 0; $i < strlen($encoded); ++$i) {
                if (!isset($children[$node][$encoded[$i]])) {
                    $children[$node][$encoded[$i]] = count($children);
                    $children[] = [];
                }
                $node = $children[$node][$encoded[$i]];
            }
            $ends[$node] = true;
        }

        return ['children' => $children, 'ends' => $ends];
    }

    /**
     * @param array{children: array<int, array<string, int>>, ends: array<int, true>} $trie
     */
    private function getKnownEncodedTokenEnd(array $trie, string $value, int $start): ?int
    {
        $node = 0;
        $end = null;
        for ($i = $start; $i < strlen($value); ++$i) {
            if (!isset($trie['children'][$node][$value[$i]])) {
                break;
            }
            $node = $trie['children'][$node][$value[$i]];
            if (isset($trie['ends'][$node])) {
                $end = $i + 1;
            }
        }

        return $end;
    }

    /**
     * @param \Closure(string): bool|null $resolve
     * @param list<string>                $resolvedTokens
     * @param array<string, string>       $escapedOpeners
     */
    private function getTokenDiscoveryContent(\DOMDocument $content, bool $recoverEncodedOpeners = false, array $resolvedTokens = [], array $escapedOpeners = [], bool $recoverMixedOpeners = false, ?\Closure $resolve = null): string
    {
        // Scan actual text/attributes independently; never join their values.
        $xpath = new \DOMXPath($content);
        $nodes = $xpath->query('.//text() | .//@*', $content);
        $tokens = [];
        if (false === $nodes) {
            return '';
        }
        $encodedLookup = [];
        $resolvedLookup = [];
        foreach ($resolvedTokens as $token) {
            $resolvedLookup[$token] = true;
            foreach ($this->getEncodedTokenSpellings($token) as $spelling) {
                $encodedLookup[strtolower($spelling)] ??= $token;
            }
        }
        $knownLookup = $encodedLookup;
        $emptyTrie = $this->buildEncodedTokenTrie([]);
        if (!$recoverEncodedOpeners) {
            // Literal occurrences establish exact names before encoded discovery,
            // including percent sequences that are part of the name itself.
            foreach ($nodes as $node) {
                $literalTokens = $this->getDwcTokenMatches($node->nodeValue, [], false, $emptyTrie, $escapedOpeners, 'literal');
                if (null === $literalTokens) {
                    return '';
                }
                foreach ($literalTokens as $match) {
                    $token = $match['token'];
                    foreach ($this->getEncodedTokenSpellings($token) as $spelling) {
                        $knownLookup[strtolower($spelling)] ??= $token;
                    }
                }
            }
        }
        $encodedTrie = $this->buildEncodedTokenTrie($knownLookup);
        foreach ($nodes as $node) {
            if (!$node instanceof \DOMAttr) {
                // Text replacement only expands literal tokens. Encoded text is
                // displayed unchanged and must not render/count hidden content.
                $literalMatches = $this->getDwcTokenMatches($node->nodeValue, [], false, $emptyTrie, $escapedOpeners, 'text');
                if (null === $literalMatches) {
                    return '';
                }
                foreach ($literalMatches as $match) {
                    $token = $match['token'];
                    if (!isset($resolvedLookup[$token])) {
                        $tokens[] = $token;
                    }
                }
                continue;
            }
            $matches = $this->getDwcTokenMatches($node->nodeValue, $knownLookup, $recoverEncodedOpeners, $encodedTrie, $escapedOpeners, knownTokens: $resolvedLookup, recoverMixedOpeners: $recoverMixedOpeners, resolve: $resolve);
            if (null === $matches) {
                return '';
            }
            foreach ($matches as $match) {
                if (!isset($encodedLookup[strtolower($match['value'])])) {
                    $tokens[] = $match['token'];
                }
            }
        }

        return implode(' ', array_unique($tokens));
    }

    /**
     * @param array<string, string> $escapedOpeners
     *
     * @return array{value: string, escaped: array<int, true>, offsets: list<array{logical: int, delta: int}>}|null
     */
    private function getEscapedValueContext(string $value, array $escapedOpeners): ?array
    {
        if ([] === $escapedOpeners) {
            return ['value' => $value, 'escaped' => [], 'offsets' => []];
        }
        if (false === preg_match_all('/MAUTIC_DWC_OPAQUE_\d+_escaped_\d+__/', $value, $markers, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $parts = [];
        $escaped = [];
        $offsets = [];
        $position = 0;
        $logicalLength = 0;
        foreach ($markers[0] as [$marker, $start]) {
            if (!isset($escapedOpeners[$marker])) {
                continue;
            }
            $part = substr($value, $position, $start - $position);
            $parts[] = $part;
            $logicalLength += strlen($part);
            $escaped[$logicalLength] = true;
            $parts[] = '{';
            ++$logicalLength;
            $position = $start + strlen($marker);
            $offsets[] = ['logical' => $logicalLength, 'delta' => $position - $logicalLength];
        }
        if ([] === $offsets) {
            return ['value' => $value, 'escaped' => [], 'offsets' => []];
        }
        $parts[] = substr($value, $position);

        return ['value' => implode('', $parts), 'escaped' => $escaped, 'offsets' => $offsets];
    }

    /**
     * @param list<array{logical: int, delta: int}> $offsets
     */
    private function getProtectedOffset(int $position, array $offsets): int
    {
        $low = 0;
        $high = count($offsets) - 1;
        $delta = 0;
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            if ($offsets[$middle]['logical'] <= $position) {
                $delta = $offsets[$middle]['delta'];
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }

        return $position + $delta;
    }

    /**
     * @param array<string, string> $escapedOpeners
     */
    private function protectEscapedOpeningBraces(string $content, string $prefix, array &$escapedOpeners): ?string
    {
        return preg_replace_callback('/&(?:\#[xX][0-9a-f]+;?|\#[0-9]+;?|[a-z][a-z0-9]+;)/i',
            static function (array $match) use ($prefix, &$escapedOpeners): string {
                $entity = $match[0];
                $decoded = html_entity_decode($entity.(str_ends_with($entity, ';') ? '' : ';'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ('{' !== $decoded) {
                    return $entity;
                }
                $marker = $prefix.'escaped_'.count($escapedOpeners).'__';
                $escapedOpeners[$marker] = $entity;

                return $marker;
            }, $content);
    }

    private function getOpaqueMarkerPrefix(string $content): string
    {
        $base = 'MAUTIC_DWC_OPAQUE_';
        $used = [];
        foreach (explode($base, $content) as $position => $suffix) {
            if (0 === $position) {
                continue;
            }
            $separator = strpos($suffix, '_');
            if (false !== $separator) {
                $generation = substr($suffix, 0, $separator);
                if ('' !== $generation && ctype_digit($generation)) {
                    $used[$generation] = true;
                }
            }
        }
        $generation = 0;
        while (isset($used[(string) $generation])) {
            ++$generation;
        }

        return $base.$generation.'_';
    }
}
