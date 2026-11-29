import {paint, windows} from './retro-kit.js';

const root = document.querySelector('#street-deal');
const deskUrl = new URL(root.dataset.moduleUrl, location.href);
const viewUrl = new URL(deskUrl);
viewUrl.searchParams.set('asset', 'view');
const {deskProjection, endScreen, intentFor, logNodes, marketRows, money: formatMoney, phoneOrder, scoreUrl, seasonOptions} = await import(viewUrl.href);

const byId = id => root.querySelector('#sd-' + id);
const city = JSON.parse(root.dataset.city);
const goods = new Map(city.goods.map(good => [good.id, good]));
const places = new Map(city.places.map(place => [place.id, place]));
const difficulties = {classic: 'Classic', fair: 'Fair'};
const titles = {view: 'View', market: 'Market', chart: 'Chart', hold: 'Cargo hold', shark: 'Loan shark', bank: 'Bank', log: 'Ledger'};
const coordinates = {les: [116, 104], bronx: [150, 18], harlem: [83, 47], times: [48, 77], coney: [64, 137], queens: [193, 78]};
const desktop = byId('desktop');
const lobby = byId('lobby');
const day = byId('day');
const message = byId('message');
const event = byId('event');
const phone = matchMedia('(max-width: 760px)');
const systemDark = matchMedia('(prefers-color-scheme: dark)');
const money = number => formatMoney(number, city.currency);
const formatDay = projection => 'Day ' + projection.day + '/' + city.days;
let difficulty = 'classic';
let quantity = 'max';
let projection = null;
let busy = false;

function node(tag, text = '', css = '') {
    const element = document.createElement(tag);
    element.textContent = text;
    if (css) element.className = css;
    return element;
}

function button(label, action, css = 'b') {
    const control = node('button', label, css);
    control.type = 'button';
    control.disabled = !action;
    if (typeof action === 'function') control.addEventListener('click', action);
    return control;
}

function moveButton(label, choice, qty = 'max', css = 'b') {
    const intent = intentFor(choice, qty);
    return button(label, intent ? () => act(intent) : null, css);
}

function choice(t, other = {}) {
    return {
        intent: projection.legal.find(move => move.t === t
            && Object.entries(other).every(([key, value]) => move[key] === value)),
    };
}

function menu(id, items) {
    const panel = byId(id + '-menu');
    panel.replaceChildren(...items);
}

function deskInit() {
    for (const key of phoneOrder()) {
        const title = titles[key];
        const win = node('section', '', 'win');
        win.id = 'sd-w-' + key;
        win.setAttribute('aria-label', title);
        const bar = node('div', '', 'tbar');
        const close = button('', true, 'box close');
        close.setAttribute('aria-label', 'Close ' + title);
        bar.append(close, node('span', title, 't'));
        const grow = node('div', '', 'grow');
        grow.setAttribute('aria-hidden', 'true');
        win.append(bar, node('div', '', 'body'), grow);
        desktop.append(win);
    }
    const wm = windows(desktop, () => !phone.matches);
    wm.activate(byId('w-market'));
    menu('file', Object.entries(difficulties).flatMap(([id, label]) => [
        button('Resume · ' + label, () => selectDifficulty(id)),
        button('New run · ' + label, () => createRun(id, true)),
    ]));
    menu('window', phoneOrder().map(key => button(titles[key], () => {
        wm.show('sd-w-' + key);
        if (phone.matches) byId('w-' + key).scrollIntoView({block: 'start'});
    })));

    const menus = [...root.querySelectorAll('.menubar details')];
    for (const detail of menus) {
        detail.addEventListener('toggle', () => {
            if (!detail.open) return;
            for (const other of menus) if (other !== detail) other.open = false;
        });
        detail.addEventListener('click', e => {
            if (e.target.closest('button:enabled')) detail.open = false;
        });
        detail.addEventListener('keydown', e => {
            if (e.key !== 'Escape' || !detail.open) return;
            detail.open = false;
            detail.querySelector('summary').focus();
        });
    }
    document.addEventListener('pointerdown', e => {
        for (const detail of menus) if (!detail.contains(e.target)) detail.open = false;
    });
}

function body(key) {
    return byId('w-' + key).querySelector('.body');
}

function details(entries) {
    const list = node('dl', '', 'kv');
    for (const [key, value] of entries) list.append(node('dt', key), node('dd', value));
    return list;
}

function meter(value, min, max, label) {
    const control = node('meter', '', 'sd-meter');
    control.min = min;
    control.max = max;
    control.value = value;
    control.setAttribute('aria-label', label);
    return control;
}

