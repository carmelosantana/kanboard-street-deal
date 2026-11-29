import assert from 'node:assert/strict';
import test from 'node:test';
import {intentFor, logNodes, marketRows, phoneOrder} from '../../Assets/js/view.mjs';

// Kills enabling a trade from cash, stock, or an intent for a different good.
test('market buttons only enable the matching projected legal intents', () => {
    const legal = {t: 'sell', g: 'weed', max: 2};
    const [weed, acid, ludes] = marketRows({
        prices: {weed: 50, acid: 1000}, hold: {weed: 2, ludes: 1},
        cash: 5000, capacity: 20, used: 3, legal: [legal, {t: 'buy', g: 'acid', max: 5}],
    });
    assert.deepEqual([weed.good, acid.good, ludes.good], ['weed', 'acid', 'ludes']);
    assert.deepEqual([weed.buy.disabled, weed.sell.disabled, acid.buy.disabled, acid.sell.disabled, ludes.sell.disabled],
        [true, false, false, true, true]);
    assert.equal(weed.sell.intent, legal);
    const [blocked] = marketRows({prices: {weed: 50}, hold: {weed: 2}, legal: [{t: 'answer', v: 'run'}]});
    assert.equal(blocked.buy.disabled, true);
    assert.equal(blocked.sell.disabled, true);
});

// C11. Kills using innerHTML instead of a text node for untrusted ledger text.
test('ledger entries create literal text nodes', () => {
    const payload = '<img src=x onerror=alert(1)>';
    const document = {createTextNode: text => ({nodeType: 3, textContent: text})};
    assert.deepEqual(logNodes([{text: payload, kind: 'ev', day: 2}], document),
        [{nodeType: 3, textContent: payload}]);
});

// D4. Kills putting the chart ahead of the market on phones.
test('single-column phone order starts with the view and market', () => {
    assert.deepEqual(phoneOrder(), ['view', 'market', 'chart', 'hold', 'shark', 'bank', 'log']);
});

// Kills using a fixed guess for max or leaking the projection-only max into an intent.
test('intent amounts use the projected maximum', () => {
    const button = {disabled: false, intent: {t: 'buy', g: 'acid', max: 7}};
    assert.deepEqual(intentFor(button, 'max'), {t: 'buy', g: 'acid', n: 7});
    assert.deepEqual(intentFor(button, '1'), {t: 'buy', g: 'acid', n: 1});
    assert.deepEqual(intentFor(button, '10'), {t: 'buy', g: 'acid', n: 7});
    assert.deepEqual(intentFor({intent: {t: 'go', p: 'queens'}}, 'max'), {t: 'go', p: 'queens'});
    assert.equal(intentFor({disabled: true, intent: null}, 'max'), null);
});
