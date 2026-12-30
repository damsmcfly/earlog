<?php
/**
 * The artist picture window of the artist page: the gallery (the Deezer picture and the pictures added by hand, shared by every
 * account), the pick of this account, and the ways to add a picture (upload, link, suggestions), as in the release artwork window.
 *
 * Expects, set by the including view:
 *   $aid           id of the artist
 *   $name          artist name shown
 *   $gallery       ArtistImages::galleryFor() of the artist: ['items' => […], 'picked' => bool]
 */
if (!can_edit()) return;   // for the owner only: visitors get none of it
$items = $gallery['items'] ?? [];
?>
<dialog id="artistImageModal" class="artwork-modal" data-artist-id="<?= (int)$aid ?>" data-csrf="<?= e(csrf_token()) ?>">
    <div class="artwork-form">
        <div class="artwork-header">
            <h2 class="artwork-title"><?= e(t('Artist pictures')) ?></h2>
            <button type="button" class="button subtle small" data-artwork-close><?= e(t('Close')) ?></button>
        </div>
        <p class="muted small-text"><?= e($name) ?></p>

        <section class="artwork-section">
            <h3><?= e(t('Pictures')) ?></h3>
            <?php if ($items === []): ?>
                <p class="muted small-text"><?= e(t('There is no picture for this artist yet. Add one below.')) ?></p>
            <?php else: ?>
                <p class="muted small-text"><?= e(t('Pictures are shared by every account; each account picks the one its profile shows.')) ?>
                    <?= e(!empty($gallery['picked']) ? t('You picked one.') : t('Without a pick, the one picked by most accounts shows (the newest on a tie).')) ?></p>
                <div class="gallery-grid">
                    <?php foreach ($items as $it): ?>
                    <figure class="gallery-item<?= $it['shown'] ? ' is-shown' : '' ?>">
                        <button class="zoom-trigger gallery-thumb" type="button" data-zoom="<?= e($it['full']) ?>" aria-label="<?= e(t('View this picture larger')) ?>"><img src="<?= e($it['thumb']) ?>" alt="" loading="lazy"></button>
                        <figcaption>
                            <?php if ($it['shown']): ?><span class="gallery-badge"><?= e(t('Shown')) ?></span><?php endif; ?>
                            <span class="small-text"><?= e($it['label']) ?><?= $it['by'] !== null ? ' · ' . e($it['by'] === 'you' ? t('by you') : t('by {name}', ['name' => $it['by']])) : '' ?></span>
                            <?php if (!empty($it['credit'])): ?><?= picture_credit($it['credit'], 'muted small-text') ?><?php endif; ?>
                            <span class="muted small-text"><?= !empty($it['size']) ? e($it['size']) . ' px · ' : '' ?><?= e(tn((int)$it['picks'], '{n} pick', '{n} picks')) ?></span>
                            <span class="gallery-actions">
                                <?php if ($it['mine']): ?>
                                    <button type="button" class="button subtle small" data-gallery-pick=""><?= e(t('Unpick')) ?></button>
                                <?php else: ?>
                                    <button type="button" class="button subtle small" data-gallery-pick="<?= e((string)$it['id']) ?>"><?= e(t('Use this')) ?></button>
                                <?php endif; ?>
                                <?php if ($it['removable']): ?>
                                    <button type="button" class="button subtle small" data-gallery-remove="<?= e((string)$it['id']) ?>"<?= $it['id'] === 'deezer' ? ' data-confirm="' . e(t('Remove the Deezer picture? It is not fetched again.')) . '"' : '' ?>><?= e(t('Remove')) ?></button>
                                <?php endif; ?>
                            </span>
                        </figcaption>
                    </figure>
                    <?php endforeach; ?>
                </div>
                <div class="artwork-current-actions">
                    <a class="button subtle small" href="/artist/<?= (int)$aid ?>/image/full?download=1"><?= e(t('Download the picture shown')) ?></a>
                </div>
            <?php endif; ?>
        </section>

        <section class="artwork-section">
            <h3><?= e(t('Upload an image')) ?></h3>
            <div class="artwork-dropzone" tabindex="0" role="button" aria-label="<?= e(t('Drop an image here, or press Enter to browse')) ?>">
                <p><?= e(t('Drag and drop an image here, paste one with Ctrl+V, or')) ?></p>
                <button type="button" class="button subtle small" data-artwork-browse><?= e(t('Browse your computer…')) ?></button>
                <p class="muted"><?= e(t('Large images are resized in your browser to at most 1500 × 1500 px (never cropped).')) ?></p>
                <input class="artwork-file-input" type="file" accept="image/*" hidden>
            </div>
        </section>

        <section class="artwork-section">
            <h3><?= e(t('Or use an image from the web')) ?></h3>
            <div class="artwork-url">
                <input class="artwork-url-input" type="url" placeholder="https://example.com/artist.jpg" autocomplete="off" aria-label="<?= e(t('Image URL')) ?>">
                <button type="button" class="button subtle small" data-artwork-use-url><?= e(t('Use this URL')) ?></button>
            </div>
            <p class="muted small-text"><?= e(t('From a URL, the server downloads and resizes the image (it is not resized in your browser).')) ?></p>
        </section>

        <section class="artwork-section artwork-suggestions">
            <h3><?= e(t('Suggestions')) ?></h3>
            <div class="artwork-suggestions-body muted small-text"><?= e(t('Open this window to search for pictures.')) ?></div>
        </section>

        <section class="artwork-section artwork-preview" hidden>
            <h3><?= e(t('Preview')) ?></h3>
            <div class="artwork-preview-body">
                <img class="artwork-preview-image" alt="<?= e(t('Preview of the selected artwork')) ?>" referrerpolicy="no-referrer">
                <div class="artwork-preview-info"></div>
            </div>
        </section>

        <div class="notice error artwork-error" role="alert" hidden></div>

        <div class="artwork-actions">
            <button type="button" class="button primary" data-artwork-save disabled><?= e(t('Add picture')) ?></button>
            <button type="button" class="button subtle" data-artwork-close><?= e(t('Cancel')) ?></button>
        </div>
    </div>
