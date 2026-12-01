<?php
$assets = $this->text->e($this->url->dir().'plugins/StreetDeal/Assets');
$plugin = ['plugin' => 'StreetDeal'];
?>
<link rel="stylesheet" href="<?= $assets ?>/css/retro-kit.css">
<link rel="stylesheet" href="<?= $assets ?>/css/streetdeal.css">
<script type="module" src="<?= $assets ?>/js/streetdeal.js"></script>

<?php if (!empty($lanPartyPending)): ?>
    <form method="post" action="<?= $this->url->href('StreetDealLanPartyController', 'backfill', $plugin) ?>">
        <input type="hidden" name="csrf_token" value="<?= $this->text->e($csrfToken) ?>">
        <span>Pending scores: <?= $this->text->e($lanPartyPending) ?></span>
        <button type="submit">Copy scores to LAN Party</button>
    </form>
<?php endif ?>

<div id="street-deal" class="rk" data-theme="<?= $this->text->e($this->user->getTheme()) ?>"
     data-csrf-token="<?= $this->text->e($csrfToken) ?>"
     data-city="<?= $this->text->e(json_encode($city, JSON_THROW_ON_ERROR)) ?>"
     data-module-url="<?= $this->url->href('StreetDealDeskController', 'index', $plugin) ?>"
     data-create-url="<?= $this->url->href('StreetDealRunController', 'create', $plugin) ?>"
     data-state-url="<?= $this->url->href('StreetDealRunController', 'state', $plugin) ?>"
     data-act-url="<?= $this->url->href('StreetDealRunController', 'act', $plugin) ?>">
    <nav class="menubar" aria-label="Street Deal">
        <details class="m">
            <summary>File</summary>
            <div class="menu" id="sd-file-menu"></div>
        </details>
        <details class="m">
            <summary>Trade</summary>
            <div class="menu" id="sd-trade-menu"></div>
        </details>
        <details class="m">
            <summary>Travel</summary>
            <div class="menu" id="sd-travel-menu"></div>
        </details>
        <details class="m">
            <summary>Window</summary>
            <div class="menu" id="sd-window-menu"></div>
        </details>
        <span class="clock" id="sd-day"></span>
    </nav>
    <div id="sd-message" role="status" aria-live="polite">Loading Street Deal…</div>
    <div id="sd-lobby" hidden></div>
    <div id="sd-desktop" class="fill-12" hidden></div>
    <dialog id="sd-event" class="dialog" aria-labelledby="sd-event-title">
        <div class="in">
            <h2 id="sd-event-title"></h2>
            <p id="sd-event-message"></p>
            <canvas class="px" width="240" height="136" hidden></canvas>
            <div class="acts"></div>
        </div>
    </dialog>
    <noscript>Enable JavaScript to play Street Deal.</noscript>
</div>
