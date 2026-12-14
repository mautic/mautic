<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\EventListener;

use Mautic\CoreBundle\Event\BuildJsEvent;
use Mautic\CoreBundle\Event\BuildJsScope;
use Mautic\CoreBundle\EventListener\BuildJsSubscriber;
use PHPUnit\Framework\TestCase;

final class BuildJsSubscriberTest extends TestCase
{
    public function testRuntimeIsAnonymousAndExposesThePublicRuntimeApi(): void
    {
        $event = new BuildJsEvent('', true, [BuildJsScope::RUNTIME]);

        new BuildJsSubscriber()->onBuildJs($event);

        $js = $event->getJs();
        $this->assertStringContainsString('MauticJS.makeCORSRequest = function', $js);
        $this->assertStringContainsString('MauticJS.appendTrackedContact = function(data)', $js);
        $this->assertStringContainsString('MauticJS.requestWithCredentials = false', $js);
        $this->assertStringContainsString('MauticJS.trackingEnabled = false', $js);
        $this->assertStringContainsString('MauticJS.runtimeReady = true', $js);
        $this->assertStringContainsString('MauticJS.beforeFirstEventDelivery = function', $js);
        $this->assertStringNotContainsString("localStorage.getItem('mtc_id')", $js);
        $this->assertStringNotContainsString('MauticJS.getTrackedContact = function', $js);
        $this->assertStringNotContainsString('MauticJS.checkForTrackingPixel = function', $js);
    }

    public function testTrackingRestoresIdentityAndCredentialedRequests(): void
    {
        $event = new BuildJsEvent('', true, [BuildJsScope::TRACKING]);

        new BuildJsSubscriber()->onBuildJs($event);

        $js = $event->getJs();
        $this->assertStringContainsString('MauticJS.runtimeReady !== true', $js);
        $this->assertStringContainsString('MauticJS.trackingEnabled = true', $js);
        $this->assertStringContainsString('MauticJS.requestWithCredentials = true', $js);
        $this->assertStringContainsString("localStorage.getItem('mtc_id')", $js);
        $this->assertStringContainsString('MauticJS.setTrackedContact = function', $js);
        $this->assertStringContainsString('MauticJS.checkForTrackingPixel = function', $js);
        $this->assertStringNotContainsString('MauticJS.serialize = function', $js);
        $this->assertStringNotContainsString('MauticJS.setCookie = function', $js);
    }

    public function testContactLookupAfterAPixelCarriesThePrivacySignalsOfThePageView(): void
    {
        $event = new BuildJsEvent('', true, [BuildJsScope::TRACKING]);

        new BuildJsSubscriber()->onBuildJs($event);

        $js = $event->getJs();
        $this->assertStringContainsString("var signals    = ['do_not_track', 'global_privacy_control'];", $js);
        $this->assertStringContainsString('MauticJS.getPrivacySignalQuery(MauticJS.serialize(detail.params || {}))', $js, 'the parameters of an image fallback go with the lookup as the image sent them');
        $this->assertStringContainsString("var url = MauticJS.contactIdUrl + (privacySignalQuery ? '?' + privacySignalQuery : '');", $js);
        $this->assertStringContainsString("var pixelUrl           = MauticJS.trackingPixel.src.split('#')[0];", $js, 'a question mark in the fragment of a pixel URL starts no query');
        $this->assertStringContainsString("'image': true, 'privacySignalQuery': privacySignalQuery}", $js, 'the signal parameters of a pixel found on the page go with the lookup untouched');
        $this->assertStringNotContainsString("value === '1' || value === 'true'", $js, 'what a value means is left to the server');
        $this->assertSame(1, substr_count($js, 'MauticJS.getTrackedContact('), 'every contact lookup the script makes carries the signals');
    }

    public function testAGetRequestKeepsTheQueryItsUrlAlreadyHas(): void
    {
        $event = new BuildJsEvent('', true, [BuildJsScope::RUNTIME]);

        new BuildJsSubscriber()->onBuildJs($event);

        $this->assertStringContainsString("url = url + (url.indexOf('?') === -1 ? '?' : '&') + query;", $event->getJs());
    }

    public function testLegacyBuildContainsRuntimeBeforeTracking(): void
    {
        $event = new BuildJsEvent('', true);

        new BuildJsSubscriber()->onBuildJs($event);

        $js = $event->getJs();
        $this->assertLessThan(strpos($js, 'MauticJS.trackingEnabled = true'), strpos($js, 'MauticJS.runtimeReady = true'));
    }
}
