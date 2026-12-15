'use strict';

const $ = (selector) => document.querySelector(selector);
const page = document.body.dataset.page;
const base = document.body.dataset.base;
const csrf = $('meta[name=csrf-token]').content;
const dash = '—';
let locale;
try {
    locale = Intl.getCanonicalLocales(document.documentElement.lang)[0] || 'en';
} catch {
    locale = 'en';
}
const messages = JSON.parse(document.body.dataset.messages || '{}');
const tr = (message, values = {}) => {
    const text = Object.hasOwn(messages, message) ? messages[message] : message;
    return text.replace(/\{([a-z]+)\}/g, (token, key) => Object.hasOwn(values, key) ? values[key] : token);
};
const number = new Intl.NumberFormat(locale, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const date = new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
const longDate = new Intl.DateTimeFormat(locale, {
    day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit'
});
const collator = new Intl.Collator(locale, { numeric: true, sensitivity: 'base' });
let trackers = [];
let syncing = null;
let batch = false;
let sort = { key: 'id', direction: 1 };

function element(tag, className = '', value = '') {
    const node = document.createElement(tag);
    node.className = className;
    if (value !== '') node.textContent = value;
    return node;
}

function icon(name, classes = '') {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    const use = document.createElementNS(svg.namespaceURI, 'use');
    svg.setAttribute('class', 'icon ' + classes);
    svg.setAttribute('aria-hidden', 'true');
    use.setAttribute('href', base + 'assets/icons.svg#' + name);
    svg.append(use);
    return svg;
}

function notify(message, error = false) {
    const notice = $('#notice');
    notice.hidden = !message;
    notice.classList.toggle('error', error);
    notice.textContent = message;
}

async function api(action, { id, data, post = data !== undefined, params = {} } = {}) {
    const query = new URLSearchParams({ ...params, api: action });
    if (id != null) query.set('id', id);
    const response = await fetch(base + '?' + query, {
        method: post ? 'POST' : 'GET',
        headers: post ? { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' } : {},
        body: post ? JSON.stringify(data ?? {}) : undefined
    });
    if (response.status === 401) {
        location.assign(base);
        throw new Error(tr('Sessione scaduta.'));
    }
    if (!response.ok) {
        const result = await response.json().catch(() => null);
        const error = new Error(result?.error ?? tr('Richiesta fallita.'));
        error.status = response.status;
        throw error;
    }
    return response.json();
}

function byteText(value) {
    if (value == null) return dash;
    if (value === 0) return '0 B';
    const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
    const power = Math.min(units.length - 1, Math.floor(Math.log(value) / Math.log(1024)));
    return (power === 0 ? String(value) : number.format(value / 1024 ** power)) + ' ' + units[power];
}

function ratio(uploaded, downloaded) {
    if (uploaded == null || downloaded == null) return null;
    if (downloaded === 0) return uploaded > 0 ? Infinity : null;
    return uploaded / downloaded;
}

function trackerRatio(tracker) {
    return tracker.ratio ?? ratio(tracker.uploaded, tracker.downloaded);
}

function ratioText(value) {
    if (value == null) return dash;
    return value === Infinity ? '∞' : number.format(value);
}

function total(field) {
    const values = trackers.map((tracker) => tracker[field]).filter((value) => value != null);
    return values.length ? values.reduce((sum, value) => sum + value, 0) : null;
}

function metrics() {
    if (page !== 'dashboard') return;
    const active = trackers.filter((tracker) => tracker.status == null || ['active', 'vip'].includes(tracker.status)).length;
    const ratios = trackers.map(trackerRatio).filter(Number.isFinite);
    const uploaded = total('uploaded');
    const downloaded = total('downloaded');
    $('#metric-active').textContent = active;
    $('#metric-count').textContent = tr('su {count} configurati', { count: trackers.length });
    $('#metric-average').textContent = ratioText(ratios.length ? ratios.reduce((a, b) => a + b, 0) / ratios.length : null);
    $('#metric-uploaded').textContent = byteText(uploaded);
    $('#metric-downloaded').textContent = byteText(downloaded);
    $('#metric-global').textContent = ratioText(ratio(uploaded, downloaded));
    const last = Math.max(0, ...trackers.map((tracker) => tracker.last_sync ?? 0));
    const hasErrors = trackers.some((tracker) => tracker.sync_status === 'error');
    $('#sync-headline').textContent = batch || syncing !== null ? tr('Sincronizzazione…')
        : hasErrors ? tr('Sync con errori') : last ? 'Sync OK' : tr('Nessun aggiornamento');
    $('.sync-banner').classList.toggle('sync-ok', last > 0 && !hasErrors);
    $('.sync-banner').classList.toggle('sync-error', hasErrors);
    $('#sync-last').textContent = tr('Ultimo aggiornamento: ') + (last ? date.format(last * 1000) : dash);
}

function cell(row, label, content, className = '') {
    const td = element('td', className);
    td.dataset.label = tr(label);
    if (content instanceof Node) td.append(content);
    else td.textContent = content ?? dash;
    row.append(td);
    return td;
}

function badge(text, variant = '', pictogram = '') {
    if (!text) return dash;
    const pill = element('span', 'badge ' + variant);
    if (pictogram) pill.append(icon(pictogram));
    pill.append(document.createTextNode(text));
    return pill;
}

function rowButton(name, label, handler, variant = '') {
    const button = element('button', 'square ' + variant);
    button.type = 'button';
    button.title = label;
    button.setAttribute('aria-label', label);
    button.append(icon(name));
    button.addEventListener('click', handler);
    return button;
}

function trackerName(tracker) {
    return tracker.name + (tracker.acronym ? ' (' + tracker.acronym + ')' : '');
}

function unreadMessages(tracker) {
    const details = tracker.account_details ?? {};
    return details.unread_pm_count ?? (details.unread_mail === false ? 0 : null);
}

function rowSignature(tracker) {
    return [tracker.revision, tracker.availability, tracker.availability_checked_at, syncing === tracker.id].join(':');
}

function trackerRow(tracker) {
    const row = element('tr');
    row.dataset.id = tracker.id;
    row.dataset.signature = rowSignature(tracker);
    row.classList.toggle('updating', syncing === tracker.id);
    row.setAttribute('aria-busy', String(syncing === tracker.id));
    const name = element('span', 'tracker-name');
    const initials = Array.from(tracker.acronym || tracker.name).slice(0, 2).join('').toLocaleUpperCase(locale);
    const monogram = element('span', 'mark generic', initials);
    monogram.setAttribute('aria-hidden', 'true');
    if (tracker.icon) {
        const image = element('img');
        image.src = base + '?api=tracker-icon&name=' + encodeURIComponent(tracker.icon);
        image.alt = '';
        image.addEventListener('load', () => monogram.replaceChildren(image), { once: true });
    }
    const title = element('a', 'name-label', trackerName(tracker));
    title.href = base + '?page=tracker&id=' + tracker.id;
    name.append(monogram, title);
    if (tracker.url) {
        const site = element('a', 'site-link');
        site.href = tracker.url;
        site.target = '_blank';
        site.rel = 'noopener noreferrer';
        site.setAttribute('aria-label', tr('Apri il sito di ') + tracker.name);
        site.append(icon('external-link'));
        name.append(site);
    }
    cell(row, 'Tracker', name, 'identity');
    cell(row, tr('Categoria'), badge(tracker.category, /ebook|audio/i.test(tracker.category ?? '') ? 'book' :
        /\(it\)/i.test(tracker.category ?? '') ? 'italian' : ''));
    const online = tracker.availability === 'online';
    const status = tracker.availability
        ? badge(online ? tr('Online') : tr('Offline'), online ? 'active' : 'suspended', online ? 'circle-check' : 'circle-x') : dash;
    if (typeof status !== 'string' && tracker.availability_checked_at) {
        status.title = tr('Verifica sito') + ' · ' + timestampText(tracker.availability_checked_at);
    }
    cell(row, tr('Stato'), status);
    cell(row, 'Ratio', ratioText(trackerRatio(tracker)), trackerRatio(tracker) === null ? '' : 'ratio');
    cell(row, 'Upload', byteText(tracker.uploaded));
    cell(row, 'Download', byteText(tracker.downloaded));
    const unreadCount = unreadMessages(tracker);
    let unread = unreadCount === 0 ? '0' : dash;
    if (unreadCount > 0 || (unreadCount === null && tracker.account_details?.unread_mail === true)) {
        unread = element('a', 'tracker-mail');
        unread.href = title.href;
        const label = tr('Messaggi privati non letti') + (unreadCount === null ? '' : ': ' + unreadCount);
        unread.title = label + (tracker.sync_status === 'error' ? ' · ' + tr('Ultimo dato disponibile') : '');
        unread.setAttribute('aria-label', unread.title);
        unread.append(icon('mail'), document.createTextNode(unreadCount === null ? '+' : unreadCount));
    }
    cell(row, tr('MP'), unread);
    const sync = element('span', 'sync-state ' + (tracker.sync_status ?? ''));
    if (tracker.sync_status) {
        sync.title = tracker.sync_error ?? tr('Sincronizzazione riuscita');
        sync.setAttribute('role', 'img');
        sync.setAttribute('aria-label', sync.title);
        sync.append(element('span', 'sync-glyph'));
        sync.firstChild.append(icon(tracker.sync_status === 'ok' ? 'check' : 'x'));
        const detail = element('span', 'sync-detail', sync.title);
        detail.setAttribute('aria-hidden', 'true');
        sync.append(detail);
    } else {
        sync.textContent = dash;
    }
    if (tracker.last_sync) {
        const stamp = element('time', 'sync-date', date.format(tracker.last_sync * 1000));
        stamp.dateTime = new Date(tracker.last_sync * 1000).toISOString();
        stamp.title = timestampText(tracker.last_sync);
        sync.append(stamp);
    }
    cell(row, 'Sync', sync);
    const actions = element('div', 'row-actions');
    const refresh = rowButton('refresh-cw', tr('Aggiorna ') + tracker.name, () => refreshOne(tracker.id), 'row-refresh');
    refresh.dataset.manual = String(tracker.connector === 'manual');
    refresh.disabled = tracker.connector === 'manual' || batch || syncing !== null;
    if (tracker.connector === 'manual') refresh.title = tr('Inserimento manuale');
    actions.append(
        refresh,
        rowButton('pencil', tr('Modifica ') + tracker.name, () => openTracker(tracker.id), 'edit'),
        rowButton('trash-2', tr('Elimina ') + tracker.name, () => openDelete(tracker.id), 'danger')
    );
    cell(row, tr('Azioni'), actions, 'actions-cell');
    return row;
}

function sortValue(row) {
    if (sort.key === 'ratio') return trackerRatio(row);
    if (sort.key === 'unread_pm_count') return unreadMessages(row);
    return row[sort.key];
}

function compareRows(a, b) {
    const x = sortValue(a);
    const y = sortValue(b);
    if (x == null || y == null) return Number(x == null) - Number(y == null) || a.id - b.id;
    const comparison = typeof x === 'number' && typeof y === 'number'
        ? Number(x > y) - Number(x < y) : collator.compare(x, y);
    return comparison * sort.direction || a.id - b.id;
}

function renderRows() {
    const body = $('#tracker-rows');
    const hasTrackers = trackers.length > 0;
    $('#tracker-filters').hidden = !hasTrackers;
    $('#tracker-table').hidden = !hasTrackers;
    $('#first-tracker').hidden = hasTrackers;
    const search = $('#search').value.trim().toLocaleLowerCase(locale);
    const status = $('#state-filter').value;
    const selected = trackers.filter((tracker) => {
        const terms = [tracker.name, tracker.acronym, tracker.category, tracker.username, tracker.user_class];
        return terms.join(' ').toLocaleLowerCase(locale).includes(search)
            && (!status || (status === 'missing' ? !tracker.availability : tracker.availability === status));
    }).sort(compareRows);
    const existing = new Map(Array.from(body.rows, (row) => [Number(row.dataset.id), row]));
    const retained = new Set();
    selected.forEach((tracker, index) => {
        let row = existing.get(tracker.id);
        const signature = rowSignature(tracker);
        if (!row || row.dataset.signature !== signature) {
            const updated = trackerRow(tracker);
            if (row) row.replaceWith(updated);
            row = updated;
        }
        if (body.rows[index] !== row) body.insertBefore(row, body.rows[index] ?? null);
        const refresh = row.querySelector('.row-refresh');
        refresh.disabled = refresh.dataset.manual === 'true' || batch || syncing !== null;
        retained.add(row);
    });
    Array.from(body.rows).filter((row) => !retained.has(row)).forEach((row) => row.remove());
    if (hasTrackers && !selected.length) {
        const empty = body.insertRow().insertCell();
        empty.colSpan = 9;
        empty.className = 'empty';
        empty.textContent = tr('Nessun tracker corrisponde ai filtri.');
    }
    document.querySelectorAll('.sort').forEach((button) => {
        const selected = button.dataset.sort === sort.key;
        if (selected) button.parentElement.setAttribute('aria-sort', sort.direction === 1 ? 'ascending' : 'descending');
        else button.parentElement.removeAttribute('aria-sort');
    });
    document.querySelectorAll('.refresh-all').forEach((button) => {
        button.disabled = batch || syncing !== null;
        button.classList.toggle('spinning', batch || syncing !== null);
    });
    metrics();
}

function merge(row) {
    const index = trackers.findIndex((tracker) => tracker.id === row.id);
    if (index < 0) {
        trackers.push(row);
        return;
    }
    const previous = trackers[index];
    if (!Object.hasOwn(row, 'icon') && previous.icon) row.icon = previous.icon;
    if (previous.url === row.url && (previous.availability_checked_at > row.availability_checked_at
        || (previous.availability_checked_at === row.availability_checked_at && !row.availability && previous.availability))) {
        row.availability = previous.availability;
        row.availability_checked_at = previous.availability_checked_at;
    }
    trackers[index] = row;
}

let checkingAvailability = false;
async function refreshAvailability() {
    if (checkingAvailability || document.hidden || !trackers.length) return;
    checkingAvailability = true;
    try {
        for (const id of await api('due-availability')) {
            if (document.hidden) break;
            try {
                const update = await api('tracker-availability', { id, post: true });
                const tracker = trackers.find((entry) => entry.id === id);
                if (tracker && tracker.url === update.url && !(tracker.availability_checked_at > update.availability_checked_at)) {
                    Object.assign(tracker, update);
                    renderRows();
                }
            } catch (error) {
                if (error.status !== 404) break;
            }
        }
    } catch {
        // Availability checks leave the last result in place during API errors.
    } finally {
        checkingAvailability = false;
    }
}

async function refreshOne(id, silent = false) {
    if (syncing !== null || automaticRefresh) return false;
    syncing = id;
    if (!silent) notify('');
    renderRows();
    try {
        const row = await api('sync', { id, post: true });
        merge(row);
        if (!silent) notify(row.sync_error ? row.name + ' · ' + row.sync_error : tr('{name} aggiornato.', { name: row.name }), Boolean(row.sync_error));
        return row.sync_status === 'ok';
    } catch (error) {
        await reloadOnConflict(error);
        if (!silent) notify(error.message, true);
        else lastBatchError = error.message;
        return false;
    } finally {
        syncing = null;
        renderRows();
    }
}

async function reloadOnConflict(error) {
    if (error.status !== 409) return;
    try {
        trackers = await api('trackers');
        renderRows();
    } catch {
        // Preserve the original error if the refresh also fails.
    }
}

let lastBatchError = '';
async function refreshAll() {
    if (batch || syncing !== null || automaticRefresh) return;
    refreshAvailability();
    const available = trackers.filter((tracker) => tracker.connector !== 'manual');
    if (!available.length) {
        notify(tr('Nessun connettore configurato. Puoi inserire i dati dalla scheda del tracker.'));
        return;
    }
    batch = true;
    lastBatchError = '';
    let successful = 0;
    for (const [index, tracker] of available.entries()) {
        notify(tr('Aggiornamento {current} di {total}', { current: index + 1, total: available.length }) + ' · ' + tracker.name);
        if (await refreshOne(tracker.id, true)) successful += 1;
    }
    batch = false;
    renderRows();
    const skipped = trackers.length - available.length;
    notify(tr('{success} di {total} tracker aggiornati.', { success: successful, total: available.length })
        + (skipped > 0 ? ' ' + tr('Inserimento manuale per {count}.', { count: skipped }) : '')
        + (lastBatchError ? ' ' + lastBatchError : ''), successful < available.length);
}

let editing;
let deleting;
let trackerDialogVersion = 0;
let testingConnection = false;
let renderedCredentialSpec = null;
let recipeCredentialUsage = {};

function renderRecipeCredentials(container, fields, hasSaved) {
    const shape = JSON.stringify([fields, hasSaved, recipeCredentialUsage]);
    if (renderedCredentialSpec === shape) return;
    renderedCredentialSpec = shape;
    container.hidden = fields.length === 0;
    container.replaceChildren(...fields.map((field) => {
        const label = document.createElement('label');
        const title = document.createElement('span');
        title.textContent = field.name || field.id;
        const input = document.createElement('input');
        const usage = recipeCredentialUsage[field.id];
        const otp = usage === 'temporary';
        const alternativeToken = usage === 'persistent-2fa';
        input.type = !otp && !alternativeToken && field.sensitive === false && field.visible !== false ? 'text' : 'password';
        input.autocomplete = 'off';
        input.spellcheck = false;
        input.maxLength = 4096;
        input.dataset.credentialId = field.id;
        input.required = Boolean(field.required) && !hasSaved && !otp;
        if (otp) input.placeholder = tr('Codice monouso per questa operazione');
        if (alternativeToken) input.placeholder = tr('Token alternativo salvato in forma cifrata');
        if (field.type) input.title = field.type;
        label.append(title, input);
        return label;
    }));
}

function trackerConnectorType(fields) {
    const type = fields.connector.value;
    return ['manual', 'json'].includes(type) && !fields.preset_id.value
        ? (fields.endpoint.value.trim() ? 'json' : 'manual')
        : type;
}

function updateConnectorFields() {
    const form = $('#tracker-form');
    const type = trackerConnectorType(form.elements);
    const auth = form.elements.auth.value;
    const preset = $('#tracker-preset').selectedOptions[0];
    const compact = !editing && Boolean(preset?.dataset.connector);
    const knownConnector = compact;
    form.querySelectorAll('.tracker-manual').forEach((section) => {
        section.hidden = compact;
        section.querySelectorAll('input, select, textarea').forEach((input) => {
            input.disabled = compact && !['name', 'acronym', 'url'].includes(input.name);
        });
    });
    $('#credential-label').textContent = type === 'mam' ? 'Cookie mam_id'
        : type === 'json' && auth === 'cookie' ? tr('Valore del cookie') : tr('Token API');
    const definition = type === 'recipe' ? JSON.parse(form.elements.recipe_config.value || '{}') : {};
    const v4 = definition.recipe_v4;
    const recipeAuth = definition.recipe?.auth;
    const apiUsername = type === 'catalog-api' && ['anthelion', 'nebulance'].includes(form.elements.api_profile.value)
        || type === 'recipe' && Object.hasOwn(definition, 'username');
    $('#catalog-api-username').hidden = !apiUsername;
    form.elements.api_username.required = apiUsername;
    form.elements.api_username.disabled = !apiUsername;
    $('#mam-help').hidden = type !== 'mam';
    $('#recipe-settings').hidden = type !== 'recipe' && !editing?.preset_id;
    $('#recipe-origin').textContent = v4?.identity?.origin ?? definition.recipe?.origin ?? '';
    $('#adopt-preset').hidden = !editing?.preset_id;
    if (recipeAuth?.mode === 'cookie') $('#credential-label').textContent = tr('Cookie di sessione') + ' ' + recipeAuth.name;
    const customEndpoint = !knownConnector && !form.elements.preset_id.value && ['manual', 'json'].includes(type);
    $('#json-settings').hidden = !customEndpoint && (type !== 'json' || knownConnector);
    $('#manual-endpoint-help').hidden = !customEndpoint;
    $('#json-options').hidden = type !== 'json' || knownConnector;
    $('#unit3d-settings').hidden = type !== 'unit3d' || knownConnector;
    $('#test-connection').disabled = type === 'manual' || testingConnection;
    form.elements.origin.required = type === 'unit3d';
    form.elements.origin.disabled = type !== 'unit3d';
    $('#cookie-name').hidden = auth !== 'cookie';
    const dynamic = v4?.authentication?.credentials ?? [];
    $('#secret-controls').hidden = v4 ? dynamic.length === 0 : type === 'manual' || (type === 'json' && auth === 'none') || recipeAuth?.mode === 'none';
    $('#legacy-credential').hidden = Boolean(v4);
    form.elements.credential.disabled = Boolean(v4);
    renderRecipeCredentials($('#recipe-credentials'), dynamic, Boolean(editing?.has_secret));
    $('#sync-with-credentials').hidden = !editing || !v4;
    form.elements.endpoint.required = type === 'json' && !customEndpoint;
    form.elements.cookie.required = type === 'json' && auth === 'cookie';
    form.elements.endpoint.disabled = type !== 'json' && !customEndpoint;
    form.elements.cookie.disabled = type !== 'json' || auth !== 'cookie';
}

function applyTrackerPreset(event) {
    const option = event.target.selectedOptions[0];
    $('#connection-result').hidden = true;
    if (!option?.value) return;
    selectTrackerDefinition(option.dataset, option.value, option.textContent.trim());
}

function selectTrackerDefinition(preset, id, label) {
    const config = JSON.parse(preset.config ?? '{}');
    recipeCredentialUsage = JSON.parse(preset.credentialUsage ?? '{}');
    const fields = $('#tracker-form').elements;
    fields.name.value = preset.name ?? '';
    fields.acronym.value = preset.acronym ?? '';
    fields.url.value = preset.url ?? '';
    fields.connector.value = preset.connector ?? 'manual';
    fields.preset_id.value = preset.managed === '1' ? id : '';
    fields.recipe_config.value = preset.connector === 'recipe' ? JSON.stringify(config) : '';
    fields.api_profile.value = preset.connector === 'catalog-api' ? (config.profile ?? id) : '';
    fields.api_username.value = '';
    fields.origin.value = preset.connector === 'unit3d' ? (config.origin ?? preset.url) : '';
    fields.endpoint.value = config.endpoint ?? '';
    fields.auth.value = config.auth ?? 'none';
    fields.cookie.value = config.cookie ?? '';
    for (const [field, path] of Object.entries(config.map ?? {})) {
        const input = fields.namedItem('map_' + field);
        if (input) input.value = path;
    }
    fields.credential.value = '';
    renderedCredentialSpec = null;
    $('#tracker-preset-field').hidden = true;
    $('#tracker-editor').hidden = false;
    $('#selected-tracker').hidden = false;
    $('#selected-tracker-name').textContent = label;
    $('#test-connection').hidden = false;
    $('#save-tracker').hidden = false;
    updateConnectorFields();
    ($('#recipe-credentials input') ?? (preset.connector ? fields.credential : fields.name)).focus();
}

function openTracker(id) {
    const form = $('#tracker-form');
    editing = trackers.find((tracker) => tracker.id === id);
    recipeCredentialUsage = editing?.credential_usage ?? {};
    trackerDialogVersion += 1;
    testingConnection = false;
    $('#connection-result').hidden = true;
    form.reset();
    renderedCredentialSpec = null;
    form.elements.connector.value = 'manual';
    form.elements.preset_id.value = '';
    form.elements.recipe_config.value = '';
    form.elements.api_profile.value = '';
    $('#tracker-preset-field').hidden = Boolean(editing);
    $('#tracker-editor').hidden = !editing;
    $('#selected-tracker').hidden = true;
    $('#test-connection').hidden = !editing;
    $('#save-tracker').hidden = !editing;
    $('#form-error').hidden = true;
    $('#dialog-title').textContent = editing ? tr('Modifica tracker') : tr('Aggiungi tracker');
    $('#secret-hint').textContent = editing?.has_secret ? tr('Lascia vuoto per mantenere la credenziale della configurazione attuale.') : '';
    $('#secret-remove').hidden = !editing?.has_secret;
    if (editing) {
        for (const [key, value] of Object.entries(editing)) {
            const input = form.elements.namedItem(key);
            if (input) input.value = value ?? '';
        }
        const config = editing.connector_config;
        form.elements.recipe_config.value = editing.connector === 'recipe' ? JSON.stringify(config) : '';
        form.elements.api_profile.value = config.profile ?? '';
        form.elements.api_username.value = config.username ?? '';
        for (const key of ['endpoint', 'auth', 'cookie', 'origin']) {
            if (config[key] != null) form.elements[key].value = config[key];
        }
        for (const [key, value] of Object.entries(config.map ?? {})) {
            form.elements['map_' + key].value = value;
        }
    }
    updateConnectorFields();
    if (!$('#tracker-dialog').open) $('#tracker-dialog').showModal();
    (editing ? form.elements.name : $('#tracker-preset')).focus();
}

async function adoptPublishedPreset() {
    const button = $('#adopt-preset');
    button.disabled = true;
    const opened = trackerDialogVersion;
    try {
        const catalog = await api('tracker-presets');
        if (opened !== trackerDialogVersion || !editing) return;
        const preset = catalog.find(entry => entry.id === editing.preset_id && entry.connector === 'recipe');
        if (!preset) throw new Error(tr('Definizione pubblicata non disponibile.'));
        const fields = $('#tracker-form').elements;
        fields.connector.value = 'recipe';
        fields.url.value = preset.url;
        fields.recipe_config.value = JSON.stringify(preset.config);
        recipeCredentialUsage = preset.credential_usage ?? {};
        fields.credential.value = '';
        renderedCredentialSpec = null;
        updateConnectorFields();
        $('#secret-hint').textContent = tr('Inserisci la credenziale per confermare la nuova definizione.');
        ($('#recipe-credentials input') ?? fields.credential).focus();
    } catch (error) {
        const errorBox = $('#form-error');
        errorBox.textContent = error.message;
        errorBox.hidden = false;
    } finally {
        button.disabled = false;
    }
}

function populateTrackerCatalog(presets) {
    const select = $('#tracker-preset');
    for (const option of Array.from(select.options).slice(2)) option.remove();
    for (const preset of presets) {
        const option = new Option(preset.name, preset.id);
        for (const key of ['name', 'connector', 'acronym', 'url']) option.dataset[key] = preset[key];
        option.dataset.config = JSON.stringify(preset.config);
        option.dataset.credentialUsage = JSON.stringify(preset.credential_usage ?? {});
        option.dataset.managed = preset.managed ? '1' : '0';
        select.add(option);
    }
    $('#tracker-preset-count').textContent = presets.length;
}

async function refreshTrackerCatalog() {
    const button = $('#refresh-tracker-catalog');
    button.disabled = true;
    try {
        const result = await api('tracker-catalog-refresh', {post:true});
        populateTrackerCatalog(result.presets);
        const box = $('#form-error');
        const issues = result.local_errors ?? [];
        if (result.status.error) issues.push(tr('Catalogo remoto non disponibile. Ultima copia valida conservata.'));
        if (result.status.invalid) issues.push(tr('Definizioni del catalogo saltate: ') + result.status.invalid);
        box.textContent = issues.join(' · ');
        box.hidden = !issues.length;
    } finally { button.disabled = false; }
}

async function openAddTracker(event) {
    const button = event.currentTarget;
    button.disabled = true;
    try {
        populateTrackerCatalog(await api('tracker-presets'));
    } catch (error) {
        notify(error.message, true);
    } finally {
        button.disabled = false;
        if (!$('#tracker-dialog').open) openTracker();
    }
}

function readTrackerForm(form) {
    const data = Object.fromEntries(new FormData(form));
    data.connector = trackerConnectorType(form.elements);
    let config = {};
    if (data.connector === 'json') {
        config.endpoint = data.endpoint;
        config.auth = data.auth;
        config.cookie = data.cookie;
        config.map = {};
        for (const key of Object.keys(data)) {
            if (key.startsWith('map_') && data[key].trim()) config.map[key.slice(4)] = data[key].trim();
        }
    }
    if (data.connector === 'unit3d') config.origin = data.origin;
    if (data.connector === 'catalog-api') {
        config.profile = data.api_profile;
        config.username = data.api_username;
    }
    if (data.connector === 'recipe') {
        config = JSON.parse(data.recipe_config || '{}');
        if (Object.hasOwn(config, 'username')) config.username = data.api_username;
        if (config.recipe_v4) {
            data.credentials = Object.fromEntries([...$('#recipe-credentials').querySelectorAll('input')]
                .filter(input => input.value !== '').map(input => [input.dataset.credentialId, input.value]));
        }
    }
    delete data.recipe_config;
    for (const input of form.querySelectorAll('input[type=number]')) {
        if (!input.disabled) data[input.name] = input.value === '' ? null : input.valueAsNumber;
    }
    data.connector_config = config;
    data.clear_credential = form.elements.clear_credential.checked;
    data.revision = editing?.revision;
    return data;
}

function readConnectionForm(form) {
    const { connector, connector_config, credential, credentials, clear_credential, revision, preset_id, url } = readTrackerForm(form);
    return { connector, connector_config, credential, credentials, clear_credential, revision, preset_id, url };
}

async function importRecipeFile(event) {
    const picker = event.target;
    const file = picker.files[0];
    picker.value = '';
    if (!file) return;
    if (file.size > 65536) throw new Error(tr('Il file Recipe supera 64 KiB.'));
    const preset = await api('decode-tracker-preset', {data:JSON.parse(await file.text())});
    selectTrackerDefinition({...preset,config:JSON.stringify(preset.config),managed:'0',
        credentialUsage:JSON.stringify(preset.credential_usage ?? {})},preset.id,preset.name);
}

async function syncWithEnteredCredentials() {
    if (!editing) return;
    const button = $('#sync-with-credentials');
    const {credentials} = readConnectionForm($('#tracker-form'));
    button.disabled = true;
    try {
        const row = await api('sync',{id:editing.id,data:{credentials:credentials ?? {},revision:editing.revision}});
        merge(row);
        renderRows();
        editing = row;
        const result = $('#connection-result');
        result.hidden = false;
        result.textContent = row.sync_error || tr('{name} aggiornato.',{name:row.name});
        $('#recipe-credentials').querySelectorAll('input').forEach(input => {input.value = '';});
    } finally { button.disabled = false; }
}

async function testConnection() {
    const form = $('#tracker-form');
    for (const name of ['origin', 'endpoint', 'cookie']) {
        const input = form.elements[name];
        if (!input.disabled && !input.reportValidity()) return;
    }
    const version = trackerDialogVersion;
    const id = editing?.id;
    const data = readConnectionForm(form);
    const result = $('#connection-result');
    const stillCurrent = () => version === trackerDialogVersion && $('#tracker-dialog').open
        && JSON.stringify(data) === JSON.stringify(readConnectionForm(form));
    result.textContent = tr('Connessione in corso…');
    result.classList.remove('error');
    result.hidden = false;
    testingConnection = true;
    updateConnectorFields();
    try {
        const status = await api('test-connection', { id, data });
        if (stillCurrent()) {
            result.textContent = tr('Connessione riuscita. Campi riconosciuti: ') + status.fields_count + '.';
        }
    } catch (error) {
        if (stillCurrent()) {
            result.textContent = error.message;
            result.classList.add('error');
        }
    } finally {
        if (version === trackerDialogVersion) {
            testingConnection = false;
            updateConnectorFields();
        }
    }
}

async function submitTracker(event) {
    event.preventDefault();
    if ($('#tracker-editor').hidden) return;
    const form = event.target;
    const button = form.querySelector('[type=submit]');
    const data = readTrackerForm(form);
    const id = editing?.id;
    const errorBox = $('#form-error');
    errorBox.hidden = true;
    button.disabled = true;
    try {
        const row = await api(id ? 'update' : 'create', { id, data });
        merge(row);
        $('#tracker-dialog').close();
        form.reset();
        renderRows();
        refreshAvailability();
        notify(tr('{name} salvato.', { name: row.name }));
    } catch (error) {
        await reloadOnConflict(error);
        errorBox.textContent = error.message;
        errorBox.hidden = false;
        errorBox.scrollIntoView({ block: 'nearest' });
    } finally {
        button.disabled = false;
    }
}

function openDelete(id) {
    deleting = trackers.find((tracker) => tracker.id === id);
    $('#delete-description').textContent = tr('Eliminare {name} e il suo storico?', { name: trackerName(deleting) });
    $('#delete-dialog').showModal();
    $('#cancel-delete').focus();
}

async function submitDelete(event) {
    event.preventDefault();
    const button = event.target.querySelector('[type=submit]');
    button.disabled = true;
    const { id, revision, name } = deleting;
    try {
        await api('delete', { id, data: { revision } });
        trackers = trackers.filter((tracker) => tracker.id !== id);
        renderRows();
        notify(tr('{name} eliminato.', { name }));
    } catch (error) {
        await reloadOnConflict(error);
        notify(error.message, true);
    } finally {
        button.disabled = false;
        $('#delete-dialog').close();
    }
}

let charts = [];
let historyCall = 0;
function chart(canvas, labels, datasets) {
    const palette = getComputedStyle(document.documentElement);
    const tickColor = palette.getPropertyValue('--muted');
    const gridColor = palette.getPropertyValue('--stroke');
    return new Chart(canvas, {
        type: 'line', data: { labels, datasets },
        options: {
            responsive: true, maintainAspectRatio: false, spanGaps: false,
            elements: { line: { tension: 0.18 }, point: { radius: 2 } },
            plugins: { legend: { labels: { color: palette.getPropertyValue('--subtle') } } },
            scales: {
                x: { ticks: { color: tickColor, maxTicksLimit: 6 }, grid: { color: gridColor } },
                y: { beginAtZero: true, ticks: { color: tickColor }, grid: { color: gridColor } }
            }
        }
    });
}

async function loadHistory() {
    const id = $('#history-tracker').value;
    const call = ++historyCall;
    charts.forEach((instance) => instance.destroy());
    charts = [];
    $('#charts').hidden = true;
    const empty = $('#history-empty');
    empty.hidden = false;
    empty.textContent = id ? tr('Caricamento…') : tr('Aggiungi un tracker dalla dashboard per visualizzare lo storico.');
    if (!id) return;
    let points;
    try {
        points = await api('history', { id });
    } catch (error) {
        if (call === historyCall) empty.textContent = error.message;
        return;
    }
    if (call !== historyCall) return;
    if (!points.length) {
        empty.textContent = tr('Nessun campione storico per questo tracker.');
        return;
    }
    const labels = points.map((point) => longDate.format(point.recorded_at * 1000));
    const series = (label, field, color, format) => ({
        label, data: points.map((point) => format(field ? point[field] : trackerRatio(point))), borderColor: color, backgroundColor: color
    });
    const gibibytes = (value) => value == null ? null : value / 1024 ** 3;
    empty.hidden = true;
    $('#charts').hidden = false;
    const palette = getComputedStyle(document.documentElement);
    charts = [
        chart($('#volume-chart'), labels, [series('Upload', 'uploaded', palette.getPropertyValue('--cyan'), gibibytes),
            series('Download', 'downloaded', palette.getPropertyValue('--purple'), gibibytes)]),
        chart($('#ratio-chart'), labels, [series('Ratio', null, palette.getPropertyValue('--green'), (value) => Number.isFinite(value) ? value : null)])
    ];
    const rows = [...points].reverse().map((point) => {
        const row = element('tr');
        cell(row, tr('Data'), longDate.format(point.recorded_at * 1000));
        cell(row, tr('Origine'), point.source === 'sync' ? tr('Sincronizzazione') : tr('Manuale'));
        cell(row, 'Upload', byteText(point.uploaded));
        cell(row, 'Download', byteText(point.downloaded));
        cell(row, 'Ratio', ratioText(trackerRatio(point)));
        cell(row, 'Bonus', point.bonus == null ? dash : number.format(point.bonus));
        cell(row, 'Seed', point.seeding);
        cell(row, tr('Download attivi'), point.leeching);
        cell(row, 'Hit & Run', point.hit_run);
        return row;
    });
    $('#history-rows').replaceChildren(...rows);
}

async function submitImport(event) {
    event.preventDefault();
    const file = $('#import-file').files[0];
    const button = event.target.querySelector('[type=submit]');
    if (!file) return;
    if (file.size > 8 * 1024 * 1024) {
        notify(tr('Il file supera il limite di 8 MiB.'), true);
        return;
    }
    button.disabled = true;
    try {
        let data;
        try {
            data = JSON.parse(await file.text());
        } catch {
            throw new Error(tr('Il file non contiene JSON valido.'));
        }
        const result = await api('import', { data });
        notify(tr('Tracker importati: ') + result.count + '.');
        event.target.reset();
    } catch (error) {
        notify(error.message, true);
    } finally {
        button.disabled = false;
    }
}

let automaticRefresh = false;

async function refreshDueTrackers() {
    if (document.hidden || automaticRefresh || batch || syncing !== null) return;
    automaticRefresh = true;
    try {
        if ($('#tracker-rows')) {
            trackers = await api('trackers');
            renderRows();
        }
        const ids = await api('due-trackers');
        for (const [index, id] of ids.entries()) {
            if (document.hidden) break;
            if (index > 0) await new Promise((resolve) => setTimeout(resolve, 2100));
            try {
                const row = await api('sync-due', { id, post: true });
                if ($('#tracker-rows')) {
                    merge(row);
                    renderRows();
                }
            } catch (error) {
                if (![409, 410, 429].includes(error.status)) notify(error.message, true);
            }
        }
    } catch (error) {
        notify(error.message, true);
    } finally {
        automaticRefresh = false;
    }
}

function renderMetricList(container, pairs) {
    container.replaceChildren(...pairs.map(([label, value]) => {
        const group = element('div');
        group.append(element('dt', '', label), element('dd', '', value == null ? dash : String(value)));
        return group;
    }));
}

function durationText(seconds) {
    if (seconds == null) return dash;
    const hours = Math.floor(seconds / 3600);
    return hours + ' h ' + Math.floor(seconds % 3600 / 60) + ' min';
}

function timestampText(value) {
    return value == null ? dash : longDate.format(value * 1000);
}

async function startTrackerDetail(id) {
    const { tracker, history } = await api('tracker-detail', { id });
    $('.page-title h1').textContent = trackerName(tracker);
    const site = $('#tracker-site');
    if (tracker.url) {
        site.href = tracker.url;
        site.hidden = false;
    }
    const details = tracker.account_details ?? {};
    const unread = details.unread_pm_count ?? (details.unread_mail === true ? tr('Presenti') : details.unread_mail === false ? tr('Nessuno') : null);
    renderMetricList($('#detail-metrics'), [
        ['Username', tracker.username ?? details.username], [tr('Classe'), tracker.user_class],
        [tr('Iscrizione'), tracker.joined_on ?? details.joined_on], ['Ratio', ratioText(trackerRatio(tracker))],
        [tr('Upload contabilizzato'), byteText(tracker.uploaded)], [tr('Download contabilizzato'), byteText(tracker.downloaded)],
        [tr('Upload reale'), byteText(details.real_uploaded)], [tr('Download reale'), byteText(details.real_downloaded)],
        [tr('Buffer'), details.buffer == null ? dash : (details.buffer < 0 ? '−' : '') + byteText(Math.abs(details.buffer))],
        [tr('Punti bonus'), tracker.bonus], [tr('Torrent in seed'), tracker.seeding], [tr('Torrent in download'), tracker.leeching],
        [tr('Completati'), details.completed], [tr('Dimensione in seed'), byteText(details.seed_size)], ['Hit & Run', tracker.hit_run],
        [tr('Obblighi di seed'), details.seed_obligations], [tr('Inviti'), details.invites], [tr('Messaggi non letti'), unread],
        [tr('Token freeleech'), details.freeleech_tokens], [tr('Torrent pubblicati'), details.torrent_uploads],
        [tr('Tempo medio di seed'), durationText(details.average_seed_seconds)], [tr('Tempo totale di seed'), durationText(details.total_seed_seconds)],
        [tr('Ultimo successo'), timestampText(tracker.last_success_at)], [tr('Ultimo tentativo'), timestampText(tracker.last_sync)]
    ]);
    $('#detail-status').textContent = tracker.sync_error ? tracker.sync_error : (history.length ? '' : tr('Nessun campione registrato.'));
    $('#detail-history').replaceChildren(...history.map((point) => {
        const row = element('tr');
        cell(row, tr('Data'), timestampText(point.recorded_at));
        cell(row, tr('Origine'), point.source === 'sync' ? tr('Sincronizzazione') : tr('Manuale'));
        cell(row, 'Upload', byteText(point.uploaded));
        cell(row, 'Download', byteText(point.downloaded));
        cell(row, 'Ratio', ratioText(trackerRatio(point)));
        return row;
    }));
}

const torrentStates = {
    uploading: tr('In seed'), stalledUP: tr('Seed in attesa'), queuedUP: tr('Seed in coda'), forcedUP: tr('Seed forzato'),
    downloading: tr('In download'), stalledDL: tr('Download in attesa'), queuedDL: tr('Download in coda'), forcedDL: tr('Download forzato'),
    checkingUP: tr('Verifica'), checkingDL: tr('Verifica'), moving: tr('Spostamento'), metaDL: tr('Metadati'), error: tr('Errore'),
    missingFiles: tr('File mancanti'), stoppedUP: tr('Fermo'), stoppedDL: tr('Fermo'), pausedUP: tr('In pausa'), pausedDL: tr('In pausa')
};

function speedText(value) {
    return value == null ? dash : byteText(value) + '/s';
}

let torrentList = [];
let torrentTrackerLabels = new Map();
let torrentPage = 1;
let torrentSort = { key: 'name', direction: 'asc' };
const torrentPageSize = 500;
const torrentPreferenceKey = 'beagletrack.seedbox.torrents';

function torrentStateLabel(state) {
    return Object.hasOwn(torrentStates, state) ? torrentStates[state] : state;
}

function torrentTrackerLabel(torrent) {
    return (torrent.tracker_ids ?? []).map(id => torrentTrackerLabels.get(id)).filter(Boolean).join(', ');
}

function renderTorrentRows(torrents, showTracker) {
    $('#torrent-rows').replaceChildren(...torrents.map((torrent) => {
        const row = element('tr');
        cell(row, tr('Nome'), torrent.name, 'torrent-name');
        if (showTracker) cell(row, 'Tracker', torrentTrackerLabel(torrent) || dash);
        cell(row, tr('Stato'), torrentStateLabel(torrent.state));
        cell(row, tr('Completato'), torrent.progress == null ? dash : Math.round(torrent.progress * 100) + '%');
        cell(row, tr('Dimensione'), byteText(torrent.size));
        cell(row, 'Upload/s', speedText(torrent.upload_speed));
        cell(row, 'Download/s', speedText(torrent.download_speed));
        cell(row, 'Ratio', ratioText(torrent.ratio));
        return row;
    }));
}

function renderSeedboxTorrents() {
    const tracker = $('#torrent-tracker').value;
    const { key: sort, direction } = torrentSort;
    const search = $('#torrent-search').value.trim().toLocaleLowerCase(locale);
    try { localStorage.setItem(torrentPreferenceKey, JSON.stringify({ tracker, sort, direction })); } catch {}
    const filtered = torrentList.filter(torrent => {
        const ids = torrent.tracker_ids ?? [];
        return (!search || torrent.name.toLocaleLowerCase(locale).includes(search))
            && (!tracker || (tracker === 'unmatched' ? ids.length === 0 : ids.includes(Number(tracker))));
    });
    const value = (torrent) => sort === 'tracker' ? torrentTrackerLabel(torrent)
        : sort === 'state' ? torrentStateLabel(torrent.state) : torrent[sort];
    filtered.sort((left, right) => {
        const a = value(left);
        const b = value(right);
        if (a == null || b == null) return Number(a == null) - Number(b == null);
        const comparison = typeof a === 'number' && typeof b === 'number' ? a - b : collator.compare(a, b);
        return (direction === 'desc' ? -comparison : comparison) || collator.compare(left.name, right.name);
    });
    const pages = Math.max(1, Math.ceil(filtered.length / torrentPageSize));
    torrentPage = Math.min(torrentPage, pages);
    const offset = (torrentPage - 1) * torrentPageSize;
    const visible = filtered.slice(offset, offset + torrentPageSize);
    $('#torrent-table').hidden = false;
    $('#torrent-pages').hidden = pages <= 1;
    $('#torrent-previous').disabled = torrentPage === 1;
    $('#torrent-next').disabled = torrentPage === pages;
    $('#torrent-page').textContent = tr('Pagina {current} di {total}', { current: torrentPage, total: pages });
    $('#torrent-status').textContent = visible.length ? tr('Torrent mostrati: {shown} di {total}.', { shown: visible.length, total: filtered.length })
        : tr('Nessun torrent corrispondente.');
    renderTorrentRows(visible, true);
}

function setupTorrentTable() {
    let preferences = {};
    try { preferences = JSON.parse(localStorage.getItem(torrentPreferenceKey) || '{}') ?? {}; } catch {}
    const refresh = () => {
        torrentPage = 1;
        renderSeedboxTorrents();
    };
    const columns = [...document.querySelectorAll('[data-torrent-sort]')];
    if (columns.some(button => button.dataset.torrentSort === preferences.sort)) {
        torrentSort = { key: preferences.sort, direction: preferences.direction === 'desc' ? 'desc' : 'asc' };
    }
    const updateArrows = () => {
        for (const button of columns) {
            const heading = button.closest('th');
            const arrow = button.querySelector('.torrent-arrow');
            if (button.dataset.torrentSort === torrentSort.key) {
                const ascending = torrentSort.direction === 'asc';
                heading.setAttribute('aria-sort', ascending ? 'ascending' : 'descending');
                arrow.textContent = ascending ? '↑' : '↓';
            } else {
                heading.removeAttribute('aria-sort');
                arrow.replaceChildren(icon('arrow-up-down'));
            }
        }
    };
    for (const button of columns) {
        button.addEventListener('click', () => {
            const key = button.dataset.torrentSort;
            torrentSort = { key, direction: key === torrentSort.key && torrentSort.direction === 'asc' ? 'desc' : 'asc' };
            updateArrows();
            refresh();
        });
    }
    updateArrows();
    $('#torrent-tracker').dataset.saved = preferences.tracker ?? '';
    $('#torrent-search').addEventListener('input', refresh);
    $('#torrent-tracker').addEventListener('change', refresh);
    $('#torrent-previous').addEventListener('click', () => { torrentPage--; renderSeedboxTorrents(); });
    $('#torrent-next').addEventListener('click', () => { torrentPage++; renderSeedboxTorrents(); });
}

function startSeedboxCard() {
    const card = $('#seedbox-card');
    const status = $('#seedbox-card-status');
    let pending = false;
    const show = (state, label, data = {}) => {
        card.dataset.state = state;
        if (status.textContent !== label) status.textContent = label;
        $('#seedbox-card-download').textContent = speedText(data.download_speed);
        $('#seedbox-card-upload').textContent = speedText(data.upload_speed);
    };
    const refresh = async () => {
        if (document.hidden || pending) return;
        pending = true;
        try {
            const data = await api('seedbox-summary');
            if (data.configured) show('online', 'Online', data);
            else show('unconfigured', tr('Da configurare'));
        } catch (error) {
            if (error.status !== 429 || !card.dataset.state) show('unavailable', tr('Non disponibile'));
        } finally {
            pending = false;
        }
    };
    refresh();
    setInterval(refresh, 30_000);
    document.addEventListener('visibilitychange', refresh);
}

async function loadTorrents(id) {
    const button = $('#load-torrents');
    const status = $('#torrent-status');
    const overview = $('#seedbox-overview');
    const configure = $('#configure-seedbox');
    button.disabled = true;
    status.textContent = tr('Caricamento…');
    try {
        const data = await api(id == null ? 'seedbox' : 'tracker-seedbox', { id, params: overview ? { view: 'torrents' } : {} });
        configure.hidden = data.configured;
        if (overview) overview.hidden = !data.configured;
        if (overview) $('#torrent-search').hidden = !data.configured;
        $('#torrent-table').hidden = !data.configured || !data.torrents.length;
        if (!data.configured) {
            if (overview) $('#torrent-pages').hidden = true;
            status.textContent = tr('Collega un client torrent in Impostazioni per vedere i torrent.');
            return;
        }
        status.textContent = data.totals.total === 0 ? tr('Nessun torrent corrispondente.')
            : tr('Torrent mostrati: {shown} di {total}.', { shown: data.torrents.length, total: data.totals.total });
        if (overview) {
            const values = [
                ['total', data.totals.total], ['seeding', data.totals.seeding], ['downloading', data.totals.downloading],
                ['errors', data.totals.errors], ['upload-speed', speedText(data.state.up_info_speed)],
                ['download-speed', speedText(data.state.dl_info_speed)], ['upload-session', byteText(data.state.up_info_data)],
                ['download-session', byteText(data.state.dl_info_data)], ['free-space', byteText(data.state.free_space_on_disk)]
            ];
            for (const [key, value] of values) $('#seedbox-' + key).textContent = value ?? dash;
        }
        if (overview) {
            const select = $('#torrent-tracker');
            const selected = select.dataset.saved ?? select.value;
            delete select.dataset.saved;
            torrentList = data.torrents;
            torrentTrackerLabels = new Map((data.trackers ?? []).map(tracker => [tracker.id, tracker.name]));
            for (const option of Array.from(select.options).slice(2)) option.remove();
            for (const [trackerId, name] of torrentTrackerLabels) select.add(new Option(name, trackerId));
            select.value = Array.from(select.options).some(option => option.value === selected) ? selected : '';
            renderSeedboxTorrents();
        } else {
            renderTorrentRows(data.torrents, false);
        }
    } catch (error) {
        status.textContent = error.message;
        $('#torrent-table').hidden = true;
        if (overview) {
            overview.hidden = true;
            $('#torrent-search').hidden = true;
            $('#torrent-pages').hidden = true;
        }
    } finally {
        button.disabled = false;
    }
}

const seedboxClients = {
    qbittorrent: [tr('Chiave API'), tr('Usa una chiave API di qBittorrent 5.2 o successiva.'), '8080'],
    transmission: [tr('Password RPC'), tr('Usa l’indirizzo di Transmission. Compila le credenziali solo se l’autenticazione RPC è attiva.'), '9091'],
    deluge: [tr('Password della WebUI'), tr('Usa la password della WebUI Deluge già collegata al demone.'), '8112'],
};

function updateSeedboxClientFields(form) {
    const { client, origin, username, api_key: key } = form.elements;
    const [label, info, port] = seedboxClients[client.value];
    const sameConnection = client.value === form.dataset.savedClient && origin.value.trim() === form.dataset.savedOrigin
        && (client.value !== 'transmission' || username.value.trim() === form.dataset.savedUsername);
    const hasConfiguration = Boolean(form.dataset.savedOrigin);
    const transmission = client.value === 'transmission';
    $('#seedbox-client-info').textContent = info;
    $('#seedbox-secret-label').textContent = label;
    $('#seedbox-username').hidden = !transmission;
    username.disabled = !transmission;
    origin.placeholder = 'http://192.168.1.20:' + port;
    key.required = !sameConnection && (!transmission || Boolean(username.value.trim()));
    $('#seedbox-key-hint').hidden = !hasConfiguration || !sameConnection || (transmission && !username.value.trim());
}

function showSeedboxConfig(config) {
    const form = $('#seedbox-settings');
    form.elements.client.value = config.client;
    form.elements.origin.value = config.origin ?? '';
    form.elements.username.value = config.username ?? '';
    form.elements.api_key.value = '';
    form.dataset.savedClient = config.client;
    form.dataset.savedOrigin = config.origin ?? '';
    form.dataset.savedUsername = config.username ?? '';
    $('#disconnect-seedbox').hidden = !config.origin;
    updateSeedboxClientFields(form);
}

async function updateSeedbox(form, payload) {
    const buttons = form.querySelectorAll('button');
    const status = $('#seedbox-config-status');
    buttons.forEach((button) => { button.disabled = true; });
    status.hidden = true;
    try {
        showSeedboxConfig(await api('seedbox-config', { data: payload }));
        status.textContent = payload.remove ? tr('SeedBox scollegata.') : tr('Configurazione salvata.');
    } catch (error) {
        status.textContent = error.message;
    } finally {
        status.hidden = false;
        buttons.forEach((button) => { button.disabled = false; });
    }
}

function startSeedboxSettings() {
    const form = $('#seedbox-settings');
    updateSeedboxClientFields(form);
    form.elements.client.addEventListener('change', () => {
        form.elements.api_key.value = '';
        updateSeedboxClientFields(form);
    });
    form.elements.origin.addEventListener('input', () => updateSeedboxClientFields(form));
    form.elements.username.addEventListener('input', () => updateSeedboxClientFields(form));
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        updateSeedbox(form, Object.fromEntries(new FormData(form)));
    });
    $('#disconnect-seedbox').addEventListener('click', () => updateSeedbox(form, { remove: true }));
    form.querySelectorAll('button').forEach(button => { button.disabled = false; });
}