function quantityButton(value, menuItem = false) {
    const label = value === 'max' ? 'Max' : value;
    const control = button(menuItem ? 'Quantity ' + label : label, () => {
        quantity = value;
        renderMarket();
        renderTradeMenu();
        if (!menuItem) body('market').querySelector('.qty button.on')?.focus();
    }, quantity === value ? 'b on' : 'b');
    control.setAttribute('aria-pressed', String(quantity === value));
    return control;
}

function renderTradeMenu() {
    menu('trade', projection ? ['1', '10', 'max'].map(value => quantityButton(value, true)) : []);
}

function renderMarket() {
    const table = node('table', '', 'mkt');
    const headings = table.createTHead().insertRow();
    for (const label of ['Good', 'Price', 'Range', 'Held', 'Trade']) {
        const heading = node('th', label, label === 'Range' ? 'rng' : '');
        heading.scope = 'col';
        headings.append(heading);
    }
    const rows = table.createTBody();
    for (const {good, price, held, buy, sell} of marketRows(projection, [...goods.keys()])) {
        const {label, min, max} = goods.get(good);
        const row = rows.insertRow();
        const name = row.insertCell();
        name.textContent = label;
        const priceCell = row.insertCell();
        priceCell.textContent = price === undefined ? '—' : money(price);
        priceCell.className = 'num';
        const range = row.insertCell();
        range.className = 'rng';
        if (price !== undefined) {
            range.append(meter(price, min, max, label + ' price range'));
            const mobile = node('div', '', 'mrng');
            mobile.append(meter(price, min, max, label + ' price range'));
            name.append(mobile);
        }
        row.insertCell().textContent = held || '—';
        const actions = row.insertCell();
        actions.className = 'sd-trades';
        for (const [text, move] of [['Buy', buy], ['Sell', sell]]) {
            const control = moveButton(text, move, quantity);
            control.setAttribute('aria-label', text + ' ' + label);
            actions.append(control);
        }
    }
    const quantities = node('div', '', 'qty');
    quantities.setAttribute('role', 'group');
    quantities.setAttribute('aria-label', 'Trade quantity');
    quantities.append(...['1', '10', 'max'].map(value => quantityButton(value)));
    body('market').replaceChildren(table, quantities);
}

function renderChart() {
    const map = node('div', '', 'sd-chart');
    const routes = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    routes.setAttribute('aria-hidden', 'true');
    routes.setAttribute('viewBox', '0 0 240 156');
    routes.setAttribute('preserveAspectRatio', 'none');
    const [x, y] = coordinates[projection.place];
    const destinations = [];
    for (const {id, label} of places.values()) {
        const here = id === projection.place;
        const [left, top] = coordinates[id];
        if (!here) {
            const line = document.createElementNS(routes.namespaceURI, 'line');
            for (const [key, value] of Object.entries({x1: x, y1: y, x2: left, y2: top})) line.setAttribute(key, value);
            routes.append(line);
        }
        const destination = choice('go', {p: id});
        const target = here ? node('span', label, 'sd-current-place') : moveButton(label, destination);
        target.style.left = (left / 2.4) + '%';
        target.style.top = (top / 1.56) + '%';
        if (here) target.setAttribute('aria-current', 'location');
        map.append(target);
        destinations.push(moveButton(label + (here ? ' (here)' : ''), destination));
    }
    map.prepend(routes);
    body('chart').replaceChildren(map);
    menu('travel', destinations);
}

function renderHold() {
    const hold = body('hold');
    hold.replaceChildren(details([['Space', projection.used + '/' + projection.capacity]]),
        meter(projection.used, 0, projection.capacity, 'Cargo space used'));
    const cargo = Object.entries(projection.hold);
    if (cargo.length) {
        const table = node('table');
        const rows = table.createTBody();
        for (const [id, amount] of cargo) {
            const row = rows.insertRow();
            for (const value of [goods.get(id).label, amount, 'Paid ' + money(projection.paid[id])]) {
                row.insertCell().textContent = value;
            }
        }
        hold.append(table);
    } else {
        hold.append(node('p', 'Hold is empty.', 'closed'));
    }
    hold.append(details([['Health', projection.health], ['Pistols', projection.guns]]));
}

function renderOffice(key, entries, actions) {
    const content = body(key);
    content.replaceChildren(details(entries));
    if (projection.place !== city.home) {
        content.append(node('p', 'Available in ' + places.get(city.home).label + '.', 'closed'));
        return;
    }
    const row = node('div', '', 'sd-actions');
    for (const [label, type, qty] of actions) {
        const action = choice(type);
        const cost = action.intent?.cost;
        row.append(moveButton(cost === undefined ? label : label + ' ' + money(cost), action, qty));
    }
    content.append(row);
}