</dialog>
<script>
(function () {
    'use strict';

    const MAX_SIDE = 1500;

    const dialog = document.getElementById('artistImageModal');
    if (!dialog) {
        return;
    }

    const artistId = dialog.dataset.artistId;
    const csrf = dialog.dataset.csrf;
    const base = '/artist/' + encodeURIComponent(artistId) + '/image';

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

    let selection = null;          // { kind: 'file', blob, filename } or { kind: 'url', url, source }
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

    function setBusy(on) {
        busy = on;
        saveButton.disabled = on || selection === null;
        saveButton.textContent = on ? earlogT('Working…') : earlogT('Save picture');
        dialog.querySelectorAll('[data-gallery-pick], [data-gallery-remove]').forEach((b) => { b.disabled = on; });
    }

    function formatBytes(bytes) {
        if (bytes >= 1048576) {
            return earlogT('{n} MB', { n: earlogNum(bytes / 1048576, { minimumFractionDigits: 1, maximumFractionDigits: 1 }) });
        }

        return earlogT('{n} KB', { n: Math.max(1, Math.round(bytes / 1024)) });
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
        if (true) {
            const note = document.createElement('div');
            note.textContent = earlogT('This replaces the current picture.');
            previewInfo.appendChild(note);
        }

        saveButton.disabled = busy;
    }

    function clearSelection() {
        selection = null;
        releasePreviewUrl();
        previewSection.hidden = true;
        saveButton.disabled = true;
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
            showError(earlogT('That file is not an image.'));
            return;
        }

        try {
            const bitmap = await decodeImage(file);
            const originalWidth = bitmap.naturalWidth || bitmap.width;
            const originalHeight = bitmap.naturalHeight || bitmap.height;

            let blob = file;
            let filename = file.name || 'artist';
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
                context.fillStyle = '#ffffff';             // transparency becomes white, like on the server
                context.fillRect(0, 0, width, height);
                context.imageSmoothingQuality = 'high';
                context.drawImage(bitmap, 0, 0, width, height);

                blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.92));
                if (!blob) {
                    throw new Error(earlogT('The browser could not resize this image.'));
                }
                filename = 'artist.jpg';
                resized = true;
            }

            if (bitmap.close) {
                bitmap.close();
            }

            selection = { kind: 'file', blob: blob, filename: filename };
            previewObjectUrl = URL.createObjectURL(blob);

            const lines = [width + ' × ' + height + ' px, ' + formatBytes(blob.size)];
            if (resized) {
                lines.push(earlogT('Resized in your browser from {width} × {height} px ({size}).', { width: originalWidth, height: originalHeight, size: formatBytes(file.size) }));
            }
            lines.push(earlogT('The server stores it as a JPEG (at most {max} px) and makes a small thumbnail.', { max: MAX_SIDE }));
            showPreview(previewObjectUrl, lines);
        } catch (error) {
            showError(earlogT('This browser could not read that image. Try a JPEG, PNG or WebP file. ({error})', { error: error.message }));
        }
    }

    /* ---------------------------------------------------------------- URLs (downloaded and resized by the server) */

    function selectUrl(url, source, thumb, label) {
        clearError();
        clearSelection();

        if (!/^https?:\/\//i.test(url)) {
            showError(earlogT('Enter a full web address starting with http:// or https://'));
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
        lines.push(earlogT('From {host}. The server will download it and resize it to at most {max} × {max} px.', { host: host, max: MAX_SIDE }));
        showPreview(thumb || url, lines);

        previewImage.onerror = () => {
            const note = document.createElement('div');
            note.textContent = earlogT('No preview available (the site may block previews). The server can still try to download it.');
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
            suggestionsBody.textContent = earlogT('No suggestions found. You can still upload an image or paste a URL.');
        }
    }

    async function loadSuggestions() {
        suggestionsLoaded = true;
        suggestionsBody.textContent = earlogT('Searching Deezer…');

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
                throw new Error('HTTP ' + response.status + ': ' + ((data && data.error) || text.replace(/\s+/g, ' ').trim().slice(0, 200) || earlogT('empty response')));
            }
            renderSuggestions(data);
        } catch (error) {
            suggestionsLoaded = false;   // allow another attempt the next time the window opens
            suggestionsBody.textContent = earlogT('Suggestions could not be loaded: {error}', { error: error.message });
        }
    }

    /* ---------------------------------------------------------------- save / remove */

    async function save() {
        if (!selection || busy) {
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
                url = base;
            } else {
                body = new URLSearchParams();
                body.set('_csrf', csrf);
                body.set('url', selection.url);
                body.set('source', selection.source);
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
                const detail = (data && data.error) || text.replace(/\s+/g, ' ').trim().slice(0, 200) || earlogT('empty response');
                // Some image hosts (Deezer's, for one) refuse downloads from servers but serve the browser that shows the
                // preview: the browser then fetches the picked image itself and sends it as an upload.
                if (selection.kind === 'url' && response.status === 422 && await uploadFromBrowser(selection.url)) {
                    return;
                }
                throw new Error('HTTP ' + response.status + ': ' + detail);
            }

            sessionStorage.setItem('earlog-open-gallery', artistId);   // back in the window, the new picture in the gallery
            window.location.reload();
        } catch (error) {
            showError(error.name === 'AbortError' ? earlogT('The request took too long and was cancelled.') : error.message);
            setBusy(false);
        } finally {
            clearTimeout(timeout);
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
        await loadLocalFile(new File([blob], 'picture.' + (blob.type.split('/')[1] || 'jpg'), { type: blob.type }));
        if (!selection || selection.kind !== 'file') {
            return false;
        }
        await save();
        return true;
    }

    /** Pick (picture id, "deezer", or "" for none) or remove a picture of the gallery, then reload the page. */
    async function galleryAction(action, picture) {
        if (busy) {
            return;
        }
        clearError();
        setBusy(true);
        try {
            const body = new URLSearchParams();
            body.set('_csrf', csrf);
            body.set('picture', picture);
            const response = await fetch(base + '/' + action, {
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
                throw new Error((data && data.error) || ('HTTP ' + response.status + ': ' + (text.replace(/\s+/g, ' ').trim().slice(0, 200) || earlogT('empty response'))));
            }
            sessionStorage.setItem('earlog-open-gallery', artistId);   // back in the window after the reload
            window.location.reload();
        } catch (error) {
            showError(error.message);
            setBusy(false);
        }
    }

    /* ---------------------------------------------------------------- wiring */

    document.querySelectorAll('[data-artist-image-open]').forEach((button) => {
        button.addEventListener('click', () => {
            clearError();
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
    dialog.addEventListener('click', (event) => {
        const pick = event.target.closest('[data-gallery-pick]');
        if (pick) {
            galleryAction('pick', pick.getAttribute('data-gallery-pick'));
            return;
        }
        const remove = event.target.closest('[data-gallery-remove]');
        if (remove && window.confirm(remove.getAttribute('data-confirm') || earlogT('Remove this picture from the gallery? Accounts that picked it go back to the most picked one.'))) {
            galleryAction('remove', remove.getAttribute('data-gallery-remove'));
        }
    });
    if (sessionStorage.getItem('earlog-open-gallery') === artistId) {   // reopened after a pick or a removal
        sessionStorage.removeItem('earlog-open-gallery');
        const opener = document.querySelector('[data-artist-image-open]');
        if (opener) {
            opener.click();
        }
    }
})();
</script>
