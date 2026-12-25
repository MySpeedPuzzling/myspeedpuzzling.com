// plainNumber() of assets/plain_number.js in the six languages; called by PlainNumberScriptTest.
globalThis.document = { documentElement: { lang: 'en' } };

const { plainNumber } = await import('../assets/plain_number.js');
const written = {};

for (const lang of ['en', 'cs', 'de', 'es', 'fr', 'ja']) {
    document.documentElement.lang = lang;
    written[lang] = [0, 999, 4141, 99999, 100000, 1234567].map(plainNumber);
}

process.stdout.write(JSON.stringify(written));
