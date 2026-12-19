<?php

namespace Mautic\PageBundle\EventListener;

use Mautic\CoreBundle\Event\BuildJsEvent;
use Mautic\CoreBundle\Event\BuildJsScope;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\PageBundle\Helper\TrackingHelper;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

final readonly class BuildJsSubscriber
{
    public function __construct(
        private TrackingHelper $trackingHelper,
        private RouterInterface $router,
    ) {
    }

    #[AsEventListener(
        event: BuildJsEvent::class,
        priority: -255
    )]
    public function onBuildJs(BuildJsEvent $event): void
    {
        if (!$event->acceptsScope(BuildJsScope::TRACKING)) {
            return;
        }

        $pageTrackingUrl = $this->router->generate('mautic_page_tracker', [], UrlGeneratorInterface::ABSOLUTE_URL);
        // Determine if this is https
        $parts           = parse_url($pageTrackingUrl);
        $scheme          = $parts['scheme'];
        $pageTrackingUrl = str_replace(['http://', 'https://'], '', $pageTrackingUrl);

        $pageTrackingCORSUrl = str_replace(
            ['http://', 'https://'],
            '',
            $this->router->generate('mautic_page_tracker_cors', [], UrlGeneratorInterface::ABSOLUTE_URL)
        );
        $contactIdUrl = str_replace(
            ['http://', 'https://'],
            '',
            $this->router->generate('mautic_page_tracker_getcontact', [], UrlGeneratorInterface::ABSOLUTE_URL)
        );

        $js = <<<JS
(function(m, l, n, d) {
    if (!m || m.runtimeReady !== true) {
        return;
    }

    m.pageTrackingUrl = (l.protocol == 'https:' ? 'https:' : '{$scheme}:') + '//{$pageTrackingUrl}';
    m.pageTrackingCORSUrl = (l.protocol == 'https:' ? 'https:' : '{$scheme}:') + '//{$pageTrackingCORSUrl}';
    m.contactIdUrl = (l.protocol == 'https:' ? 'https:' : '{$scheme}:') + '//{$contactIdUrl}';

    m.getOs = function() {
        var OSName="Unknown OS";

        if (navigator.appVersion.indexOf("Win")!=-1) OSName="Windows";
        if (navigator.appVersion.indexOf("Mac")!=-1) OSName="MacOS";
        if (navigator.appVersion.indexOf("X11")!=-1) OSName="UNIX";
        if (navigator.appVersion.indexOf("Linux")!=-1) OSName="Linux";

        return OSName;
    }

    m.deliverPageEvent = function(event, params) {
        if (!m.firstDeliveryMade && params['counter'] > 0) {
            // Wait for the first delivery to complete so that the tracking information is set
            setTimeout(function () {
                m.deliverPageEvent(event, params);
            }, 5);
            
            return;
        }

        // Pre delivery events always take all known params and should use them in the request
        if (m.preEventDeliveryQueue.length && m.beforeFirstDeliveryMade === false) {
            for(var i = 0; i < m.preEventDeliveryQueue.length; i++) {
                m.preEventDeliveryQueue[i](params);
            }

            // In case the first delivery set sid, append it
            params = m.appendTrackedContact(params);

            m.beforeFirstDeliveryMade = true;
        }

        m.makeCORSRequest('POST', m.pageTrackingCORSUrl, params,
        function(response) {
            m.dispatchEvent('mauticPageEventDelivered', {'event': event, 'params': params, 'response': response});
        },
        function() {
            // CORS failed so load an image
            m.buildTrackingImage(event, params);
            m.firstDeliveryMade = true;
        });
    }
    
    m.buildTrackingImage = function(pageview, params) {
        delete m.trackingPixel;
        m.trackingPixel = new Image();

        if (typeof pageview[3] === 'object') {
            var events = ['onabort', 'onerror', 'onload'];
            for (var i = 0; i < events.length; i++) {
                var e = events[i];
                if (typeof pageview[3][e] === 'function') {
                    m.trackingPixel[e] = pageview[3][e];
                }
            }
        }
        
        m.trackingPixel.onload = function(e) {
            m.dispatchEvent('mauticPageEventDelivered', {'event': pageview, 'params': params, 'image': true});
        };

        m.trackingPixel.src = m.pageTrackingUrl + '?' + m.serialize(params);
    }

    m.pageViewCounter = 0;
    m.sendPageview = function(pageview) {
        var queue = [];

        if (!pageview) {
            if (typeof m.getInput === 'function') {
                queue = m.getInput('send', 'pageview');
            } else {
                return false;
            }
        } else {
            queue.push(pageview);
        }

        if (queue) {
            for (var i=0; i<queue.length; i++) {
                var event = queue[i];

                var params = {
                    page_title: d.title,
                    page_language: n.language,
                    preferred_locale: (n.language).replace('-', '_'),
                    page_referrer: (d.referrer) ? d.referrer.split('/')[2] : '',
                    page_url: l.href,
                    counter: m.pageViewCounter,
                    timezone_offset: new Date().getTimezoneOffset(),
                    resolution: window.screen.width + 'x' + window.screen.height,
                    platform: m.getOs(),
                    do_not_track: navigator.doNotTrack == 1,
                    global_privacy_control: navigator.globalPrivacyControl === true
                };
                
                if (window.Intl && window.Intl.DateTimeFormat) {
                    params.timezone =  new window.Intl.DateTimeFormat().resolvedOptions().timeZone;
                }
                
                params = m.appendTrackedContact(params);
                
                // Merge user defined tracking pixel parameters.
                if (typeof event[2] === 'object') {
                    for (var attr in event[2]) {
                        params[attr] = event[2][attr];
                    }
                }

                // A page can add an opt-out of its own, but it can't take away the one the browser sends. The server
                // takes the last value of a name, and reads names such as "do.not.track" as the same one, so those
                // are dropped and the signal of the browser goes last.
                var keepBrowserSignal = function(signal) {
                    for (var name in params) {
                        if (m.getPrivacySignalName(name) === signal) {
                            delete params[name];
                        }
                    }

                    params[signal] = true;
                };
                if (navigator.doNotTrack == 1) {
                    keepBrowserSignal('do_not_track');
                }
                if (navigator.globalPrivacyControl === true) {
                    keepBrowserSignal('global_privacy_control');
                }

                m.deliverPageEvent(event, params);
                
                m.pageViewCounter++;
            }
        }
    }

    // Process pageviews after mtc.js loaded
    m.sendPageview();

    // Process pageviews after new are added
    document.addEventListener('eventAddedToMauticQueue', function(e) {
      if (m.ensureEventContext(e, 'send', 'pageview')) {
          m.sendPageview(e.detail);
      }
    });

    if (!m.trackingActivationDispatched) {
        m.trackingActivationDispatched = true;
        m.dispatchEvent('mautic:tracking-enabled');
    }
})(window.MauticJS, location, navigator, document);
JS;

        $event->appendJsForScope($js, BuildJsScope::TRACKING, 'Mautic Tracking Pixel');
    }

    #[AsEventListener(
        event: BuildJsEvent::class,
        priority: 256
    )]
    public function onBuildJsForTrackingEvent(BuildJsEvent $event): void
    {
        if (!$event->acceptsScope(BuildJsScope::TRACKING)) {
            return;
        }

        $js = <<<'JS_WRAP'
if (window.MauticJS && window.MauticJS.runtimeReady === true) {
JS_WRAP;

        $lead   = $this->trackingHelper->getLead();

        if ($id = $this->trackingHelper->displayInitCode('google_analytics')) {
            $gtagSettings = [];

            if ($this->trackingHelper->getAnonymizeIp()) {
                $gtagSettings['anonymize_ip'] = true;
            }

            if ($lead instanceof Lead && $lead->getId()) {
                $gtagSettings['user_id'] = $lead->getId();
            }

            if (count($gtagSettings) > 0) {
                $gtagSettings = ', '.json_encode($gtagSettings);
            } else {
                $gtagSettings = '';
            }

            $js .= <<<JS
a = document.createElement('script');
a.async = 1;
a.src = 'https://www.googletagmanager.com/gtag/js?id={$id}';
document.getElementsByTagName('head')[0].appendChild(a);

window.dataLayer = window.dataLayer || [];
window.gtag = function(){dataLayer.push(arguments);};
window.gtag('js', new Date());
window.gtag('config', '{$id}'{$gtagSettings});
JS;
        }

        if ($id = $this->trackingHelper->displayInitCode('facebook_pixel')) {
            $customMatch = [];
            if ($lead instanceof Lead && $lead->getId()) {
                $fieldsToMatch = [
                    'fn' => 'firstname',
                    'ln' => 'lastname',
                    'em' => 'email',
                    'ph' => 'phone',
                    'ct' => 'city',
                    'st' => 'state',
                    'zp' => 'zipcode',
                ];
                foreach ($fieldsToMatch as $key => $fieldToMatch) {
                    $par = 'get'.ucfirst($fieldToMatch);
                    if ($value = $lead->{$par}()) {
                        $customMatch[$key] = $value;
                    }
                }
            }
            $customMatch = json_encode($customMatch);

            $js .= <<<JS
!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?
n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;
n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;
t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,
document,'script','https://connect.facebook.net/en_US/fbevents.js');
fbq('init', '{$id}'); // Insert your pixel ID here.
fbq('track', 'PageView', {$customMatch});
JS;
        }
        $js .= <<<'JS_WRAP'
        MauticJS.mtcEventSet=false;
        document.addEventListener('mauticPageEventDelivered', function(e) {
            var detail   = e.detail;
            // A page view that wasn't tracked answers with no events, and must not use up the one delivery
            if (!MauticJS.mtcEventSet && detail.response && detail.response.success && detail.response.events) {
                MauticJS.setTrackedEvents(detail.response.events);
            }
      });
      
      
MauticJS.setTrackedEvents = function(events) {
        MauticJS.mtcEventSet=true;
       if (typeof fbq  !== 'undefined' && typeof events.facebook_pixel !== 'undefined') {
                 var e = events.facebook_pixel; 
                     for(var i = 0; i < e.length; i++) {
                         if(typeof e[i]['action']  !== 'undefined' && typeof e[i]['label']  !== 'undefined' )
                            fbq('trackCustom', e[i]['action'], {
                                eventLabel: e[i]['label']
                            });
                     }
                }
                
                if (typeof ga  !== 'undefined' && typeof events.google_analytics !== 'undefined') {
                    var e = events.google_analytics; 
                    for(var i = 0; i < e.length; i++) {
                         if(typeof e[i]['action']  !== 'undefined' && typeof e[i]['label']  !== 'undefined' ) {
                            ga('send', {
                                hitType: 'event',
                                eventCategory: e[i]['category'],
                                eventAction: e[i]['action'],
                                eventLabel: e[i]['label'],
                            });
                        }
                    }
                }        
                
                if (typeof events.focus_item !== 'undefined') {
                 var e = events.focus_item; 
                    for(var i = 0; i < e.length; i++) {
                         if(typeof e[i]['id']  !== 'undefined' && typeof e[i]['js']  !== 'undefined' ){
                             MauticJS.insertScript(e[i]['js']);
                     }
                   }
                }
};

}
JS_WRAP;
        $event->appendJsForScope($js, BuildJsScope::TRACKING, 'Mautic 3rd party tracking pixels');
    }
}