async function drawScene(canvas, id) {
    const styles = getComputedStyle(root);
    const foreground = styles.getPropertyValue('--foreground').trim();
    const paper = styles.getPropertyValue('--card').trim();
    const dark = root.dataset.theme === 'dark' || (root.dataset.theme !== 'light' && systemDark.matches);
    const url = new URL('../art/city/' + id + '.png', import.meta.url);
    try {
        await paint(canvas, url.href, 240, 136, 2, {
            ink: dark ? paper : foreground, paper: dark ? foreground : paper, lo: 0.02, hi: dark ? 0.92 : 0.6,
        });
        canvas.hidden = false;
    } catch {
        canvas.hidden = true;
    }
}

function renderView() {
    const place = places.get(projection.place);
    const view = body('view');
    if (view.dataset.place === place.id) return;
    view.dataset.place = place.id;
    byId('w-view').querySelector('.t').textContent = place.label;
    const canvas = node('canvas', '', 'px');
    canvas.hidden = true;
    canvas.setAttribute('role', 'img');
    canvas.setAttribute('aria-label', 'Dithered view of ' + place.label);
    view.replaceChildren(canvas, node('p', place.note));
    void drawScene(canvas, place.id);
}

function renderEvent() {
    const pending = projection?.pending;
    if (!pending) {
        if (event.open) event.close();
        return;
    }
    const patrol = pending.type === 'patrol';
    byId('event-title').textContent = {patrol: 'Police patrol', coat: 'Bigger coat', pistol: 'Pistol offer'}[pending.type];
    byId('event-message').replaceChildren(...logNodes(projection.log.slice(-1)));
    const labels = {run: 'Run', fight: 'Fight', pay: 'Pay ' + money(pending.fee ?? 0),
        no: 'No thanks', yes: 'Buy for ' + money(pending.cost ?? 0)};
    event.querySelector('.acts').replaceChildren(...projection.legal
        .filter(move => move.t === 'answer')
        .map(intent => moveButton(labels[intent.v], {intent})));
    if (!event.open) event.showModal();
    event.querySelector('button:enabled')?.focus();
    const canvas = event.querySelector('canvas');
    if (patrol) {
        const scene = canvas.cloneNode();
        scene.setAttribute('role', 'img');
        scene.setAttribute('aria-label', 'Dithered police patrol');
        canvas.replaceWith(scene);
        void drawScene(scene, 'patrol');
    } else {
        canvas.hidden = true;
    }
}

function renderLedger(entries) {
    const ledger = node('div', '', 'log');
    for (const text of logNodes(entries)) {
        const line = node('div');
        line.append(text);
        ledger.append(line);
    }
    return ledger;
}

function renderEndScreen(current) {
    const label = difficulties[difficulty];
    const result = endScreen(current, [], null);
    const heading = node('h2', result.outcome);
    const best = node('p');
    best.hidden = true;
    const filters = node('fieldset', '', 'sd-score-filters');
    const season = node('select');
    const seasonLabel = node('label', 'Season ');
    seasonLabel.append(season);
    const board = node('div', 'Loading scores…', 'sd-score-board');
    board.setAttribute('aria-live', 'polite');
    let list = 'humans';
    let selectedSeason = '';

    const toggles = Object.entries(result.lists).map(([id, name]) => [id,
        button(name, () => withRequest(() => loadBoard(id, selectedSeason))),
    ]);
    filters.append(seasonLabel, ...toggles.map(([, control]) => control));
    season.addEventListener('change', () => withRequest(() => loadBoard(list, season.value)));

    function renderFilters(options) {
        season.replaceChildren(...options.map(({value, label}) => {
            const option = node('option', label);
            option.value = value;
            return option;
        }));
        season.value = selectedSeason;
        for (const [id, control] of toggles) {
            control.classList.toggle('on', list === id);
            control.setAttribute('aria-pressed', String(list === id));
        }
    }

    async function loadBoard(nextList, nextSeason) {
        filters.disabled = true;
        try {
            const url = scoreUrl(deskUrl, difficulty, nextList, nextSeason);
            const data = await read(await fetch(url, {cache: 'no-store'}));
            list = nextList;
            selectedSeason = nextSeason;
            const scores = endScreen(current, data.rows, data.best);
            const rows = node('ol');
            for (const row of scores.rows) {
                const item = node('li');
                item.append(node('span', row.name));
                if (row.mark) item.append(node('small', row.mark, 'sd-score-mark'));
                item.append(node('span', money(row.score), 'sd-score-value'));
                rows.append(item);
            }
            best.textContent = 'Personal best · ' + (scores.best === null ? 'No score yet' : money(scores.best));
            best.hidden = false;
            board.replaceChildren(scores.rows.length ? rows : node('p', 'No scores yet.'));
            renderFilters(seasonOptions(data.seasons, data.current_season));
        } catch (error) {
            if (board.textContent === 'Loading scores…') board.textContent = 'Scores unavailable.';
            throw error;
        } finally {
            season.value = selectedSeason;
            filters.disabled = false;
        }
    }

    renderFilters(seasonOptions());
    const ledger = result.ledger.length ? [node('h3', 'Recent ledger'), renderLedger(result.ledger)] : [];
    lobby.replaceChildren(heading, node('p', 'Score · ' + money(result.score)), best,
        ...ledger, node('h3', label + ' Top 10'), filters, board, button('Start ' + label + ' run', () => createRun(difficulty)));
    return loadBoard(list, selectedSeason);
}

