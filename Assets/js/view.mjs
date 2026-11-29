export function marketRows(projection, goods = Object.keys({...projection.prices, ...projection.hold})) {
    return goods.map(good => {
        const button = t => {
            const intent = projection.legal.find(move => move.t === t && move.g === good);
            return {disabled: !intent, intent};
        };
        return {
            good,
            price: projection.prices[good],
            held: projection.hold[good] ?? 0,
            buy: button('buy'),
            sell: button('sell'),
        };
    });
}

export function logNodes(entries, document = globalThis.document) {
    return entries.map(({text}) => document.createTextNode(text));
}

export function phoneOrder() {
    return ['view', 'market', 'chart', 'hold', 'shark', 'bank', 'log'];
}

export function intentFor(button, qty) {
    if (button.disabled || !button.intent) return null;
    const {max, cost, ...intent} = button.intent;
    if (max !== undefined) intent.n = qty === 'max' ? max : Math.min(Number(qty), max);
    return intent;
}

export function money(amount, currency) {
    const sign = amount < 0 ? '−' : '';
    return sign + currency + Math.abs(amount).toLocaleString('en-US');
}

export function endScreen(projection, top, best) {
    const outcomes = {
        dead: 'Dead — not ranked',
        forfeit: 'Run forfeited',
        finished: projection.rank == null ? 'Run complete' : 'Rank ' + projection.rank,
    };
    return {
        outcome: outcomes[projection.status],
        score: projection.netWorth,
        best: best?.score ?? null,
        ledger: projection.log.slice(-5),
        lists: {humans: 'Humans', bots: 'Bots'},
        rows: top.slice(0, 10).map(({name, score, is_admin}) => ({name, score, mark: is_admin ? 'admin' : ''})),
    };
}

export function seasonOptions(seasons = [], current) {
    return [
        {value: '', label: current ? current + ' (current)' : 'Current season'},
        ...seasons.filter(season => season !== current).map(season => ({value: season, label: season})),
    ];
}

export function scoreUrl(deskUrl, difficulty, list, season) {
    const url = new URL(deskUrl);
    if (url.searchParams.has('controller')) {
        url.searchParams.set('controller', 'StreetDealScoreController');
        url.searchParams.set('action', 'board');
    } else {
        url.pathname = url.pathname.replace(/\/$/, '') + '/scores';
    }
    url.searchParams.set('difficulty', difficulty);
    url.searchParams.set('list', list);
    if (season) url.searchParams.set('season', season);
    return url;
}

export function deskProjection(latest) {
    return latest.run === null ? latest.last ?? null : latest;
}