function settingsHaveDrafts() {
    const form = $('#seedbox-settings');
    const { client, origin, username, api_key: key } = form.elements;
    return client.value !== form.dataset.savedClient || origin.value.trim() !== form.dataset.savedOrigin
        || (!username.disabled && username.value.trim() !== form.dataset.savedUsername) || key.value !== ''
        || form.querySelector('button[type=submit]').disabled
        || $('#import-file').files.length > 0
        || $('#theme-form').elements.theme.value !== document.documentElement.dataset.theme;
}

function startAppearanceSettings() {
    const themeForm = $('#theme-form');
    themeForm.addEventListener('submit', async event => {
        event.preventDefault();
        const status = $('#theme-status');
        const select = themeForm.elements.theme;
        const button = themeForm.querySelector('button');
        const value = select.value;
        button.disabled = true;
        select.disabled = true;
        try {
            const { theme } = await api('theme', { data: { theme: value } });
            document.documentElement.dataset.theme = theme;
            $('#light-theme').media = { dark: 'not all', light: 'all', system: '(prefers-color-scheme: light)' }[theme];
            $('meta[name=color-scheme]').content = theme === 'system' ? 'light dark' : theme;
            status.textContent = tr('Tema salvato.');
        } catch (error) {
            status.textContent = error.message;
        } finally {
            select.disabled = false;
            button.disabled = false;
            status.hidden = false;
        }
    });

    const languageForm = $('#language-form');
    languageForm.addEventListener('submit', async event => {
        event.preventDefault();
        const status = $('#language-status');
        const select = languageForm.elements.language;
        const button = languageForm.querySelector('button');
        const language = select.value;
        button.disabled = true;
        select.disabled = true;
        try {
            await api('language', { data: { language } });
            if (!settingsHaveDrafts()) {
                location.reload();
                return;
            }
            status.textContent = tr('Lingua salvata. Potrai ricaricare la pagina dopo aver salvato le altre modifiche.');
        } catch (error) {
            status.textContent = error.message;
        } finally {
            select.disabled = false;
            button.disabled = false;
            status.hidden = false;
        }
    });
}

