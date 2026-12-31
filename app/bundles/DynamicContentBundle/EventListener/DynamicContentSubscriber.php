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

        $tokens = $this->findContentTokens($content, $lead, resolveEmpty: true);

        // replace slots
        $dom = new \DOMDocument('1.0', 'utf-8');
        $dom->loadHTML(mb_encode_numericentity($content, [0x80, 0x10FFFF, 0, 0xFFFFF], 'UTF-8'), LIBXML_NOERROR);
        $xpath = new \DOMXPath($dom);

        $contentSlots = $xpath->query('//*[@data-slot="dwc"]');

        for ($i = 0; $i < $contentSlots->length; ++$i) {
            $slot = $contentSlots->item($i);
            if (!$slot instanceof \DOMElement) {
                continue;
            }
            if (!$slotName = $slot->getAttribute('data-param-slot-name')) {
                continue;
            }

            if (!$slotContent = $this->dynamicContentHelper->getDynamicContentForLead($slotName, $lead)) {
                continue;
            }

            // Discover tokens introduced only by this slot, including URL-encoded
            // braces, without resolving already discovered tokens a second time.
            $tokens = $this->findContentTokens($slotContent, $lead, $tokens);

            $newnode = $dom->createDocumentFragment();
            if ([] !== $tokens) {
                // Slot markup must participate in the same attribute-aware
                // token pass as the surrounding page, rather than raw CDATA.
                // Parse actual HTML5 structure, including raw script text,
                // comments and quoted attributes, before escaping token values.
                // HTML5 is an existing production DomCrawler dependency.
                $fragment = (new HTML5(['disable_html_ns' => true]))->loadHTMLFragment($slotContent);
                foreach ($fragment->childNodes as $child) {
                    $newnode->appendChild($dom->importNode($child, true));
                }
            } else {
                $newnode->appendXML('<![CDATA['.mb_encode_numericentity($slotContent, [0x80, 0x10FFFF, 0, 0xFFFFF], 'UTF-8').']]>');
            }
            if ($slot->parentNode instanceof \DOMNode) {
                $slot->parentNode->replaceChild($newnode, $slot);
            }
        }

        $content = $dom->saveHTML();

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
        $collisionContent = $content.implode('', $result);
        // Prefer complete known encoded names before recovering from an
        // incomplete opener. A valid name may itself contain opener-like text.
        $attributePattern = $this->getDwcTokenPattern(array_keys($result));
        $attributes = $xpath->query('//@*');
        if (false !== $attributes) {
            foreach ($attributes as $attribute) {
                if (!$attribute instanceof \DOMAttr || null === $attribute->ownerElement) {
                    continue;
                }
                $value = $attribute->nodeValue;
                $value = preg_replace_callback(
                    $attributePattern,
                    function (array $match) use ($result, &$collisionContent, &$opaqueReplacements): string {
                        foreach ($result as $token => $replacement) {
                            $encodedToken = str_replace(['{', '}'], ['%7B', '%7D'], $token);
                            if (0 !== strcasecmp($match[0], $token) && 0 !== strcasecmp($match[0], $encodedToken)) {
                                continue;
                            }
                            $placeholder = $this->getOpaquePlaceholder('attribute', $collisionContent, $replacement, count($opaqueReplacements));
                            $opaqueReplacements[$placeholder] = htmlspecialchars(strip_tags($replacement), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
                            $collisionContent .= $placeholder;

                            return $placeholder;
                        }

                        return $match[0];
                    },
                    $value
                );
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
            $placeholder = $this->getOpaquePlaceholder('replacement', $collisionContent, $replacement, count($opaqueReplacements));
            $textReplacements[$token] = $placeholder;
            $opaqueReplacements[$placeholder] = $replacement;
            $collisionContent .= $placeholder;
        }
        $textNodes = $xpath->query('//text()');
        if (false !== $textNodes) {
            foreach ($textNodes as $textNode) {
                $textNode->nodeValue = preg_replace_callback(DynamicContentHelper::DYNAMIC_WEB_CONTENT_REGEX, static fn (array $match): string => $textReplacements[$match[0]] ?? $match[0], $textNode->nodeValue);
            }
        }

        $event->setContent(strtr($dom->saveHTML(), $opaqueReplacements));
    }

    /**
     * @param array<string, array{content: string, filters: mixed}> $knownTokens
     *
     * @return array<string, array{content: string, filters: mixed}>
     */
    private function findContentTokens(string $content, Lead $lead, array $knownTokens = [], bool $resolveEmpty = false): array
    {
        $source = $this->getTokenDiscoveryContent($content);
        preg_match_all(DynamicContentHelper::DYNAMIC_WEB_CONTENT_REGEX, $source, $matches);
        $pending = array_diff($matches[0], array_keys($knownTokens));
        $tokens = $knownTokens;
        if ($resolveEmpty || [] !== $pending) {
            $tokens += $this->dynamicContentHelper->findDwcTokens(implode(' ', $pending), $lead);
        }

        // Resolve complete encoded names first. Only unresolved encoded text may
        // fall back to a later opener, without rendering either slot twice.
        preg_match_all(DynamicContentHelper::DYNAMIC_WEB_CONTENT_REGEX, $this->getTokenDiscoveryContent($content, recoverEncodedOpeners: true, resolvedTokens: array_keys($tokens)), $fallback);
        $unresolved = array_diff($fallback[0], $matches[0], array_keys($tokens));
        if ([] !== $unresolved) {
            $tokens += $this->dynamicContentHelper->findDwcTokens(implode(' ', $unresolved), $lead);
        }

        return $tokens;
    }

    /**
     * @param list<string> $knownTokens
     */
    private function getDwcTokenPattern(array $knownTokens, bool $recoverEncodedOpeners = true): string
    {
        $encodedTokens = array_map(static fn (string $token): string => str_replace(['{', '}'], ['%7B', '%7D'], $token), $knownTokens);
        usort($encodedTokens, static fn (string $left, string $right): int => strlen($right) <=> strlen($left));
        $encodedPatterns = array_map(static fn (string $token): string => preg_quote($token, '/'), $encodedTokens);
        $prefix = [] !== $encodedPatterns ? implode('|', $encodedPatterns).'|' : '';

        return '/'.$prefix.($recoverEncodedOpeners
            ? '\{dwc=([^}]*)\}|%7Bdwc=((?:(?!%7Bdwc=|\{dwc=)[^}])*?)%7D'
            : '\{dwc=([^}]*)\}|%7Bdwc=([^}]*?)%7D').'/i';
    }

    /**
     * @param list<string> $resolvedTokens
     */
    private function getTokenDiscoveryContent(string $content, bool $recoverEncodedOpeners = false, array $resolvedTokens = []): string
    {
        // Discover each actual text/attribute value independently: an incomplete
        // opener cannot consume markup or a complete token in another node.
        $fragment = (new HTML5(['disable_html_ns' => true]))->loadHTMLFragment($content);
        $xpath = new \DOMXPath($fragment->ownerDocument);
        $nodes = $xpath->query('.//text() | .//@*', $fragment);
        $tokens = [];
        if (false === $nodes) {
            return '';
        }
        foreach ($nodes as $node) {
            $pattern = $this->getDwcTokenPattern($resolvedTokens, $recoverEncodedOpeners);
            preg_match_all($pattern, $node->nodeValue, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $resolved = false;
                foreach ($resolvedTokens as $token) {
                    if (0 === strcasecmp($match[0], str_replace(['{', '}'], ['%7B', '%7D'], $token))) {
                        $resolved = true;
                        break;
                    }
                }
                if ($resolved) {
                    // Consume the original span without deleting it or joining
                    // surrounding text into a token that was never present.
                    continue;
                }
                // Literal names retain their percent escapes byte-for-byte.
                $tokens[] = str_starts_with($match[0], '{') ? $match[0] : '{dwc='.str_ireplace('%7B', '{', $match[2]).'}';
            }
        }

        return implode(' ', array_unique($tokens));
    }

    private function getOpaquePlaceholder(string $type, string $content, string $replacement, int $index): string
    {
        do {
            $placeholder = "MAUTIC_DWC_OPAQUE_{$type}_{$index}__";
            ++$index;
        } while (str_contains($content, $placeholder) || str_contains($replacement, $placeholder));

        return $placeholder;
    }
}
