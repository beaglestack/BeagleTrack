<?php
function html(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function icon(string $name, string $class = ''): string
{
    return '<svg class="icon ' . $class . '" aria-hidden="true"><use href="' . html(appUrl('assets/icons.svg#' . $name)) . '"></use></svg>';
}

$pages = [
    'dashboard' => ['Dashboard', 'house', 'Panoramica dei tracker e dello stato di sincronizzazione delle ratio.'],
    'statistics' => ['Statistiche', 'chart-no-axes-combined', 'Consulta lo storico delle statistiche dei tuoi tracker.'],
    'seedbox' => ['SeedBox', 'database', 'Attività e trasferimenti del client torrent.'],
    'search' => ['Ricerca', 'search', ''],
    'news' => ['News', 'newspaper', ''],
    'settings' => ['Impostazioni', 'settings', 'Gestisci la SeedBox e i dati dei tracker.'],
];
$page = $_GET['page'] ?? 'dashboard';
if ($page === 'trackers') $page = 'dashboard';
if (!is_string($page) || (!isset($pages[$page]) && $page !== 'tracker')) {
    $page = 'dashboard';
}
[$title, $pageIcon, $subtitle] = $pages[$page] ?? ['Dettaglio tracker', 'layers', 'Statistiche dell’account e attività locale.'];
$csrf = $_SESSION['csrf'] ?? '';
$theme ??= 'dark';
?>
<!doctype html>
<html lang="<?= html(currentLanguage()) ?>" data-theme="<?= html($theme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="<?= match ($theme) { 'light' => 'light', 'system' => 'light dark', default => 'dark' } ?>">
    <meta name="csrf-token" content="<?= html($csrf) ?>">
    <title><?= html($admin && $page === 'news' ? $title : tr($admin ? $title : 'Accesso')) ?> · BeagleTrack</title>
    <link rel="icon" href="<?= html(appUrl('assets/beagle.svg')) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= html(appUrl('assets/style.css')) ?>?v=<?= (int) filemtime(__DIR__ . '/../public/assets/style.css') ?>">
    <link id="light-theme" rel="stylesheet" href="<?= html(appUrl('assets/light.css')) ?>?v=<?= (int) filemtime(__DIR__ . '/../public/assets/light.css') ?>"
        media="<?= match ($theme) { 'light' => 'all', 'system' => '(prefers-color-scheme: light)', default => 'not all' } ?>">
    <?php if ($admin && $page === 'statistics'): ?>
        <script defer src="<?= html(appUrl('assets/chart.umd.min.js')) ?>"></script>
    <?php endif; ?>
    <?php if ($admin): ?><script defer src="<?= html(appUrl('assets/app.js')) ?>?v=<?= (int) filemtime(__DIR__ . '/../public/assets/app.js') ?>"></script><?php endif; ?>
    <?php if (!$initialized): ?><script defer src="<?= html(appUrl('assets/setup.js')) ?>"></script><?php endif; ?>
</head>
<body data-page="<?= html($page) ?>" data-base="<?= html(appUrl()) ?>" data-messages="<?= html(json_encode(languageMessages(), JSON_THROW_ON_ERROR)) ?>">
<?php if (!$admin): ?>
<main class="auth">
    <section class="panel auth-card">
        <div class="brand"><img src="<?= html(appUrl('assets/beagle.svg')) ?>" alt=""><div><strong>BeagleTrack</strong><span>Tracker Manager</span></div></div>
        <?php if ($initialized): ?>
            <h1><?= html(tr('Accedi a BeagleTrack')) ?></h1>
            <?php if ($error): ?><p class="form-error" role="alert"><?= html($error) ?></p><?php endif; ?>
            <?php if (($_GET['setup'] ?? null) === 'complete'): ?>
                <p class="notice" role="status"><?= html(tr('Configurazione completata. Accedi per aprire la dashboard.')) ?></p>
            <?php endif; ?>
            <form id="login-form" method="post" action="<?= html(appUrl()) ?>">
                <input type="hidden" name="csrf" value="<?= html($csrf) ?>">
                <input type="hidden" name="action" value="login">
                <label><?= html(tr('Nome utente')) ?><input name="username" autocomplete="username" maxlength="64" required></label>
                <label>Password<input name="password" type="password" autocomplete="current-password" maxlength="1024" required></label>
                <button class="button primary" type="submit"><?= icon('log-in') ?> <?= html(tr('Accedi')) ?></button>
            </form>
        <?php else: ?>
            <h1><?= html(tr('Configurazione iniziale')) ?></h1>
            <p><?= html(tr('Benvenuto in BeagleTrack')) ?></p>
            <ul class="setup-requirements">
                <?php foreach (['version'=>'PHP 8.3 o successivo', 'extensions'=>'Estensioni PHP richieste', 'storage'=>'Archivio privato e scrivibile'] as $check => $label): ?>
                    <li><?= html(tr($label)) ?> <strong><?= html(tr($installation[$check] ? 'Pronto' : 'Da configurare')) ?></strong></li>
                <?php endforeach; ?>
            </ul>
            <?php if ($error): ?><p class="form-error" role="alert"><?= html($error) ?></p><?php endif; ?>
            <?php if ($db !== null && !in_array(false, $installation, true) && http_response_code() !== 500): ?>
                <form id="setup-form" method="post" action="<?= html(appUrl()) ?>" data-password-mismatch="<?= html(tr('Le password non coincidono.')) ?>">
                    <input type="hidden" name="csrf" value="<?= html($csrf) ?>">
                    <input type="hidden" name="action" value="setup">
                    <label><?= html(tr('Nome utente')) ?><input name="username" autocomplete="username" maxlength="64" required></label>
                    <label>Password<input name="password" type="password" autocomplete="new-password" minlength="8" maxlength="1024" required></label>
                    <label><?= html(tr('Conferma password')) ?><input name="password_confirmation" type="password" autocomplete="new-password" minlength="8" maxlength="1024" required></label>
                    <button class="button" type="button" id="toggle-setup-password" aria-pressed="false" hidden><?= html(tr('Mostra password')) ?></button>
                    <button class="button primary" type="submit"><?= icon('check') ?> <?= html(tr('Crea amministratore')) ?></button>
                </form>

            <?php else: ?>
                <p><?= html(tr('Verifica i requisiti e configura una directory scrivibile fuori dalla document root prima di continuare.')) ?></p>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</main>
<?php else: ?>
<a class="skip" href="#main"><?= html(tr('Vai al contenuto')) ?></a>
<aside class="sidebar">
    <a class="brand" href="https://www.beaglestack.com/progetto.php?slug=beagletrack"><img src="<?= html(appUrl('assets/beagle.svg')) ?>" alt=""><div><strong>BeagleTrack</strong><span>Tracker Manager</span></div></a>
    <nav aria-label="<?= html(tr('Navigazione principale')) ?>">
        <?php foreach ($pages as $key => [$label, $navIcon]): ?>
            <a href="<?= html(appUrl($key === 'dashboard' ? '' : '?page=' . $key)) ?>" <?= $page === $key || ($page === 'tracker' && $key === 'dashboard') ? 'aria-current="page"' : '' ?>>
                <?= icon($navIcon) ?><span><?= html($key === 'news' ? $label : tr($label)) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
    <footer class="version" lang="en">
        <a href="https://github.com/beaglestack/BeagleTrack" aria-label="BeagleTrack <?= html(BEAGLETRACK_VERSION) ?> on GitHub"><?= html(BEAGLETRACK_VERSION) ?></a>
        <span aria-hidden="true">·</span>
        <a href="https://www.beaglestack.com/progetto.php?slug=beagletrack">A BeagleStack Project</a>
    </footer>
</aside>
<main id="main" class="main">
    <header class="top">
        <div class="page-title">
            <?= icon($page === 'dashboard' ? 'chart-column-increasing' : $pageIcon) ?>
            <div><h1><?= html($page === 'news' ? $title : tr($title)) ?></h1><?php if ($subtitle !== ''): ?><p><?= html(tr($subtitle)) ?></p><?php endif; ?></div>
        </div>
        <div class="top-actions">
            <?php if ($page === 'dashboard'): ?>
            <div class="sync-banner">
                <?= icon('timer', 'sync-clock') ?>
                <div><strong id="sync-headline"><?= html(tr('Nessun aggiornamento')) ?></strong><span id="sync-last"><?= html(tr('Ultimo aggiornamento: —')) ?></span></div>
                <button class="square refresh-all" type="button" aria-label="<?= html(tr('Aggiorna tutti i tracker')) ?>" title="<?= html(tr('Aggiorna tutti i tracker')) ?>"><?= icon('refresh-cw') ?></button>
            </div>
            <?php endif; ?>
            <details class="account">
                <summary><span class="avatar"><?= icon('user-round') ?></span><strong><?= html($admin) ?></strong><?= icon('chevron-down') ?></summary>
                <form method="post" action="<?= html(appUrl()) ?>">
                    <input type="hidden" name="csrf" value="<?= html($csrf) ?>">
                    <button class="button" type="submit" name="action" value="logout"><?= icon('log-out') ?> <?= html(tr('Esci')) ?></button>
                </form>
            </details>
        </div>
    </header>
    <p id="notice" class="notice" role="status" hidden></p>
    <?php if ($error): ?><p class="notice" role="alert"><?= html($error) ?></p><?php endif; ?>
    <?php if ($page === 'dashboard'): ?>
        <section class="metrics" aria-label="<?= html(tr('Riepilogo')) ?>">
            <article class="panel metric seedbox-card" id="seedbox-card">
                <div class="tile blue"><?= icon('database') ?></div>
                <div class="seedbox-card-body">
                    <a class="seedbox-card-title" href="<?= html(appUrl('?page=seedbox')) ?>">SeedBox</a>
                    <p class="seedbox-card-status" id="seedbox-card-status" role="status"><?= html(tr('Verifica in corso…')) ?></p>
                    <dl class="seedbox-card-speeds">
                        <div><dt>Download</dt><dd id="seedbox-card-download">—</dd></div>
                        <div><dt>Upload</dt><dd id="seedbox-card-upload">—</dd></div>
                    </dl>
                </div>
            </article>
            <?php foreach ([
                ['active', 'layers', 'Tracker attivi', 'mint', 'green'],
                ['average', 'sliders-horizontal', 'Ratio media', 'purple', 'cyan'],
                ['uploaded', 'upload', 'Upload totale', 'blue', 'cyan'],
                ['downloaded', 'download', 'Download totale', 'blue', 'white'],
                ['global', 'infinity', 'Ratio globale', 'purple', 'green'],
            ] as [$key, $metricIcon, $label, $back, $color]): ?>
                <article class="panel metric">
                    <div class="tile <?= $back ?>"><?= icon($metricIcon) ?></div>
                    <div><span><?= html(tr($label)) ?></span><strong class="<?= $color ?>" id="metric-<?= $key ?>">—</strong>
                    <?php if ($key === 'active'): ?><small id="metric-count"></small><?php endif; ?></div>
                </article>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
    <?php if ($page === 'dashboard'): ?>
        <section class="panel tracker-panel" aria-labelledby="tracker-heading">
            <div class="toolbar">
                <h2 id="tracker-heading"><?= icon('layers') ?> <?= html(tr('I miei tracker')) ?></h2>
                <div class="filters" id="tracker-filters">
                    <label class="search"><?= icon('search') ?><input type="search" id="search" aria-label="<?= html(tr('Cerca tracker')) ?>" placeholder="<?= html(tr('Cerca tracker…')) ?>"></label>
                    <label class="select-wrap"><select id="state-filter" aria-label="<?= html(tr('Filtra per stato')) ?>"><option value=""><?= html(tr('Tutti gli stati')) ?></option>
                    <option value="online"><?= html(tr('Online')) ?></option><option value="offline"><?= html(tr('Offline')) ?></option>
                    <option value="missing"><?= html(tr('Stato non disponibile')) ?></option>
                    </select><?= icon('chevron-down') ?></label>
                    <button class="button primary" id="add-tracker" type="button"><?= icon('plus') ?><span><?= html(tr('Aggiungi tracker')) ?></span></button>
                    <button class="square refresh-all turquoise" type="button" aria-label="<?= html(tr('Aggiorna tutti i tracker')) ?>" title="<?= html(tr('Aggiorna tutti i tracker')) ?>"><?= icon('refresh-cw') ?></button>
                </div>
            </div>
            <div class="table-wrap" id="tracker-table">
                <table>
                    <colgroup><col><col><col><col><col><col><col><col><col></colgroup>
                    <thead><tr>
                        <?php foreach (['name'=>'Tracker', 'category'=>'Categoria', 'availability'=>'Stato',
                            'ratio'=>'Ratio', 'uploaded'=>'Upload', 'downloaded'=>'Download', 'unread_pm_count'=>'MP', 'last_sync'=>'Sync'] as $key => $label): ?>
                            <th scope="col"><button type="button" class="sort" data-sort="<?= $key ?>"><?= html(tr($label)) ?><?= icon('arrow-up-down') ?></button></th>
                        <?php endforeach; ?>
                        <th scope="col"><?= html(tr('Azioni')) ?></th>
                    </tr></thead>
                    <tbody id="tracker-rows"><tr><td class="empty" colspan="9"><?= html(tr('Caricamento…')) ?></td></tr></tbody>
                </table>
            </div>
            <div class="first-tracker" id="first-tracker" hidden>
                <div class="first-tracker-icon"><?= icon('layers') ?></div>
                <h3><?= html(tr('Benvenuto in BeagleTrack')) ?></h3>
                <p><?= html(tr('Aggiungi il tuo primo tracker per vedere ratio, trasferimenti e statistiche in un unico posto.')) ?></p>
                <button class="button primary" id="add-first-tracker" type="button"><?= icon('plus') ?> <?= html(tr('Aggiungi il primo tracker')) ?></button>
            </div>
        </section>
        <?php require __DIR__ . '/tracker-form.php'; ?>
    <?php elseif ($page === 'tracker' || $page === 'seedbox'): ?>
        <?php require __DIR__ . '/account-pages.php'; ?>
    <?php elseif ($page === 'statistics'): ?>
        <section class="panel section-panel" aria-labelledby="history-heading">
            <div class="section-header"><h2 id="history-heading"><?= icon('chart-no-axes-combined') ?> <?= html(tr('Storico per tracker')) ?></h2>
            <label class="select-wrap"><select id="history-tracker" aria-label="<?= html(tr('Scegli il tracker')) ?>"></select><?= icon('chevron-down') ?></label></div>
            <p id="history-empty"><?= html(tr('Caricamento…')) ?></p>
            <div id="charts" hidden>
                <h3><?= html(tr('Upload e download (GiB)')) ?></h3><div class="chart"><canvas id="volume-chart" aria-label="<?= html(tr('Storico upload e download')) ?>" role="img"></canvas></div>
                <h3>Ratio</h3><div class="chart"><canvas id="ratio-chart" aria-label="<?= html(tr('Storico ratio')) ?>" role="img"></canvas></div>
                <div class="table-wrap history-table"><table><thead><tr><th><?= html(tr('Data')) ?></th><th><?= html(tr('Origine')) ?></th><th>Upload</th><th>Download</th><th>Ratio</th><th>Bonus</th><th>Seed</th><th><?= html(tr('Download attivi')) ?></th><th>Hit &amp; Run</th></tr></thead><tbody id="history-rows"></tbody></table></div>
            </div>
        </section>
    <?php elseif ($page === 'search'): ?>
        <section class="panel coming-soon" aria-labelledby="coming-soon-title">
            <div class="coming-soon-icon"><?= icon('search') ?></div>
            <h2 id="coming-soon-title">Coming soon</h2>
        </section>
    <?php elseif ($page === 'news'): ?>
        <section class="news-feed" lang="en" aria-label="News">
            <div id="news-items"></div>
            <p id="news-status" class="news-status" role="status">Loading…</p>
            <button type="button" class="button" id="news-more" hidden>Load more news</button>
        </section>
    <?php else: ?>
        <?php if ($error): ?><p class="form-error" role="alert"><?= html($error) ?></p><?php endif; ?>
        <section class="panel section-panel settings-panel" id="theme-settings" aria-labelledby="theme-heading">
            <h2 id="theme-heading"><?= icon('settings') ?> <?= html(tr('Tema')) ?></h2>
            <form id="theme-form" method="post" action="<?= html(appUrl('?page=settings')) ?>">
                <input type="hidden" name="csrf" value="<?= html($csrf) ?>">
                <input type="hidden" name="action" value="theme">
                <label><?= html(tr('Aspetto dell’interfaccia')) ?><select name="theme">
                    <?php foreach (['light'=>'Chiaro', 'dark'=>'Scuro', 'system'=>'Sistema'] as $value => $label): ?>
                        <option value="<?= $value ?>" <?= $theme === $value ? 'selected' : '' ?>><?= html(tr($label)) ?></option>
                    <?php endforeach; ?>
                </select></label>
                <button class="button primary" type="submit"><?= icon('check') ?> <?= html(tr('Salva tema')) ?></button>
            </form>
            <p id="theme-status" role="status" hidden></p>
        </section>
        <section class="panel section-panel settings-panel" id="language-settings" aria-labelledby="language-heading">
            <h2 id="language-heading"><?= icon('settings') ?> <?= html(tr('Lingua')) ?></h2>
            <form id="language-form" method="post" action="<?= html(appUrl('?page=settings')) ?>">
                <input type="hidden" name="csrf" value="<?= html($csrf) ?>">
                <input type="hidden" name="action" value="language">
                <label><?= html(tr('Lingua dell’interfaccia')) ?><select name="language">
                    <?php foreach (availableLanguages() as $code => $pack): ?>
                        <option value="<?= html($code) ?>" <?= $code === currentLanguage() ? 'selected' : '' ?>><?= html($pack['label']) ?></option>
                    <?php endforeach; ?>
                </select></label>
                <button class="button primary" type="submit"><?= icon('check') ?> <?= html(tr('Salva lingua')) ?></button>
            </form>
            <p id="language-status" role="status" hidden></p>
        </section>
        <?php [, $presetErrors] = trackerPresets($db); if ($presetErrors): ?>
            <div class="notice error" role="status">
                <p><?= html(tr('Alcuni preset tracker non sono stati caricati.')) ?></p>
                <ul><?php foreach ($presetErrors as $presetError): ?><li><?= html($presetError) ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>
        <?php $seedbox = seedboxStatus($db); ?>
        <section class="panel section-panel settings-panel" id="seedbox-connection" aria-labelledby="seedbox-settings-heading">
            <h2 id="seedbox-settings-heading"><?= icon('database') ?> SeedBox</h2>
            <p id="seedbox-client-info"></p>
            <form id="seedbox-settings" method="post" class="seedbox-form" data-saved-client="<?= html($seedbox['client']) ?>"
                data-saved-origin="<?= html($seedbox['origin']) ?>" data-saved-username="<?= html($seedbox['username']) ?>">
                <label><?= html(tr('Client torrent')) ?><select name="client">
                    <option value="qbittorrent" <?= $seedbox['client'] === 'qbittorrent' ? 'selected' : '' ?>>qBittorrent</option>
                    <option value="transmission" <?= $seedbox['client'] === 'transmission' ? 'selected' : '' ?>>Transmission</option>
                    <option value="deluge" <?= $seedbox['client'] === 'deluge' ? 'selected' : '' ?>>Deluge</option>
                </select></label>
                <label><?= html(tr('Indirizzo della WebUI')) ?><input name="origin" type="url" value="<?= html($seedbox['origin']) ?>" placeholder="http://192.168.1.20:8080" required></label>
                <label id="seedbox-username" <?= $seedbox['client'] !== 'transmission' ? 'hidden' : '' ?>><?= html(tr('Nome utente RPC')) ?><input name="username" value="<?= html($seedbox['username']) ?>" maxlength="100" autocomplete="off"></label>
                <label><span id="seedbox-secret-label"><?= html(tr('Chiave API')) ?></span><input name="api_key" type="password" maxlength="1024" autocomplete="new-password">
                    <small id="seedbox-key-hint" <?= !$seedbox['origin'] || ($seedbox['client'] === 'transmission' && !$seedbox['username']) ? 'hidden' : '' ?>><?= html(tr('Credenziale già salvata. Lascia vuoto per mantenerla.')) ?></small>
                </label>
                <div class="seedbox-actions"><button class="button primary" type="submit" disabled><?= html(tr('Salva SeedBox')) ?></button>
                    <button class="button" type="button" id="disconnect-seedbox" disabled <?= !$seedbox['origin'] ? 'hidden' : '' ?>><?= html(tr('Scollega')) ?></button></div>
            </form>
            <p id="seedbox-config-status" role="status" hidden></p>
        </section>
        <section class="panel section-panel settings-panel" aria-labelledby="data-heading">
            <h2 id="data-heading"><?= icon('database') ?> <?= html(tr('Importazione ed esportazione')) ?></h2>
            <p><?= html(tr('Il JSON esporta i tracker, la configurazione dei connettori e lo storico. Le credenziali, la SeedBox e la lingua restano fuori.')) ?></p>
            <a class="button" href="<?= html(appUrl('?api=export')) ?>" download><?= icon('download') ?> <?= html(tr('Esporta JSON')) ?></a>
            <form id="import-form">
                <label for="import-file">File JSON BeagleTrack<input type="file" id="import-file" accept=".json,application/json" required></label>
                <p><?= html(tr('L’importazione aggiorna i tracker con lo stesso nome e acronimo.')) ?></p>
                <button class="button primary" type="submit"><?= icon('upload') ?> <?= html(tr('Importa JSON')) ?></button>
            </form>
        </section>
    <?php endif; ?>
    <footer class="app-footer"><a href="https://www.beaglestack.com">Powered By <strong>BeagleStack.com</strong></a></footer>
</main>
<?php endif; ?>
</body>
</html>