function startNews() {
    const items = $('#news-items');
    const status = $('#news-status');
    const more = $('#news-more');
    const newsDate = new Intl.DateTimeFormat('en', { dateStyle: 'medium' });
    const observer = new IntersectionObserver(entries => {
        if (entries.some(entry => entry.isIntersecting)) load();
    }, { rootMargin: '0px 0px 180px' });
    let before = null;
    let loading = false;
    let finished = false;

    async function load() {
        if (loading || finished) return;
        loading = true;
        observer.unobserve(more);
        more.hidden = true;
        status.textContent = 'Loading…';
        try {
            const data = await api('news', { params: before === null ? {} : { before } });
            for (const story of data.items) {
                const article = element('article', 'panel news-article');
                const published = element('time', '', newsDate.format(new Date(story.published_at)));
                published.dateTime = story.published_at;
                article.append(published, element('h2', '', story.title), element('p', '', story.body));
                items.append(article);
            }
            before = data.next;
            finished = before === null;
            more.textContent = 'Load more news';
            more.hidden = finished;
            status.textContent = items.childElementCount ? '' : 'No news has been published.';
            if (!finished) observer.observe(more);
        } catch {
            status.textContent = 'News is temporarily unavailable.';
            more.textContent = 'Try again';
            more.hidden = false;
        } finally {
            loading = false;
        }
    }

    more.addEventListener('click', load);
    load();
}

