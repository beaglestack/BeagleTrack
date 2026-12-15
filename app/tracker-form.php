<dialog id="tracker-dialog" aria-labelledby="dialog-title">
    <form id="tracker-form">
        <header class="dialog-header"><h2 id="dialog-title"><?= html(tr('Aggiungi tracker')) ?></h2>
            <button type="button" class="square" id="close-tracker" aria-label="<?= html(tr('Chiudi')) ?>"><?= icon('x') ?></button>
        </header>
        <div class="dialog-body">
            <p id="form-error" class="form-error" role="alert" hidden></p>
            <p id="connection-result" class="notice" role="status" hidden></p>
            <label id="tracker-preset-field">
                <?php $catalog = catalogOptions($db); ?>
                <span class="tracker-preset-label"><?= html(tr('Catalogo tracker')) ?> (<span id="tracker-preset-count"><?= count($catalog) ?></span>)</span>
                <select id="tracker-preset" size="8">
                    <option value="" disabled hidden selected><?= html(tr('Scegli un tracker')) ?></option>
                    <option value="custom"><?= html(tr('Tracker personalizzato')) ?></option>
                    <?php foreach ($catalog as $entry): ?>
                        <option value="<?= html($entry['id']) ?>" data-name="<?= html($entry['name']) ?>"
                            data-connector="<?= html($entry['connector']) ?>" data-acronym="<?= html($entry['acronym']) ?>"
                            data-url="<?= html($entry['url']) ?>" data-managed="<?= $entry['managed'] ? '1' : '0' ?>"
                            data-config="<?= html(json_encode($entry['config'], JSON_THROW_ON_ERROR)) ?>"
                            data-credential-usage="<?= html(json_encode($entry['credential_usage'], JSON_THROW_ON_ERROR)) ?>"><?= html($entry['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="button" type="button" id="refresh-tracker-catalog"><?= html(tr('Aggiorna catalogo')) ?></button>
                <button class="button" type="button" id="import-recipe"><?= html(tr('Importa Recipe JSON')) ?></button>
                <input type="file" id="recipe-file" accept=".json,application/json" hidden>
            </label>
            <div id="tracker-editor" hidden>
                <input type="hidden" name="preset_id">
                <input type="hidden" name="recipe_config">
                <div id="selected-tracker" class="section-header" hidden><strong id="selected-tracker-name"></strong>
                    <button class="button" id="change-tracker-preset" type="button"><?= html(tr('Cambia tracker')) ?></button></div>
            <fieldset class="tracker-manual">
                <legend>Account</legend>
                <div class="form-grid">
                    <label><?= html(tr('Nome')) ?><input name="name" maxlength="100" required></label>
                    <label><?= html(tr('Acronimo')) ?><input name="acronym" maxlength="16"></label>
                    <label><?= html(tr('URL del sito')) ?><input name="url" type="url" maxlength="1024"></label>
                    <label><?= html(tr('Categoria')) ?><input name="category" maxlength="80"></label>
                    <label class="full"><?= html(tr('Host announce alternativi')) ?><input name="announce_hosts" maxlength="512" placeholder="announce.example.net"></label>
                    <label><?= html(tr('Stato account')) ?><select name="status"><option value="">—</option>
                        <?php foreach (STATUS_OPTIONS as $key => $label): ?><option value="<?= $key ?>"><?= html(tr($label)) ?></option><?php endforeach; ?>
                    </select></label>
                    <label>Username<input name="username" maxlength="100"></label>
                    <label><?= html(tr('Data di iscrizione')) ?><input name="joined_on" type="date"></label>
                    <label><?= html(tr('Classe utente')) ?><input name="user_class" maxlength="80"></label>
                </div>
            </fieldset>
            <fieldset class="tracker-manual">
                <legend><?= html(tr('Statistiche')) ?></legend>
                <div class="form-grid">
                    <?php foreach (['uploaded'=>'Upload (byte)', 'downloaded'=>'Download (byte)', 'ratio'=>'Ratio', 'bonus'=>'Punti bonus',
                        'seeding'=>'Torrent in seed', 'leeching'=>'Torrent in download', 'hit_run'=>'Hit & Run'] as $key => $label): ?>
                        <label><?= html(tr($label)) ?><input name="<?= $key ?>" type="number" min="0" step="<?= in_array($key, ['ratio','bonus']) ? 'any' : '1' ?>"></label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <fieldset class="tracker-manual">
                <legend><?= html(tr('IRC e note')) ?></legend>
                <div class="form-grid">
                    <label><?= html(tr('Server IRC')) ?><input name="irc_server" maxlength="255"></label>
                    <label><?= html(tr('Porta IRC')) ?><input name="irc_port" type="number" min="1" max="65535"></label>
                    <label><?= html(tr('Canale IRC')) ?><input name="irc_channel" maxlength="80"></label>
                    <label class="full"><?= html(tr('Note')) ?><textarea name="notes" rows="3" maxlength="4000"></textarea></label>
                </div>
            </fieldset>
            <fieldset>
                <legend><?= html(tr('Connettore')) ?></legend>
                <input type="hidden" name="connector" value="manual">
                <p id="mam-help" hidden><?= str_replace('{cookie}', '<code>mam_id</code>', html(tr('Usa il valore di una sessione API dedicata {cookie} secondo le regole del tracker.'))) ?></p>
                <input type="hidden" name="api_profile">
                <label id="catalog-api-username" hidden><?= html(tr('Nome utente del tracker')) ?><input name="api_username" maxlength="100" autocomplete="off"></label>
                <div id="recipe-settings" hidden>
                    <p id="recipe-origin"></p>
                    <button class="button" type="button" id="adopt-preset" hidden><?= html(tr('Usa definizione pubblicata')) ?></button>
                </div>
                <div id="unit3d-settings" hidden>
                    <label><?= html(tr('Origine HTTPS del tracker')) ?><input name="origin" type="url" maxlength="1024"></label>
                    <p><?= str_replace('{endpoint}', '<code>/api/user</code>', html(tr('Il connettore usa {endpoint} e il token API del tracker.'))) ?></p>
                </div>
                <div class="form-grid" id="json-settings" hidden>
                    <label class="full"><?= html(tr('Endpoint HTTPS documentato')) ?><input name="endpoint" type="url" pattern="[Hh][Tt][Tt][Pp][Ss]://.+" maxlength="1024"></label>
                    <p class="full" id="manual-endpoint-help"><?= html(tr('Lascia vuoto per inserire le statistiche a mano.')) ?></p>
                </div>
                <div class="form-grid" id="json-options" hidden>
                    <label><?= html(tr('Autenticazione')) ?><select name="auth"><option value="none"><?= html(tr('Nessuna')) ?></option><option value="bearer">Token Bearer</option><option value="cookie"><?= html(tr('Cookie di sessione')) ?></option></select></label>
                    <label id="cookie-name" hidden><?= html(tr('Nome del cookie')) ?><input name="cookie" maxlength="80"></label>
                    <div class="full mapping-label"><?= html(tr('Percorsi dei campi nella risposta JSON')) ?></div>
                    <?php foreach (['uploaded'=>'Upload', 'downloaded'=>'Download', 'ratio'=>'Ratio', 'bonus'=>'Punti bonus',
                        'seeding'=>'Torrent in seed', 'leeching'=>'Torrent in download', 'hit_run'=>'Hit & Run', 'user_class'=>'Classe utente',
                        ...TRACKER_DETAIL_LABELS] as $key => $label): ?>
                        <label><?= html(tr($label)) ?><input name="map_<?= $key ?>" maxlength="160"></label>
                    <?php endforeach; ?>
                </div>
                <div id="secret-controls" hidden>
                    <label id="legacy-credential"><span id="credential-label"><?= html(tr('Credenziale API')) ?></span><input name="credential" type="password" autocomplete="new-password" maxlength="4096"></label>
                    <div class="form-grid" id="recipe-credentials" hidden></div>
                    <p id="secret-hint"></p>
                    <label id="secret-remove" class="check" hidden><input name="clear_credential" type="checkbox"> <?= html(tr('Rimuovi la credenziale salvata')) ?></label>
                </div>
            </fieldset>
            </div>
        </div>
        <footer class="dialog-footer">
            <button class="button" type="button" id="cancel-tracker"><?= html(tr('Annulla')) ?></button>
            <button class="button" type="button" id="test-connection" hidden disabled><?= html(tr('Test connessione')) ?></button>
            <button class="button" type="button" id="sync-with-credentials" hidden><?= html(tr('Sincronizza con le credenziali inserite')) ?></button>
            <button class="button primary" id="save-tracker" type="submit" hidden><?= icon('check') ?> <?= html(tr('Salva tracker')) ?></button>
        </footer>
    </form>
</dialog>
<dialog id="delete-dialog" aria-labelledby="delete-title">
    <form id="delete-form">
        <header class="dialog-header"><h2 id="delete-title"><?= html(tr('Elimina tracker')) ?></h2></header>
        <div class="dialog-body"><p id="delete-description"></p></div>
        <footer class="dialog-footer"><button class="button" type="button" id="cancel-delete"><?= html(tr('Annulla')) ?></button>
            <button class="button danger" type="submit"><?= icon('trash-2') ?> <?= html(tr('Elimina')) ?></button></footer>
    </form>
</dialog>
