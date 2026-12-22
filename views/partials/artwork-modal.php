<?php
/**
 * "Add / Edit artwork" modal of the release page, and "Add / Edit logo" of the label page (views/partials/artwork-modal.php).
 *
 * Expects, set by the including view, for a release:
 *   $rid            id of the release
 *   $name           release title
 *   $artist         artist name (may be '')
 *   $mbid           MusicBrainz release MBID (may be '')
 *   $artwork_url    URL of the cover currently shown, or null
 *   $customArtwork  row of release_artwork when artwork was added by hand, or null
 * For a label ($artworkKind = 'label'): $lid, $name, $logoUrl (the logo, or null) and $logoSource (where it came from). A logo keeps
 * its transparency: it is resized in the browser to a PNG of at most 600 px, and stored as a PNG.
 */
$isLogo = ($artworkKind ?? 'release') === 'label';
$hasCustom = $isLogo ? !empty($logoUrl) : !empty($customArtwork);
$hasMbid = preg_match('/^[a-f0-9-]{36}$/', (string)$mbid) === 1;
$awBase = $isLogo ? '/label/' . (int)$lid . '/logo' : '/release/' . (int)$rid . '/artwork';
$awWord = $isLogo ? 'logo' : 'artwork';

$sourceLabels = [
    'upload' => 'uploaded',
    'url' => 'downloaded from a URL',
    'caa' => 'from the Cover Art Archive',
    'itunes' => 'from iTunes',
    'deezer' => 'from Deezer',
    'wikidata' => 'from Wikidata',
    'musicbrainz' => 'from the MusicBrainz logo link',
];
?>
<dialog id="artworkModal" class="artwork-modal<?= $isLogo ? ' is-logo' : '' ?>" data-base="<?= e($awBase) ?>" data-csrf="<?= e(csrf_token()) ?>" data-has-custom="<?= $hasCustom ? '1' : '0' ?>"
        data-max-side="<?= $isLogo ? \App\Services\LabelLogos::MAX_SIDE : 1500 ?>" data-keep-alpha="<?= $isLogo ? '1' : '0' ?>" data-word="<?= e($awWord) ?>"
        data-searching="<?= e($isLogo ? 'Looking on MusicBrainz and Wikidata…' : 'Searching the Cover Art Archive, iTunes and Deezer…') ?>"
        data-remove-confirm="<?= e($isLogo ? 'Remove this logo? The label page shows the cover of its most played release instead, and the Label logos job will not bring a logo back.' : 'Remove the artwork you added? The MusicBrainz cover (if there is one) will show again.') ?>">
    <div class="artwork-form">
        <div class="artwork-header">
            <h2 class="artwork-title">Add / Edit <?= e($awWord) ?></h2>
            <button type="button" class="button subtle small" data-artwork-close>Close</button>
        </div>
        <p class="muted small-text"><?= e($name) ?><?= ($artist ?? '') !== '' ? ' — ' . e($artist) : '' ?></p>

        <?php if ($isLogo): ?>
        <section class="artwork-section artwork-current">
            <div class="artwork-current-image label-logo-tile">
                <?php if (!empty($logoUrl)): ?>
                    <img src="<?= e($logoUrl) ?>" alt="" data-current-logo>
                <?php else: ?>
                    <span class="artwork-current-empty">♪</span>
                <?php endif; ?>
            </div>
            <div class="artwork-current-text">
                <strong>Current logo</strong>
                <?php if (!empty($logoUrl)): ?>
                    <span class="muted small-text"><?= e(ucfirst($sourceLabels[$logoSource ?? ''] ?? 'added')) ?>. It is shared with every account.</span>
                    <div class="artwork-current-actions">
                        <button type="button" class="button subtle small" data-artwork-invert aria-pressed="false" data-tip="Shows the negative (white on black becomes black on white) of the image you are about to save, or else of the current logo. Save logo keeps it">Invert colours</button>
                        <button type="button" class="button subtle small" data-artwork-remove>Remove logo</button>
                    </div>
                <?php else: ?>
                    <span class="muted small-text">This label has no logo yet. Pick one below: it is shared with every account, and the Label logos job never replaces it.</span>
                <?php endif; ?>
            </div>
        </section>
        <?php else: ?>
        <section class="artwork-section artwork-current">
            <div class="artwork-current-image">
                <?php if (!empty($artwork_url)): ?>
                    <img src="<?= e($artwork_url) ?>" alt="">
                <?php else: ?>
                    <span class="artwork-current-empty">♪</span>
                <?php endif; ?>
            </div>
            <div class="artwork-current-text">
                <strong>Current artwork</strong>
                <?php if ($hasCustom): ?>
                    <span class="muted small-text">
                        Added by hand (<?= e($sourceLabels[$customArtwork['source']] ?? 'custom') ?>),
                        <?= (int)$customArtwork['width'] ?> × <?= (int)$customArtwork['height'] ?> px,
                        <?= e(number_format(((int)$customArtwork['bytes']) / 1024, 0)) ?> KB.
                        It is shared with every account and replaces the MusicBrainz cover.
                    </span>
                    <div class="artwork-current-actions">
                        <button type="button" class="button subtle small" data-artwork-remove>Remove custom artwork</button>
                        <a class="button subtle small" href="/artwork/release/<?= (int)$rid ?>/full?download=1">Download</a>
                    </div>
                <?php elseif (!empty($artwork_url)): ?>
                    <span class="muted small-text">Fetched automatically (MusicBrainz / Cover Art Archive). Saving new artwork replaces it for everyone.</span>
                <?php else: ?>
                    <span class="muted small-text">There is no artwork for this release yet.</span>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>

        <section class="artwork-section">
            <h3>Upload an image</h3>
            <div class="artwork-dropzone" tabindex="0" role="button" aria-label="Drop an image here, or press Enter to browse">
                <p>Drag and drop an image here, paste one with Ctrl+V, or</p>
                <button type="button" class="button subtle small" data-artwork-browse>Browse your computer…</button>
                <p class="muted"><?= $isLogo ? 'Large images are resized in your browser to at most 600 × 600 px (never cropped), transparency kept.' : 'Large images are resized in your browser to at most 1500 × 1500 px (never cropped).' ?></p>
                <input class="artwork-file-input" type="file" accept="image/*" hidden>
            </div>
        </section>

        <section class="artwork-section">
            <h3>Or use an image from the web</h3>
            <div class="artwork-url">
                <input class="artwork-url-input" type="url" placeholder="https://example.com/<?= $isLogo ? 'logo.png' : 'cover.jpg' ?>" autocomplete="off" aria-label="Image URL">
                <button type="button" class="button subtle small" data-artwork-use-url>Use this URL</button>
            </div>
            <p class="muted small-text">From a URL, the server downloads and resizes the image (it is not resized in your browser).</p>
        </section>

        <section class="artwork-section artwork-suggestions">
            <h3>Suggestions</h3>
            <div class="artwork-suggestions-body muted small-text">Open this window to search for <?= e($awWord) ?>.</div>
        </section>

        <section class="artwork-section artwork-preview" hidden>
            <h3>Preview</h3>
            <div class="artwork-preview-body">
                <img class="artwork-preview-image" alt="Preview of the selected artwork" referrerpolicy="no-referrer">
                <div class="artwork-preview-info"></div>
            </div>
        </section>

        <div class="notice error artwork-error" role="alert" hidden></div>

        <?php if ($hasCustom && !$isLogo): ?>
            <p class="artwork-musicbrainz">
                Want everyone to benefit? MusicBrainz cover art can only be uploaded from your MusicBrainz account:
                download the image above, then
                <?php if ($hasMbid): ?>
                    <a href="https://musicbrainz.org/release/<?= e($mbid) ?>/add-cover-art" target="_blank" rel="noopener noreferrer">open the MusicBrainz upload page for this release</a>.
                <?php else: ?>
                    link this release to a MusicBrainz release first (see "Refresh" and "Edit MBID"), then use that release's "Add cover art" page.
                <?php endif; ?>
            </p>
        <?php endif; ?>

        <div class="artwork-actions">
            <button type="button" class="button primary" data-artwork-save disabled>Save <?= e($awWord) ?></button>
            <button type="button" class="button subtle" data-artwork-close>Cancel</button>
        </div>
    </div>