async function start() {
    setInterval(refreshDueTrackers, 60_000);
    document.addEventListener('visibilitychange', refreshDueTrackers);
    if (page === 'dashboard') startSeedboxCard();
    if (page === 'search') return;
    if (page === 'news') {
        startNews();
        return;
    }
    if (page === 'tracker' || page === 'seedbox') {
        const id = page === 'tracker' ? new URLSearchParams(location.search).get('id') : null;
        $('#load-torrents').addEventListener('click', () => loadTorrents(id));
        if (page === 'tracker') await startTrackerDetail(id);
        else setupTorrentTable();
        await loadTorrents(id);
        return;
    }
    if (page === 'settings') {
        $('#import-form').addEventListener('submit', submitImport);
        startSeedboxSettings();
        startAppearanceSettings();
        return;
    }
    try {
        trackers = await api('trackers');
    } catch (error) {
        notify(error.message, true);
        if ($('#tracker-rows')) $('#tracker-rows .empty').textContent = tr('Caricamento dei tracker fallito.');
        if ($('#history-empty')) $('#history-empty').textContent = tr('Caricamento dei tracker fallito.');
        return;
    }
    if (page === 'statistics') {
        const select = $('#history-tracker');
        for (const tracker of trackers) select.add(new Option(trackerName(tracker), tracker.id));
        select.addEventListener('change', loadHistory);
        if (document.documentElement.dataset.theme === 'system') {
            matchMedia('(prefers-color-scheme: light)').addEventListener('change', loadHistory);
        }
        await loadHistory();
        return;
    }
    $('#search').addEventListener('input', renderRows);
    $('#state-filter').addEventListener('change', renderRows);
    document.querySelectorAll('.sort').forEach((button) => button.addEventListener('click', () => {
        const key = button.dataset.sort;
        sort = { key, direction: sort.key === key ? -sort.direction : 1 };
        renderRows();
    }));
    document.querySelectorAll('.refresh-all').forEach((button) => button.addEventListener('click', refreshAll));
    $('#add-tracker').addEventListener('click', openAddTracker);
    $('#add-first-tracker').addEventListener('click', openAddTracker);
    $('#close-tracker').addEventListener('click', () => $('#tracker-dialog').close());
    $('#cancel-tracker').addEventListener('click', () => $('#tracker-dialog').close());
    $('#tracker-preset').addEventListener('change', applyTrackerPreset);
    $('#refresh-tracker-catalog').addEventListener('click', () => refreshTrackerCatalog().catch(error => notify(error.message,true)));
    $('#import-recipe').addEventListener('click', () => $('#recipe-file').click());
    $('#recipe-file').addEventListener('change', event => importRecipeFile(event).catch(error => notify(error.message,true)));
    $('#sync-with-credentials').addEventListener('click', () => syncWithEnteredCredentials().catch(error => notify(error.message,true)));
    $('#change-tracker-preset').addEventListener('click', () => openTracker());
    $('#adopt-preset').addEventListener('click', adoptPublishedPreset);
    $('#tracker-form').addEventListener('input', () => { $('#connection-result').hidden = true; });
    $('#test-connection').addEventListener('click', testConnection);
    $('#tracker-form').elements.endpoint.addEventListener('input', updateConnectorFields);
    $('#tracker-form').elements.auth.addEventListener('change', updateConnectorFields);
    $('#tracker-form').addEventListener('submit', submitTracker);
    $('#cancel-delete').addEventListener('click', () => $('#delete-dialog').close());
    $('#delete-form').addEventListener('submit', submitDelete);
    renderRows();
    refreshAvailability();
    setInterval(refreshAvailability, 60_000);
    document.addEventListener('visibilitychange', refreshAvailability);
}

start().catch((error) => notify(error.message, true));
