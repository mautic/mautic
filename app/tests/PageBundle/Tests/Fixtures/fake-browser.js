'use strict';

/**
 * A minimal browser to run the Mautic tracking script in: it records the requests the script makes, lets a test
 * answer them when it wants to, and keeps the cookies and the local storage of the site.
 */
const fs = require('fs');
const vm = require('vm');

module.exports = function createBrowser(scriptPath) {
    const requests = [];
    const images   = [];
    const storage  = new Map();
    const cookies  = new Map();
    const beacons  = [];
    // The images themselves, for a test that decides when one of them has loaded
    const pixels   = [];
    const windowListeners = {};

    const element = () => ({
        style: {},
        setAttribute() {},
        appendChild() {},
        insertBefore() {},
        addEventListener() {},
        getElementsByTagName: () => [],
        parentNode: {insertBefore() {}},
    });

    class FakeRequest {
        constructor() {
            this.readyState   = FakeRequest.UNSENT;
            this.status       = 0;
            this.responseText = '';
        }

        open(method, url) {
            this.method = method;
            this.url    = url;
        }

        setRequestHeader() {}

        send(body) {
            this.body = body;
            requests.push(this);
        }

        /**
         * Answers the request, as the server would at some later moment.
         */
        respond(status, responseText) {
            this.readyState   = FakeRequest.DONE;
            this.status       = status;
            this.responseText = responseText;
            this.onreadystatechange();
        }

        /**
         * Takes the request back. The browser reports it as done without a status, and drops an answer that comes later.
         */
        abort() {
            this.aborted = true;
            this.respond(0, '');
        }
    }
    FakeRequest.DONE   = 4;
    FakeRequest.UNSENT = 0;
    FakeRequest.prototype.withCredentials = false;

    class FakeImage {
        set src(url) {
            this.url = url;

            if ('' === url) {
                // An empty address stops the image from loading
                this.cancelled = true;

                return;
            }

            images.push(url);
            pixels.push(this);
        }
    }

    const listeners = {};

    // The clock of the page, which a test can move ahead without waiting
    let timePassed = 0;
    class FakeDate extends Date {
        static now() {
            return Date.now() + timePassed;
        }
    }

    class FakeEvent {
        constructor(type, options) {
            this.type   = type;
            this.detail = options ? options.detail : undefined;
        }

        initCustomEvent(type, bubbles, cancelable, detail) {
            this.type   = type;
            this.detail = detail;
        }
    }

    const document = {
        readyState: 'complete',
        title: 'Page',
        referrer: '',
        characterSet: 'UTF-8',
        body: element(),
        documentElement: element(),
        createElement: element,
        createEvent: () => new FakeEvent(),
        addEventListener(type, listener) {
            (listeners[type] = listeners[type] || []).push(listener);
        },
        dispatchEvent(event) {
            (listeners[event.type] || []).forEach((listener) => listener(event));
        },
        getElementsByTagName: (tagName) => ('head' === tagName ? [element()] : []),
        getElementsByClassName: () => [],
        querySelector: () => null,
        querySelectorAll: () => [],
        getElementById: () => null,
    };

    // Like a browser: writing sets or expires one cookie, reading returns the ones that are left
    Object.defineProperty(document, 'cookie', {
        get: () => Array.from(cookies, ([name, value]) => name + '=' + value).join('; '),
        set(cookie) {
            const [pair, ...attributes] = String(cookie).split(';');
            const name                  = pair.slice(0, pair.indexOf('=')).trim();
            const value                 = pair.slice(pair.indexOf('=') + 1).trim();
            const expires               = attributes.map((attribute) => attribute.trim()).find((attribute) => attribute.toLowerCase().startsWith('expires='));

            if ('' === value || (expires && new Date(expires.slice(8)) < new Date())) {
                cookies.delete(name);
            } else {
                cookies.set(name, value);
            }
        },
    });

    const window = {
        document,
        location: {protocol: 'https:', href: 'https://site.example/page', hostname: 'site.example', search: '', pathname: '/page'},
        navigator: {
            appVersion: '',
            userAgent: 'node',
            language: 'en',
            platform: '',
            cookieEnabled: true,
            sendBeacon(url, data) {
                beacons.push({url, data: String(data)});

                return true;
            },
        },
        URLSearchParams,
        screen: {width: 1, height: 1, colorDepth: 24},
        localStorage: {
            getItem: (key) => (storage.has(key) ? storage.get(key) : null),
            setItem: (key, value) => storage.set(key, String(value)),
            removeItem: (key) => storage.delete(key),
        },
        XMLHttpRequest: FakeRequest,
        Image: FakeImage,
        Date: FakeDate,
        CustomEvent: FakeEvent,
        addEventListener(type, listener) {
            (windowListeners[type] = windowListeners[type] || []).push(listener);
        },
        removeEventListener(type, listener) {
            windowListeners[type] = (windowListeners[type] || []).filter((registered) => registered !== listener);
        },
        dispatchEvent() {},
        setTimeout,
        clearTimeout,
        setInterval,
        clearInterval,
        console,
        innerWidth: 1,
        innerHeight: 1,
        MauticTrackingObject: 'mt',
    };
    window.window = window;
    window.self   = window;
    window.top    = window;
    window.mt     = function () {
        (window.mt.q = window.mt.q || []).push(arguments);
    };

    vm.runInContext(fs.readFileSync(scriptPath, 'utf8'), vm.createContext(window));

    /**
     * The visitor closes the tab or goes to another page.
     */
    const leavePage = () => (windowListeners.pagehide || []).slice().forEach((listener) => listener({type: 'pagehide'}));

    const passTime = (milliseconds) => {
        timePassed += milliseconds;
    };

    return {window, document, mautic: window.MauticJS, requests, images, pixels, storage, cookies, beacons, leavePage, passTime};
};