</dialog>
<script>
(function () {
    'use strict';

    const dialog = document.getElementById('artworkModal');
    if (!dialog) {
        return;
    }

    // A release cover (JPEG, 1500 px) or a label logo (PNG with its transparency, 600 px): see the data attributes.
    const MAX_SIDE = Number(dialog.dataset.maxSide) || 1500;
    const keepAlpha = dialog.dataset.keepAlpha === '1';
    const word = dialog.dataset.word || 'artwork';
    const csrf = dialog.dataset.csrf;
    const hasCustom = dialog.dataset.hasCustom === '1';
    const base = dialog.dataset.base;

    const find = (selector) => dialog.querySelector(selector);
    const dropzone = find('.artwork-dropzone');
    const fileInput = find('.artwork-file-input');
    const urlInput = find('.artwork-url-input');
    const suggestionsBody = find('.artwork-suggestions-body');
    const previewSection = find('.artwork-preview');
    const previewImage = find('.artwork-preview-image');
    const previewInfo = find('.artwork-preview-info');
    const errorBox = find('.artwork-error');
    const saveButton = find('[data-artwork-save]');
    const removeButton = find('[data-artwork-remove]');

    let selection = null;          // { kind: 'file', blob, filename } or { kind: 'url', url, source }
    let inverted = false;          // label logos: "Invert colours" is on (the negative is saved with "Save logo")
    const invertButton = find('[data-artwork-invert]');
    const currentLogo = find('[data-current-logo]');
    let previewObjectUrl = null;
    let suggestionsLoaded = false;
    let busy = false;

    /* ---------------------------------------------------------------- helpers */

    function showError(message) {
        errorBox.textContent = message;
        errorBox.hidden = false;
    }

    function clearError() {
        errorBox.textContent = '';
        errorBox.hidden = true;
    }

    /** Save is possible with an image picked, or with "Invert colours" on for the current logo. */
    function updateSave() {
        saveButton.disabled = busy || (selection === null && !(inverted && currentLogo));
    }

    /** The negative previewed on what Save would keep: the image picked, else the current logo. */
    function showInverted() {
        if (!invertButton) {
            return;
        }
        invertButton.setAttribute('aria-pressed', inverted ? 'true' : 'false');
        invertButton.classList.toggle('is-on', inverted);
        previewImage.classList.toggle('is-inverted', inverted && selection !== null);
        if (currentLogo) {
            currentLogo.classList.toggle('is-inverted', inverted && selection === null);
        }
    }

    function setBusy(on) {
        busy = on;
        updateSave();
        saveButton.textContent = on ? 'Working…' : 'Save ' + word;
        if (removeButton) {
            removeButton.disabled = on;
        }
    }

    function formatBytes(bytes) {
        if (bytes >= 1048576) {
            return (bytes / 1048576).toFixed(1) + ' MB';
        }

        return Math.max(1, Math.round(bytes / 1024)) + ' KB';
    }

    function releasePreviewUrl() {
        if (previewObjectUrl) {
            URL.revokeObjectURL(previewObjectUrl);
            previewObjectUrl = null;
        }
    }

    function showPreview(src, lines) {
        previewSection.hidden = false;
        previewImage.removeAttribute('src');
        previewImage.src = src;

        previewInfo.textContent = '';
        lines.forEach((line) => {
            const p = document.createElement('div');
            p.textContent = line;
            previewInfo.appendChild(p);
        });
        if (hasCustom) {
            const note = document.createElement('div');
            note.textContent = keepAlpha ? 'This replaces the current logo.' : 'This replaces the current custom artwork.';
            previewInfo.appendChild(note);
        }

        updateSave();
        showInverted();
    }

    function clearSelection() {
        selection = null;
        releasePreviewUrl();
        previewSection.hidden = true;
        updateSave();
        showInverted();
        dialog.querySelectorAll('.artwork-suggestion.selected').forEach((node) => node.classList.remove('selected'));
    }

    /* ---------------------------------------------------------------- local files (resized in the browser) */

    async function decodeImage(file) {
        if (window.createImageBitmap) {
            try {
                return await createImageBitmap(file, { imageOrientation: 'from-image' });
            } catch (first) {
                try {
                    return await createImageBitmap(file);
                } catch (second) {
                    // fall back to an <img> element below
                }
            }
        }

        return new Promise((resolve, reject) => {
            const image = new Image();
            const objectUrl = URL.createObjectURL(file);
            image.onload = () => {
                URL.revokeObjectURL(objectUrl);
                resolve(image);
            };
            image.onerror = () => {
                URL.revokeObjectURL(objectUrl);
                reject(new Error('decode failed'));
            };
            image.src = objectUrl;
        });
    }

    async function loadLocalFile(file) {
        clearError();
        clearSelection();

        if (!file || !/^image\//.test(file.type)) {
            showError('That file is not an image.');
            return;
        }

        try {
            const bitmap = await decodeImage(file);
            const originalWidth = bitmap.naturalWidth || bitmap.width;
            const originalHeight = bitmap.naturalHeight || bitmap.height;

            let blob = file;
            let filename = file.name || 'cover';
            let width = originalWidth;
            let height = originalHeight;
            let resized = false;

            if (Math.max(originalWidth, originalHeight) > MAX_SIDE) {
                const ratio = MAX_SIDE / Math.max(originalWidth, originalHeight);
                width = Math.max(1, Math.round(originalWidth * ratio));
                height = Math.max(1, Math.round(originalHeight * ratio));

                const canvas = document.createElement('canvas');
                canvas.width = width;
                canvas.height = height;
                const context = canvas.getContext('2d');
                if (!keepAlpha) {
                    context.fillStyle = '#ffffff';         // transparency becomes white, like on the server
                    context.fillRect(0, 0, width, height);
                }
                context.imageSmoothingQuality = 'high';
                context.drawImage(bitmap, 0, 0, width, height);

                blob = await new Promise((resolve) => canvas.toBlob(resolve, keepAlpha ? 'image/png' : 'image/jpeg', 0.92));
                if (!blob) {
                    throw new Error('The browser could not resize this image.');
                }
                filename = keepAlpha ? 'logo.png' : 'cover.jpg';
                resized = true;
            }

            if (bitmap.close) {
                bitmap.close();
            }

            selection = { kind: 'file', blob: blob, filename: filename };
            previewObjectUrl = URL.createObjectURL(blob);

            const lines = [width + ' × ' + height + ' px, ' + formatBytes(blob.size)];
            if (resized) {
                lines.push('Resized in your browser from ' + originalWidth + ' × ' + originalHeight + ' px (' + formatBytes(file.size) + ').');
            }
            lines.push(keepAlpha ? 'The server stores it as a PNG (at most ' + MAX_SIDE + ' px), transparency kept.' : 'The server stores it as a JPEG (at most ' + MAX_SIDE + ' px) and makes a small thumbnail.');
            showPreview(previewObjectUrl, lines);
        } catch (error) {
            showError('This browser could not read that image. Try a JPEG, PNG or WebP file. (' + error.message + ')');
        }
    }

    /* ---------------------------------------------------------------- URLs (downloaded and resized by the server) */

    function selectUrl(url, source, thumb, label) {
        clearError();
        clearSelection();

        if (!/^https?:\/\//i.test(url)) {
            showError('Enter a full web address starting with http:// or https://');
            return;
        }

        selection = { kind: 'url', url: url, source: source };

        let host = url;
        try {
            host = new URL(url).hostname;
        } catch (error) {
            // keep the raw text
        }

        const lines = [];
        if (label) {
            lines.push(label);
        }
        lines.push('From ' + host + '. The server will download it and resize it to at most ' + MAX_SIDE + ' × ' + MAX_SIDE + ' px.');
        showPreview(thumb || url, lines);

        previewImage.onerror = () => {
            const note = document.createElement('div');
            note.textContent = 'No preview available (the site may block previews). The server can still try to download it.';
            previewInfo.appendChild(note);
            previewImage.onerror = null;
        };
    }

    /* ---------------------------------------------------------------- suggestions */

    function renderSuggestions(data) {
        suggestionsBody.textContent = '';
        suggestionsBody.classList.remove('muted', 'small-text');

        (data.groups || []).forEach((group) => {
            const wrapper = document.createElement('div');
            wrapper.className = 'artwork-suggestion-group';

            const heading = document.createElement('h4');
            heading.textContent = group.title;
            wrapper.appendChild(heading);

            const grid = document.createElement('div');
            grid.className = 'artwork-suggestion-grid';

            group.items.forEach((item) => {
                const tile = document.createElement('button');
                tile.type = 'button';
                tile.className = 'artwork-suggestion';
                tile.title = item.label;

                const image = document.createElement('img');
                image.alt = '';
                image.loading = 'lazy';
                image.referrerPolicy = 'no-referrer';
                image.src = item.thumb;
                image.addEventListener('error', () => {
                    tile.remove();                       // that image does not exist (for example no cover in the archive)
                    if (!grid.children.length) {
                        wrapper.remove();
                    }
                });

                const caption = document.createElement('span');
                caption.textContent = item.label;

                tile.appendChild(image);
                tile.appendChild(caption);
                tile.addEventListener('click', () => {
                    selectUrl(item.full, item.source, item.thumb, item.label);
                    tile.classList.add('selected');
                });
                grid.appendChild(tile);
            });

            wrapper.appendChild(grid);
            suggestionsBody.appendChild(wrapper);
        });

        (data.notes || []).forEach((text) => {
            const note = document.createElement('p');
            note.className = 'muted small-text';
            note.textContent = text;
            suggestionsBody.appendChild(note);
        });

        if (!suggestionsBody.children.length) {
            suggestionsBody.classList.add('muted', 'small-text');
            suggestionsBody.textContent = 'No suggestions found. You can still upload an image or paste a URL.';
        }
    }

    async function loadSuggestions() {
        suggestionsLoaded = true;
        suggestionsBody.textContent = dialog.dataset.searching || 'Searching…';

        try {
            const response = await fetch(base + '/suggestions', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
            const text = await response.text();
            let data = null;
            try {
                data = JSON.parse(text);
            } catch (error) {
                data = null;
            }
            if (!response.ok || !data || data.ok !== true) {
                throw new Error('HTTP ' + response.status + ': ' + ((data && data.error) || text.replace(/\s+/g, ' ').trim().slice(0, 200) || 'empty response'));
            }
            renderSuggestions(data);
        } catch (error) {
            suggestionsLoaded = false;   // allow another attempt the next time the window opens
            suggestionsBody.textContent = 'Suggestions could not be loaded: ' + error.message;
        }
    }

    /* ---------------------------------------------------------------- save / remove */

    async function save() {
        if (busy) {
            return;
        }
        if (!selection) {
            if (inverted && currentLogo) {
                await saveInvertedCurrent();
            }
            return;
        }

        clearError();
        setBusy(true);

        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 90000);

        try {
            let body;
            let url;

            if (selection.kind === 'file') {
                body = new FormData();
                body.append('_csrf', csrf);
                body.append('image', selection.blob, selection.filename);
                if (inverted) {
                    body.append('invert', '1');
                }
                url = base;
            } else {
                body = new URLSearchParams();
                body.set('_csrf', csrf);
                body.set('url', selection.url);
                body.set('source', selection.source);
                if (inverted) {
                    body.set('invert', '1');
                }
                url = base + '/url';
            }

            const response = await fetch(url, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' },
                signal: controller.signal,
            });
            const text = await response.text();
            let data = null;
            try {
                data = JSON.parse(text);
            } catch (error) {
                data = null;
            }
            if (!response.ok || !data || data.ok !== true) {
                const detail = (data && data.error) || text.replace(/\s+/g, ' ').trim().slice(0, 200) || 'empty response';
                // Some image hosts (Deezer's, for one) refuse downloads from servers but serve the browser that shows the
                // preview: the browser then fetches the picked image itself and sends it as an upload.
                if (selection.kind === 'url' && response.status === 422 && await uploadFromBrowser(selection.url)) {
                    return;
                }
                throw new Error('HTTP ' + response.status + ': ' + detail);
            }

            window.location.reload();
        } catch (error) {
            showError(error.name === 'AbortError' ? 'The request took too long and was cancelled.' : error.message);
            setBusy(false);
        } finally {
            clearTimeout(timeout);
        }
    }

    /** Label logos: "Invert colours" on and no new image: the current logo becomes its negative. */
    async function saveInvertedCurrent() {
        clearError();
        setBusy(true);
        try {
            const body = new URLSearchParams();
            body.set('_csrf', csrf);
            const response = await fetch(base + '/invert', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
            const text = await response.text();
            let data = null;
            try {
                data = JSON.parse(text);
            } catch (error) {
                data = null;
            }
            if (!response.ok || !data || data.ok !== true) {
                throw new Error('HTTP ' + response.status + ': ' + ((data && data.error) || text.replace(/\s+/g, ' ').trim().slice(0, 200) || 'empty response'));
            }
            window.location.reload();
        } catch (error) {
            showError(error.message);
            setBusy(false);
        }
    }

    /** Fetch the picked image in the browser and save it as an upload. False when the host does not let the page read it. */
    async function uploadFromBrowser(url) {
        let blob;
        try {
            const response = await fetch(url, { mode: 'cors', credentials: 'omit' });
            if (!response.ok) {
                return false;
            }
            blob = await response.blob();
        } catch (error) {
            return false;   // no CORS permission, or offline
        }
        if (!/^image\//.test(blob.type)) {
            return false;
        }
        setBusy(false);
        await loadLocalFile(new File([blob], 'cover.' + (blob.type.split('/')[1] || 'jpg'), { type: blob.type }));
        if (!selection || selection.kind !== 'file') {
            return false;
        }
        await save();
        return true;
    }

    async function removeCustom() {
        if (busy || !window.confirm(dialog.dataset.removeConfirm)) {
            return;
        }

        clearError();
        setBusy(true);

        try {
            const body = new URLSearchParams();
            body.set('_csrf', csrf);
            const response = await fetch(base + '/remove', {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' },
            });
            const text = await response.text();
            let data = null;
            try {
                data = JSON.parse(text);
            } catch (error) {
                data = null;
            }
            if (!response.ok || !data || data.ok !== true) {
                throw new Error('HTTP ' + response.status + ': ' + ((data && data.error) || text.replace(/\s+/g, ' ').trim().slice(0, 200) || 'empty response'));
            }

            window.location.reload();
        } catch (error) {
            showError(error.message);
            setBusy(false);
        }
    }

    /* ---------------------------------------------------------------- wiring */

    document.querySelectorAll('[data-artwork-open]').forEach((button) => {
        button.addEventListener('click', () => {
            clearError();
            inverted = false;          // each opening starts from the logo as it is
            clearSelection();
            urlInput.value = '';
            dialog.showModal();
            if (!suggestionsLoaded) {
                loadSuggestions();
            }
        });
    });

    dialog.querySelectorAll('[data-artwork-close]').forEach((button) => button.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('close', releasePreviewUrl);

    dropzone.addEventListener('click', (event) => {
        if (event.target === dropzone || event.target.tagName === 'P') {
            fileInput.click();
        }
    });
    dialog.querySelector('[data-artwork-browse]').addEventListener('click', () => fileInput.click());
    dropzone.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            fileInput.click();
        }
    });
    fileInput.addEventListener('change', () => {
        if (fileInput.files && fileInput.files[0]) {
            loadLocalFile(fileInput.files[0]);
        }
        fileInput.value = '';
    });

    ['dragenter', 'dragover'].forEach((name) => dropzone.addEventListener(name, (event) => {
        event.preventDefault();
        dropzone.classList.add('is-dragover');
    }));
    ['dragleave', 'drop'].forEach((name) => dropzone.addEventListener(name, () => dropzone.classList.remove('is-dragover')));
    dropzone.addEventListener('drop', (event) => {
        event.preventDefault();
        const transfer = event.dataTransfer;
        if (!transfer) {
            return;
        }
        if (transfer.files && transfer.files[0]) {
            loadLocalFile(transfer.files[0]);
            return;
        }
        // An image dragged from another web page arrives as a link.
        const link = (transfer.getData('text/uri-list') || transfer.getData('text/plain') || '')
            .split(/\r?\n/)
            .find((line) => line && !line.startsWith('#'));
        if (link) {
            urlInput.value = link.trim();
            selectUrl(link.trim(), 'url');
        }
    });
    // Dropping outside the drop zone must not make the browser leave the page.
    ['dragover', 'drop'].forEach((name) => dialog.addEventListener(name, (event) => event.preventDefault()));

    dialog.addEventListener('paste', (event) => {
        const items = (event.clipboardData && event.clipboardData.items) || [];
        for (const item of items) {
            if (item.kind === 'file' && /^image\//.test(item.type)) {
                event.preventDefault();
                loadLocalFile(item.getAsFile());
                return;
            }
        }
    });

    dialog.querySelector('[data-artwork-use-url]').addEventListener('click', () => selectUrl(urlInput.value.trim(), 'url'));
    urlInput.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            selectUrl(urlInput.value.trim(), 'url');
        }
    });

    saveButton.addEventListener('click', save);
    if (invertButton) {
        invertButton.addEventListener('click', () => {
            inverted = !inverted;
            showInverted();
            updateSave();
        });
    }
    if (removeButton) {
        removeButton.addEventListener('click', removeCustom);
    }
})();
</script>
