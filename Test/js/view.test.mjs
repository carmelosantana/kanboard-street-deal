import assert from 'node:assert/strict';
import test from 'node:test';
import {deskProjection, endScreen, intentFor, logNodes, marketRows, phoneOrder, scoreUrl, seasonOptions} from '../../Assets/js/view.mjs';
import * as view from '../../Assets/js/view.mjs';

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

// D6. Kills sending the display-only price back to the engine as an intent property.
test('an arm intent drops the projected price', () => {
    assert.deepEqual(intentFor({intent: {t: 'arm', cost: 700}}, 'max'), {t: 'arm'});
});

// Kills putting the minus sign between the currency symbol and the digits.
test('money formats the sign before the currency symbol', () => {
    assert.deepEqual([-4240, 0, 1234].map(amount => view.money(amount, '$')), ['−$4,240', '$0', '$1,234']);
});

// D12. Kills dropping the final event or selecting the first five entries.
test('the result retains the last five ledger entries in order', () => {
    const log = Array.from({length: 7}, (_, index) => ({text: `Entry ${index}`, day: 29, kind: 'market'}));
    log[6] = {text: 'You were mugged.', day: 30, kind: 'mug'};
    for (const status of ['finished', 'dead']) {
        assert.deepEqual(endScreen({status, log}, [], null).ledger, log.slice(-5));
    }
});

// D12, D15, D16. Kills hiding the personal best, dropping admin marks, or showing more than ten rows.
test('the result shows the score, personal best, and a choice of leaderboard', () => {
    const rows = Array.from({length: 11}, (_, i) => ({name: `Player ${i}`, score: 2500 - i, is_admin: i === 0 ? 1 : 0}));
    const result = endScreen({status: 'finished', netWorth: 1800, rank: 8, log: []}, rows,
        {name: 'Player', score: 2400, day: 30, finished_at: 1, is_admin: 0});
    assert.equal(result.score, 1800);
    assert.equal(result.best, 2400);
    assert.equal(result.outcome, 'Rank 8');
    assert.deepEqual(result.lists, {humans: 'Humans', bots: 'Bots'});
    assert.equal(result.rows.length, 10);
    assert.deepEqual(result.rows.slice(0, 2), [
        {name: 'Player 0', score: 2500, mark: 'admin'},
        {name: 'Player 1', score: 2499, mark: ''},
    ]);
});

// D12. Kills rendering the dead run with a rank even if one is present.
test('a dead run is never ranked', () => {
    assert.equal(endScreen({status: 'dead', netWorth: 200, rank: 1, log: []}, [], null).outcome, 'Dead — not ranked');
});

// D14. Kills reversing the server's season order or omitting the current season for an empty board.
test('the season picker lists seasons newest first', () => {
    assert.deepEqual(seasonOptions(['city-10', 'city-2', 'city-1'], 'city-10'), [
        {value: '', label: 'city-10 (current)'}, {value: 'city-2', label: 'city-2'}, {value: 'city-1', label: 'city-1'},
    ]);
    assert.deepEqual(seasonOptions(['city-2'], 'city-3'), [
        {value: '', label: 'city-3 (current)'}, {value: 'city-2', label: 'city-2'},
    ]);
    assert.deepEqual(seasonOptions(), [{value: '', label: 'Current season'}]);
});

// D14, D15. Kills sending the wrong difficulty, season, or list on either Kanboard URL style.
test('the score request targets the selected difficulty, season, and list', () => {
    assert.equal(scoreUrl('https://example.test/board/street-deal', 'fair', 'humans').href,
        'https://example.test/board/street-deal/scores?difficulty=fair&list=humans');
    assert.equal(scoreUrl('https://example.test/board/?controller=StreetDealDeskController&action=index&plugin=StreetDeal',
        'classic', 'bots', 'city-2').href,
    'https://example.test/board/?controller=StreetDealScoreController&action=board&plugin=StreetDeal&difficulty=classic&list=bots&season=city-2');
});

function mockDesk(t, handlers) {
    const elements = new Map();
    const element = () => ({
        children: [], dataset: {}, style: {}, classList: {add() {}, toggle() {}},
        addEventListener(type, listener) { this[type] = listener; },
        setAttribute() {}, removeAttribute() {}, querySelectorAll() { return []; },
        append(...children) { this.children.push(...children); if (this === desktop) children.forEach(child => elements.set('#' + child.id, child)); },
        replaceChildren(...children) { this.children = children; },
    });
    const desktop = element();
    elements.set('#sd-desktop', desktop);
    const root = Object.assign(element(), {
        dataset: {
            moduleUrl: new URL('../../Assets/js/view.mjs', import.meta.url).href,
            city: JSON.stringify({goods: [], places: [], currency: '$', days: 30}),
            csrfToken: 'token', stateUrl: '/street-deal/run/state', createUrl: '/street-deal/run/new',
        },
        querySelector(selector) {
            if (!elements.has(selector)) elements.set(selector, element());
            return elements.get(selector);
        },
    });
    const globals = {
        document: {...element(), createElement: element, createTextNode: textContent => ({textContent}), querySelector: () => root},
        location: {href: 'https://example.test/street-deal'},
        matchMedia: element,
        ...handlers,
    };
    for (const [key, value] of Object.entries(globals)) {
        const original = Object.getOwnPropertyDescriptor(globalThis, key);
        Object.defineProperty(globalThis, key, {value, configurable: true});
        t.after(() => original ? Object.defineProperty(globalThis, key, original) : delete globalThis[key]);
    }
    return elements;
}

