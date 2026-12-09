<?php if ($page === 'tracker'): ?>
    <section class="panel section-panel" aria-labelledby="account-details-heading">
        <div class="section-header"><h2 id="account-details-heading"><?= html(tr('Account tracker')) ?></h2>
            <a id="tracker-site" class="button" rel="noopener noreferrer" target="_blank" hidden><?= html(tr('Apri il tracker')) ?> <?= icon('external-link') ?></a></div>
        <dl id="detail-metrics" class="account-metrics"></dl>
        <p id="detail-status" role="status"><?= html(tr('Caricamento…')) ?></p>
        <div class="table-wrap history-table">
            <table><caption><?= html(tr('Ultimi campioni')) ?></caption><thead><tr><th><?= html(tr('Data')) ?></th><th><?= html(tr('Origine')) ?></th><th>Upload</th><th>Download</th><th>Ratio</th></tr></thead>
            <tbody id="detail-history"></tbody></table>
        </div>
    </section>
<?php else: ?>
    <section id="seedbox-overview" class="metrics seedbox-metrics" aria-label="<?= html(tr('Riepilogo SeedBox')) ?>" hidden>
        <?php foreach ([
            ['total', 'database', 'Totale Torrent', 'purple', 'white'],
            ['seeding', 'layers', 'Seeding', 'mint', 'green'],
            ['downloading', 'download', 'Downloading', 'blue', 'cyan'],
            ['errors', 'circle-x', 'Con errori', 'rose', 'white'],
            ['upload-speed', 'upload', 'Upload Speed', 'blue', 'cyan'],
            ['download-speed', 'download', 'Download Speed', 'blue', 'cyan'],
            ['upload-session', 'upload', 'Caricato nella sessione', 'purple', 'white'],
            ['download-session', 'download', 'Scaricato nella sessione', 'purple', 'white'],
            ['free-space', 'database', 'Spazio libero', 'mint', 'green'],
        ] as [$key, $metricIcon, $label, $back, $color]): ?>
            <article class="panel metric">
                <div class="tile <?= $back ?>"><?= icon($metricIcon) ?></div>
                <div><span><?= html(tr($label)) ?></span><strong class="<?= $color ?>" id="seedbox-<?= $key ?>">—</strong></div>
            </article>
        <?php endforeach; ?>
    </section>
<?php endif; ?>
<section class="panel section-panel torrent-panel" aria-labelledby="torrent-heading">
    <div class="section-header"><h2 id="torrent-heading"><?= html(tr($page === 'tracker' ? 'Torrent di questo tracker nella SeedBox' : 'Torrent nella SeedBox')) ?></h2>
        <div class="torrent-controls">
            <?php if ($page === 'seedbox'): ?>
                <input id="torrent-search" type="search" aria-label="<?= html(tr('Cerca per nome')) ?>" placeholder="<?= html(tr('Cerca per nome')) ?>" hidden>
            <?php endif; ?>
            <button class="button" id="load-torrents" type="button"><?= icon('refresh-cw') ?> <?= html(tr('Aggiorna')) ?></button>
        </div>
    </div>
    <p id="torrent-status" role="status"><?= html(tr('Caricamento…')) ?></p>
    <a class="button" id="configure-seedbox" href="<?= html(appUrl('?page=settings#seedbox-connection')) ?>" hidden><?= icon('settings') ?> <?= html(tr('Configura SeedBox')) ?></a>
    <div id="torrent-table" class="table-wrap history-table" hidden>
        <table><thead><tr>
            <?php foreach (['name'=>'Nome', 'tracker'=>'Tracker', 'state'=>'Stato', 'progress'=>'Completato',
                'size'=>'Dimensione', 'upload_speed'=>'Upload/s', 'download_speed'=>'Download/s', 'ratio'=>'Ratio'] as $key => $label): ?>
                <?php if ($key === 'tracker' && $page !== 'seedbox') continue; ?>
                <th scope="col"<?= $key === 'name' ? ' class="torrent-name"' : '' ?>>
                    <?php if ($page === 'seedbox'): ?>
                        <button class="torrent-sort" type="button" data-torrent-sort="<?= $key ?>"><?= html(tr($label)) ?>
                            <span class="torrent-arrow" aria-hidden="true"><?= icon('arrow-up-down') ?></span>
                        </button>
                        <?php if ($key === 'tracker'): ?>
                            <select id="torrent-tracker" aria-label="<?= html(tr('Filtra per tracker')) ?>">
                                <option value=""><?= html(tr('Tutti')) ?></option>
                                <option value="unmatched"><?= html(tr('Non associati')) ?></option>
                            </select>
                        <?php endif; ?>
                    <?php else: ?>
                        <?= html(tr($label)) ?>
                    <?php endif; ?>
                </th>
            <?php endforeach; ?>
        </tr></thead>
        <tbody id="torrent-rows"></tbody></table>
    </div>
    <?php if ($page === 'seedbox'): ?>
        <div class="torrent-pages" id="torrent-pages" hidden>
            <button type="button" class="button" id="torrent-previous"><?= html(tr('Precedente')) ?></button>
            <span id="torrent-page"></span>
            <button type="button" class="button" id="torrent-next"><?= html(tr('Successiva')) ?></button>
        </div>
    <?php endif; ?>
</section>