async function deskRender() {
    const current = projection;
    const playing = current?.status === 'open';
    desktop.hidden = !playing;
    lobby.hidden = playing;
    day.textContent = current ? formatDay(current) + ' · ' + money(current.cash) : difficulties[difficulty];
    if (playing) {
        renderTradeMenu();
        renderView();
        renderMarket();
        renderChart();
        renderHold();
        renderOffice('shark', [['Owed', money(current.debt)], ['Rate', (city.debtRate * 100) + '%/day']],
            [['Repay', 'repay'], ['Borrow up to ' + money(1000), 'borrow', '1000'], ['Clinic', 'heal'], ['Pistol', 'arm']]);
        renderOffice('bank', [['Saved', money(current.bank)]], [['Deposit all', 'deposit'], ['Withdraw', 'withdraw']]);
        const log = body('log');
        log.replaceChildren(renderLedger(current.log));
        log.scrollTop = log.scrollHeight;
    } else {
        menu('trade', []);
        menu('travel', []);
    }
    renderEvent();
    if (!playing) {
        if (current) return renderEndScreen(current);
        const label = difficulties[difficulty];
        lobby.replaceChildren(node('p', label + ' · No open run'),
            button('Start ' + label + ' run', () => createRun(difficulty)));
    }
}

async function withRequest(work) {
    if (busy) return;
    busy = true;
    root.setAttribute('aria-busy', 'true');
    message.textContent = '';
    try {
        await work();
    } catch (error) {
        message.textContent = error.message;
        if (event.open) byId('event-message').textContent = error.message;
    } finally {
        busy = false;
        root.removeAttribute('aria-busy');
    }
}

function post(url, fields) {
    return fetch(url, {
        method: 'POST',
        body: new URLSearchParams({csrf_token: root.dataset.csrfToken, ...fields}),
    });
}

async function read(response) {
    const data = await response.json();
    if (!response.ok) throw new Error(data.error?.message ?? 'Street Deal request failed.');
    return data;
}

async function loadState(selected) {
    const url = new URL(root.dataset.stateUrl, location.href);
    url.searchParams.set('difficulty', selected);
    const response = await fetch(url, {cache: 'no-store'});
    const latest = await read(response);
    difficulty = selected;
    projection = deskProjection(latest);
    await deskRender();
}

function selectDifficulty(selected) {
    return withRequest(() => loadState(selected));
}

function createRun(selected, confirmForfeit = false) {
    return withRequest(async () => {
        if (confirmForfeit && !globalThis.confirm('Any open ' + difficulties[selected] + ' run will be forfeited. Start a new run?')) return;
        projection = await read(await post(root.dataset.createUrl, {difficulty: selected}));
        difficulty = selected;
        await deskRender();
    });
}

function act(intent) {
    return withRequest(async () => {
        const requestId = Array.from(crypto.getRandomValues(new Uint8Array(16)),
            byte => byte.toString(16).padStart(2, '0')).join('');
        const response = await post(root.dataset.actUrl, {
            run: projection.run,
            version: projection.version,
            request_id: requestId,
            intent: JSON.stringify(intent),
        });
        if (response.status === 409) {
            await loadState(difficulty);
            message.textContent = 'Run state changed. The Desk has been refreshed.';
            return;
        }
        projection = await read(response);
        await deskRender();
        if (!desktop.hidden && intent.t === 'go' && phone.matches) desktop.scrollIntoView({block: 'start'});
    });
}

deskInit();
event.addEventListener('cancel', e => e.preventDefault());
systemDark.addEventListener('change', () => {
    if (!projection) return;
    delete body('view').dataset.place;
    renderView();
    renderEvent();
});
void selectDifficulty(difficulty);