// D11. Kills skipping the forfeit confirmation or posting before the player accepts it.
test('File → New run · Classic/Fair confirms forfeiture before posting', async t => {
    const events = [];
    let accept = false;
    const elements = mockDesk(t, {
        confirm: text => { events.push(['confirm', text]); return accept; },
        fetch: async (url, options) => {
            if (options.method !== 'POST') return {ok: true, json: async () => ({run: null})};
            events.push(['POST', url, Object.fromEntries(options.body)]);
            return {ok: false, json: async () => ({error: {message: 'Stop after capturing the POST'}})};
        },
    });

    await import('../../Assets/js/streetdeal.js');
    await new Promise(resolve => setImmediate(resolve));
    // Kills interpreting the successful null response as a finished run with missing fields.
    assert.equal(elements.get('#sd-lobby').children[0]?.textContent, 'Classic · No open run');
    assert.equal(elements.get('#sd-message').textContent, '');
    for (const label of ['Classic', 'Fair']) {
        const action = elements.get('#sd-file-menu').children.find(child => child.textContent === `New run · ${label}`);
        assert.ok(action, `Missing File action for ${label}`);
        accept = false;
        await action.click();
        assert.deepEqual(events.map(([type]) => type), ['confirm']);
        assert.match(events[0][1], new RegExp(`open ${label} run will be forfeited`, 'i'));
        accept = true;
        await action.click();
        assert.deepEqual(events.map(([type]) => type), ['confirm', 'confirm', 'POST']);
        assert.deepEqual(events[2], ['POST', '/street-deal/run/new', {csrf_token: 'token', difficulty: label.toLowerCase()}]);
        events.length = 0;
    }
});

// D14, D15, C1. Kills ignoring server seasons or rendering the public leader as the personal best.
test('the Desk refreshes the personal best and top ten for the selected season and list', async t => {
    const requests = [];
    const elements = mockDesk(t, {
        fetch: async url => {
            if (url.pathname.endsWith('/run/state')) {
                return {ok: true, json: async () => ({
                    run: 'active-run', status: 'finished', day: 30, cash: 500, netWorth: -4240,
                    log: [{text: 'You were mugged.', day: 30, kind: 'mug'}],
                })};
            }
            const filters = Object.fromEntries(url.searchParams);
            requests.push(filters);
            const best = filters.list === 'bots' ? null : {score: filters.season ? 0 : 1234};
            return {ok: true, json: async () => ({
                rows: [{name: 'Leaderboard leader', score: 9000, is_admin: 1}],
                best, seasons: ['city-10', 'city-2', 'city-1'], current_season: 'city-10',
            })};
        },
    });

    await import('../../Assets/js/streetdeal.js?test=scores');
    await new Promise(resolve => setImmediate(resolve));
    const [, score, best, ledgerHeading, ledger, , filters, board] = elements.get('#sd-lobby').children;
    assert.equal(score.textContent, 'Score · −$4,240');
    assert.equal(ledgerHeading.textContent, 'Recent ledger');
    assert.equal(ledger.children[0].children[0].textContent, 'You were mugged.');
    const [seasonLabel, , bots] = filters.children;
    const [season] = seasonLabel.children;
    assert.deepEqual(season.children.map(({value, textContent}) => [value, textContent]), [
        ['', 'city-10 (current)'], ['city-2', 'city-2'], ['city-1', 'city-1'],
    ]);
    assert.equal(best.textContent, 'Personal best · $1,234');
    assert.equal(board.children[0].children[0].children[0].textContent, 'Leaderboard leader');
    assert.equal(board.children[0].children[0].children[1].textContent, 'admin');

    season.value = 'city-2';
    await season.change();
    assert.equal(best.textContent, 'Personal best · $0');
    await bots.click();
    assert.equal(best.textContent, 'Personal best · No score yet');
    assert.equal(season.value, 'city-2');
    assert.deepEqual(requests, [
        {difficulty: 'classic', list: 'humans'},
        {difficulty: 'classic', list: 'humans', season: 'city-2'},
        {difficulty: 'classic', list: 'bots', season: 'city-2'},
    ]);
});

// D12. Kills dropping the last closed run after a refresh, or drawing it over an open run.
test('the Desk shows the latest closed run when there is no open run', () => {
    const last = {run: 'a'.repeat(32), status: 'finished', netWorth: 900, log: []};
    assert.equal(deskProjection({run: null, last}), last);
    assert.equal(deskProjection({run: null, last: null}), null);
    assert.equal(deskProjection({run: null}), null);
    const open = {run: 'b'.repeat(32), status: 'open'};
    assert.equal(deskProjection(open), open);
});
