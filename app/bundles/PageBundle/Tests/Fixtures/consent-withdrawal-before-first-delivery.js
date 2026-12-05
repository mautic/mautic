'use strict';

/**
 * Runs the Mautic tracking script in a minimal browser and withdraws tracking consent from a callback
 * that runs before the first event is delivered. No page event may be sent after that.
 *
 * Usage: node consent-withdrawal-before-first-delivery.js <path to the tracking script>
 */
const assert = require('assert');
const fs     = require('fs');
const vm     = require('vm');

const requests = [];
const images   = [];
const storage  = new Map();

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
    open(method, url) {
        this.request = {method, url};
    }

    setRequestHeader() {}

    send() {
        requests.push(this.request);
    }
}
FakeRequest.DONE   = 4;
FakeRequest.UNSENT = 0;
FakeRequest.prototype.withCredentials = false;

class FakeImage {
    set src(url) {
        images.push(url);
    }
}

const listeners = {};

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
    cookie: '',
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

const window = {
    document,
    location: {protocol: 'https:', href: 'https://site.example/page', hostname: 'site.example', search: '', pathname: '/page'},
    navigator: {appVersion: '', userAgent: 'node', language: 'en', platform: '', cookieEnabled: true},
    screen: {width: 1, height: 1, colorDepth: 24},
    localStorage: {
        getItem: (key) => (storage.has(key) ? storage.get(key) : null),
        setItem: (key, value) => storage.set(key, String(value)),
        removeItem: (key) => storage.delete(key),
    },
    XMLHttpRequest: FakeRequest,
    Image: FakeImage,
    CustomEvent: FakeEvent,
    addEventListener() {},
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

vm.runInContext(fs.readFileSync(process.argv[2], 'utf8'), vm.createContext(window));

const mautic = window.MauticJS;
assert.strictEqual(typeof mautic.withdrawTrackingConsent, 'function', 'the tracking script offers the withdrawal');

mautic.beforeFirstEventDelivery(() => mautic.withdrawTrackingConsent());
window.mt('send', 'pageview');

setTimeout(() => {
    const urls = requests.map((request) => request.url);

    assert.ok(urls.some((url) => url.includes('/mtc/withdraw')), 'the withdrawal is sent');
    assert.deepStrictEqual(urls.filter((url) => url.includes('/mtc/event')), [], 'no page event is sent after the withdrawal');
    assert.deepStrictEqual(images.filter((url) => url.includes('mtracking.gif')), [], 'no tracking pixel is loaded after the withdrawal');

    // The tracking script keeps timers running
    process.exit(0);
}, 100);
