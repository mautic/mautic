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

    // A withdrawal of tracking consent waits for the page events that are still on their way, whether they went out
    // as a request or as the tracking image, and for the lookup of the contact that follows the image.
    // The returned function says that one of them got its answer. Whoever sent it can give that function a cancel
    // of its own, which takes the request back so the browser drops an answer that comes later.
    m.pageEventsOnTheirWay = [];
    m.countPageEventInFlight = function() {
        var settled = false;

        m.pageEventsInFlight = (m.pageEventsInFlight || 0) + 1;

        var settle = function() {
            if (!settled) {
                settled = true;
                m.pageEventsInFlight--;
                m.pageEventsOnTheirWay.splice(m.pageEventsOnTheirWay.indexOf(settle), 1);
            }
        };
        m.pageEventsOnTheirWay.push(settle);

        return settle;
    };

    // Takes back what is still on its way. An answer that came after a withdrawal of tracking consent would set
    // Mautic's cookie again, and nothing would be left to forget it.
    m.cancelPageEventsInFlight = function() {
        m.pageEventsOnTheirWay.slice().forEach(function(settle) {
            try {
                if (typeof settle.cancel === 'function') {
                    settle.cancel();
                }
            } catch (e) {
                // It can't be taken back, so it only stops being waited for
            }

            settle();
        });
    };

    m.deliverPageEvent = function(event, params) {
        if (!m.trackingEnabled) {
            // Tracking consent was withdrawn on this page
            return;
        }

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

            if (!m.trackingEnabled) {
                // One of the callbacks above withdrew tracking consent
                return;
            }
        }

        var settle = m.countPageEventInFlight();

        var sent = m.makeCORSRequest('POST', m.pageTrackingCORSUrl, params,
        function(response) {
            settle();
            m.dispatchEvent('mauticPageEventDelivered', {'event': event, 'params': params, 'response': response});
        },
        function() {
            // CORS failed so load an image, unless tracking consent was withdrawn in the meantime.
            // The image is counted before this request is settled, so a withdrawal never slips in between the two.
            try {
                if (m.trackingEnabled) {
                    m.buildTrackingImage(event, params);
                }
            } finally {
                // Also when the image can't be built, or a withdrawal would wait for an answer that never comes
                settle();
                m.firstDeliveryMade = true;
            }
        });

        if (false === sent) {
            // No request went out, so no answer will come
            settle();
        } else if (sent && typeof sent.abort === 'function') {
            settle.cancel = function() {
                sent.abort();
            };
        }
    }
    
    m.buildTrackingImage = function(pageview, params) {
        delete m.trackingPixel;
        m.trackingPixel = new Image();

        var settle   = m.countPageEventInFlight();
        var handlers = (typeof pageview[3] === 'object' && pageview[3]) || {};
        var listen   = function(name, delivered) {
            m.trackingPixel[name] = function(e) {
                settle();

                if (delivered) {
                    m.dispatchEvent('mauticPageEventDelivered', {'event': pageview, 'params': params, 'image': true});
                }

                // The handler the page passed for this event still runs
                if (typeof handlers[name] === 'function') {
                    handlers[name].call(this, e);
                }
            };
        };

        listen('onabort', false);
        listen('onerror', false);
        listen('onload', true);

        var pixel = m.trackingPixel;
        settle.cancel = function() {
            // An empty address stops the image from loading, and nobody is told about an image that was taken back
            pixel.onabort = pixel.onerror = pixel.onload = null;
            pixel.src     = '';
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
                var browserSignals = m.getBrowserPrivacySignals();
                for (var signalIndex = 0; signalIndex < browserSignals.length; signalIndex++) {
                    keepBrowserSignal(browserSignals[signalIndex]);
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

    /**
     * Part of the tracking script, so the essential script keeps knowing nothing about identifiers.
     */
    #[AsEventListener(event: BuildJsEvent::class)]
    public function onBuildJsForConsentWithdrawal(BuildJsEvent $event): void
    {
        if (!$event->acceptsScope(BuildJsScope::TRACKING)) {
            return;
        }

        $withdrawUrl = $this->router->generate('mautic_page_tracker_withdraw', [], UrlGeneratorInterface::ABSOLUTE_URL);
        $scheme      = parse_url($withdrawUrl, PHP_URL_SCHEME);
        $withdrawUrl = str_replace(['http://', 'https://'], '', $withdrawUrl);

        $js = <<<JS
(function(m, l, d) {
    if (!m || m.runtimeReady !== true) {
        return;
    }

    m.trackingConsentWithdrawalUrl = (l.protocol == 'https:' ? 'https:' : '{$scheme}:') + '//{$withdrawUrl}';

    /**
     * Forgets this browser: stops tracking on the page, asks Mautic to expire its own cookies and stop recognising the device,
     * and removes the identifiers the tracking script stored on this site.
     * The optional callback receives true once Mautic confirmed it. After false its second argument says whether the
     * withdrawal was at least sent: across domains Mautic's default CORS settings let no answer through, so it goes
     * out as a beacon that Mautic acts on but can't confirm. Only when nothing could be sent does the device ID stay
     * on the site, so the call can be repeated with it.
     */
    m.withdrawTrackingConsent = function(callback) {
        var cookie    = d.cookie.match(/(?:^|; )mautic_device_id=([^;]*)/);
        var deviceIds = cookie ? [cookie[1]] : [];

        m.trackingEnabled = false;

        try {
            // The cookie and the copy in localStorage can differ, so both are sent
            var stored = localStorage.getItem('mautic_device_id');
            if (stored && deviceIds.indexOf(stored) === -1) {
                deviceIds.push(stored);
            }
        } catch (e) {
            // localStorage isn't available, so there is nothing stored in it
        }

        var forget = function(names) {
            names.forEach(function(name) {
                try {
                    localStorage.removeItem(name);
                } catch (e) {
                    // Nothing is stored there
                }

                d.cookie = name + '=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT; secure';
            });
        };

        // The contact ID isn't sent with the withdrawal, so keeping it would help nobody
        forget(['mtc_id']);

        var data     = deviceIds.length ? {'mautic_device_id': deviceIds.join(',')} : {};
        var answered = false;
        var done     = function(success, sent) {
            answered = true;
            window.removeEventListener('pagehide', leave);

            if (typeof callback === 'function') {
                callback(success, true === sent);
            }
        };

        // A plain POST that needs no CORS answer. Mautic's cookies go with it, so the device is forgotten all the same.
        var sendBeacon = function() {
            try {
                return typeof navigator.sendBeacon === 'function'
                    && typeof URLSearchParams === 'function'
                    && navigator.sendBeacon(m.trackingConsentWithdrawalUrl, new URLSearchParams(data));
            } catch (e) {
                return false;
            }
        };

        // The browser delivers a beacon after the page is gone, so the device is forgotten on Mautic's side and
        // its ID has no reason to stay on the site
        var sendBeaconAndForget = function() {
            var sent = sendBeacon();

            if (sent) {
                forget(['mautic_device_id']);
            }

            return sent;
        };

        // Whoever leaves the page before Mautic answered, or while the withdrawal still waits, is not left tracked
        var leave = function() {
            if (!answered) {
                answered = true;
                sendBeaconAndForget();
            }
        };
        window.addEventListener('pagehide', leave);

        // The answer to a page event or a contact lookup that is still on its way sets Mautic's cookie again. So the withdrawal goes out after it,
        // and Mautic forgets the device of that cookie as well. It doesn't wait forever for an answer that never comes:
        // after ten seconds what is still on its way is taken back, so its answer can't set the cookie afterwards.
        // The wait is measured by the clock, since a browser slows the timers of a tab in the background down.
        var started = Date.now();
        var send    = function() {
            if (m.pageEventsInFlight > 0 && Date.now() - started < 10000) {
                setTimeout(send, 5);

                return;
            }

            m.cancelPageEventsInFlight();
            sendWithdrawal();
        };

        var sendWithdrawal = function() {
            if (answered) {
                // The page was left in the meantime, and the withdrawal went out as a beacon
                return;
            }

            // A tracking request that failed earlier must not keep this one from being sent
            m.CORSRequestsAllowed = true;

            var sent = m.makeCORSRequest('POST', m.trackingConsentWithdrawalUrl, data,
                function(response) {
                    if (!response || 1 !== response.success) {
                        done(false);

                        return;
                    }

                    forget(['mautic_device_id']);
                    done(true);
                },
                function() {
                    if (answered) {
                        return;
                    }

                    done(false, sendBeaconAndForget());
                }
            );

            if (false === sent && !answered) {
                // The browser can't make the request at all, so no answer will come
                done(false, sendBeaconAndForget());
            }
        };

        send();
    };
})(window.MauticJS, location, document);
JS;

        $event->appendJsForScope($js, BuildJsScope::TRACKING, 'Mautic Tracking Consent Withdrawal');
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
            if (MauticJS.trackingEnabled && !MauticJS.mtcEventSet && detail.response && detail.response.success && detail.response.events) {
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
