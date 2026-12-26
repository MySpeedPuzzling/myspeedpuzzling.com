// plainNumber() and plainPrice() of assets/plain_number.js in the six languages; called by PlainNumberScriptTest.
globalThis.document = { documentElement: { lang: 'en' } };

const { plainNumber, plainPrice } = await import('../assets/plain_number.js');
const written = {};
const prices = {};

for (const lang of ['en', 'cs', 'de', 'es', 'fr', 'ja']) {
    document.documentElement.lang = lang;
    written[lang] = [0, 999, 4141, 99999, 100000, 1234567].map(plainNumber);
    prices[lang] = [[25, 'EUR'], [1200, 'CZK'], [1250.5, 'EUR'], [120000, 'GBP'], [9.9, 'USD'], [30, 'PLN'], [120000, 'JPY'], [20, 'eggs'], [20, '']].map(([price, currency]) => plainPrice(price, currency));
}

process.stdout.write(JSON.stringify({ written, prices }));
