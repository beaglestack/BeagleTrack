'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../public/assets/app.js'), 'utf8');
const setupSource = fs.readFileSync(path.join(__dirname, '../public/assets/setup.js'), 'utf8');
const readCatalog = (locale) => JSON.parse(fs.readFileSync(path.join(__dirname, '../app/languages', locale + '.json'), 'utf8')).messages;
const english = readCatalog('en');
const italian = readCatalog('it');
assert.deepEqual(Object.keys(english).sort(), Object.keys(italian).sort());
assert.equal(english['Host announce'], 'Announce hosts');
assert.equal(italian['Host announce'], 'Host di announce');

function browser(messages, response) {
    const redirects = [];
    const scope = vm.createContext({
        document: {
            body: { dataset: { page: 'search', base: '/', messages: JSON.stringify(messages) } },
            querySelector: () => ({ content: 'fixture-csrf-token' }),
            documentElement: { lang: 'en' },
            addEventListener() {},
        },
        fetch: async () => response,
        location: { assign: (url) => redirects.push(url) },
        setInterval() {},
        URLSearchParams,
    });
    vm.runInContext(source, scope);
    return {
        request: () => vm.runInContext("api('trackers')", scope),
        connector: (connector, endpoint, preset = '') => vm.runInContext('trackerConnectorType', scope)({
            connector: { value: connector }, endpoint: { value: endpoint }, preset_id: { value: preset },
        }),
        redirects,
    };
}

async function test() {
    const handlers = {};
    let validation = '';
    const password = { value: 'sample-password', type: 'password', addEventListener() {} };
    const confirmation = {
        value: 'different',
        type: 'password',
        addEventListener: (event, handler) => { handlers.confirmationInput = handler; },
        setCustomValidity: (message) => { validation = message; },
        reportValidity: () => !validation,
    };
    const form = {
        elements: { password, password_confirmation: confirmation },
        dataset: { passwordMismatch: english['Le password non coincidono.'] },
        addEventListener: (event, handler) => { handlers.submit = handler; },
    };
    const toggle = {
        hidden: true,
        pressed: 'false',
        getAttribute() { return this.pressed; },
        setAttribute(name, value) { this.pressed = value; },
        addEventListener: (event, handler) => { handlers.toggle = handler; },
    };
    vm.runInNewContext(setupSource, { document: { querySelector: (selector) => selector === '#setup-form' ? form : toggle } });
    handlers.confirmationInput();
    assert.equal(validation, 'Passwords do not match.');
    let prevented = false;
    handlers.submit({ preventDefault: () => { prevented = true; } });
    assert.equal(prevented, true);
    confirmation.value = password.value;
    handlers.confirmationInput();
    assert.equal(validation, '');
    handlers.toggle();
    assert.equal(toggle.hidden, false);
    assert.equal(password.type, 'text');
    assert.equal(confirmation.type, 'text');
    handlers.toggle();
    assert.equal(password.type, 'password');
    assert.equal(confirmation.type, 'password');

    const expired = browser(english, { ok: false, status: 401 });
    assert.equal(expired.connector('manual', ' '), 'manual');
    assert.equal(expired.connector('manual', 'https://tracker.example.net/stats'), 'json');
    assert.equal(expired.connector('unit3d', ''), 'unit3d');
    assert.equal(expired.connector('recipe', '', 'published-tracker'), 'recipe');
    await assert.rejects(expired.request(), { message: 'Session expired.' });
    assert.deepEqual(expired.redirects, ['/']);

    const invalidJson = browser(english, {
        ok: false, status: 503, json: async () => { throw new SyntaxError('invalid JSON'); },
    });
    await assert.rejects(invalidJson.request(), { message: 'Request failed.', status: 503 });

    const emptyError = browser(italian, { ok: false, status: 503, json: async () => ({ ok: false }) });
    await assert.rejects(emptyError.request(), { message: 'Richiesta fallita.', status: 503 });

    const serverError = browser(english, {
        ok: false, status: 422, json: async () => ({ error: 'Richiesta fallita.' }),
    });
    await assert.rejects(serverError.request(), { message: 'Richiesta fallita.', status: 422 });
    for (const [messages, message] of [
        [english, 'Invalid text: Announce hosts.'],
        [italian, 'Testo non valido: Host di announce.'],
    ]) {
        const validationError = browser(messages, {
            ok: false, status: 422, json: async () => ({ error: message }),
        });
        await assert.rejects(validationError.request(), { message, status: 422 });
    }

    console.log('OK  JavaScript session and API fallback localization');
}

test().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
