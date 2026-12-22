<p align="center">
  <img src="public/assets/logo.svg" alt="" width="88" height="88">
</p>

<h1 align="center">Earlog</h1>

<p align="center">
  <strong>Your own scrobbling server.</strong><br>
  Every track you play, kept as a personal music history: day by day, year by year, with covers and MusicBrainz data.
</p>

<p align="center">
  <a href="https://damsmcfly.github.io/earlog/">User guide</a> ·
  <a href="#installation">Installation</a> ·
  <a href="TECHNICAL.md">Technical reference</a>
</p>
<p align="center">
  <a href="https://earlog.sweeep.fr">Online demo</a> (on shared hosting, so it may be slow)
</p>

![The Overview: totals, listening streak, recently played and top artists](docs/assets/img/readme-overview.webp)

Earlog speaks the **ListenBrainz** protocol, so most scrobblers work with it as they are: point them at your server instead of
(or as well as) Last.fm or ListenBrainz. It is plain PHP with a single SQLite file, and runs in Docker or on an ordinary web host.

## Features

- **Scrobbling** from any ListenBrainz-compatible player or scrobbler (Multi-scrobbler, for one), with **Now Playing**, and an
  optional relay that forwards your listens to ListenBrainz.
- **Your whole history:** an overview, a page for every day, month and year, search, and keyboard paging (← →).
- **Your library:** artists, releases, tracks and labels, each ranked by plays, with covers, artist pictures and label logos.
- **MusicBrainz and the Cover Art Archive** fill in IDs, release dates, labels and covers in the background. When a match is
  unclear, Earlog asks you instead of guessing.
- **Tidy up as you like:** rename, merge duplicates (every merge can be undone), mark compilations, fix who a track is by, pick
  another edition of an album.
- **The Nerd corner:** pixel grid, year to year, artist race, listening clock, binges, comebacks, decades and more ways to look
  at your listening.
- **Bring your past:** import from Last.fm, ListenBrainz, Spotify, Maloja, Koito or a Rockbox player, and export everything at
  any time.
- **Several accounts** on one server, each with its own profile, public or private.
- **Works on a phone** too.
- **Themes:** 21 built in, dark and light, including classic palettes such as Monokai Pro and Gruvbox, and every colour & radius can be
  changed.

## Screenshots

<p align="center">
  <img src="docs/assets/img/library.webp" alt="My Library: artists as covers, ranked by plays" title="My Library" width="49%">&nbsp;
  <img src="docs/assets/img/nerd-corner.webp" alt="The Nerd corner and its views" title="The Nerd corner" width="49%">
</p>

<p align="center">
  <img src="docs/assets/img/nc-pixel-grid.webp" alt="Pixel grid: one square per day, and the milestones" title="Nerd corner › Pixel grid" width="49%">&nbsp;
  <img src="docs/assets/img/nc-artist-race.webp" alt="Artist race: the top artists, year after year" title="Nerd corner › Artist race" width="49%">
</p>

<p align="center">
  <img src="docs/assets/img/release-editions.webp" alt="Every edition of an album on MusicBrainz, to pick another one" title="Picking another edition" width="49%">&nbsp;
  <img src="docs/assets/img/merge.webp" alt="Merging two misspellings of an album into the right one" title="Merging duplicates" width="49%">
</p>

<p align="center">
  <img src="docs/assets/img/phone-overview.webp" alt="The Overview on a phone" width="30%">&nbsp;
  <img src="docs/assets/img/phone-artist.webp" alt="An artist page on a phone" width="30%">&nbsp;
  <img src="docs/assets/img/phone-menu.webp" alt="The menu on a phone" width="30%">
</p>

## Requirements

- **With Docker:** any machine that runs Docker: a PC, a server, a Raspberry Pi or a NAS (amd64 and arm64 images).
- **Without Docker:** a web host with **PHP 8.1 or newer** (extensions `pdo_sqlite`, `curl`, `gd`, `sodium`, `mbstring`) and
  Apache with `mod_rewrite`, or any web server that can serve the `public/` folder. Ordinary shared hosting reachable only by FTP
  is enough.

No database server to install: everything is in one SQLite file.

## Installation

### With Docker

1. Download [`docker-compose.yml`](docker-compose.yml) into an empty folder.
2. Open it and set your time zone (`TZ`, such as `Europe/Paris`) and an e-mail address or URL for MusicBrainz (`EARLOG_CONTACT`).
3. In that folder, run:
   ```sh
   docker compose up -d
   ```
4. Open `http://localhost:4180`, or your server's address on port 4180.

Your data stays in the `storage` folder next to `docker-compose.yml`. To update: `docker compose pull`, then `docker compose up -d`.

### On a web host

1. Download the project ([latest release](https://github.com/damsmcfly/earlog/releases/latest)) and upload it to your host,
   **including the hidden `.htaccess` files**.
2. Make sure the `storage/` folder is writable.
3. Open your site. The database is created on the first visit.

If you can, point the site at the `public/` folder; otherwise the `.htaccess` files take care of it.

### Then

1. **Create your account.** The first visitor of a new server creates it; registration then closes by itself.
2. **Connect your scrobbler.** In **Settings › Scrobbling**, copy the server address and your API token into any
   ListenBrainz-compatible scrobbler.
3. **Import your past listens** in **Settings › Data › Import**.

The [user guide](https://damsmcfly.github.io/earlog/) explains every step, every page and every setting. It is also built in:
the **Help** link of your server.

## License

Earlog is free software under the [GNU Affero General Public License v3.0](LICENSE). You may use, change and share it; if you
run a changed version for other people, offer them its source code too.
