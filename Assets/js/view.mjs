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
    const {max, ...intent} = button.intent;
    if (max !== undefined) intent.n = qty === 'max' ? max : Math.min(Number(qty), max);
    return intent;
}
