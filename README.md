<p align="center">
   <img src="docs/assets/img/logo-wordmark.svg" alt="Earlog" width="251" height="72">
</p>

<p align="center">
  <strong>Your own scrobbling server.</strong><br><br>
  Every track you play, kept as a personal music history:<br>day by day, year by year, with covers and MusicBrainz data.
</p>

<p align="center">
  <a href="https://damsmcfly.github.io/earlog/">Documentation</a>&nbsp;&nbsp;|&nbsp;&nbsp;<a href="https://dams.earlog.io">Online demo</a>
</p>
<br>

![The Overview: totals, listening streak, recently played and top artists](docs/assets/img/readme-overview.webp)

Earlog speaks the **ListenBrainz** protocol, so most scrobblers work with it as they are: point them at your server instead of
(or as well as) Last.fm or ListenBrainz. It is plain PHP with a single SQLite file, and runs in Docker or on an ordinary web
host, as the [demo](https://dams.earlog.io) does.

## Features

- **Scrobbling** from any ListenBrainz-compatible player or scrobbler (Multi-scrobbler, for one), with **Now Playing**, and an
  optional relay that forwards your listens to ListenBrainz.
- **Your whole history:** an overview, a page for every day, month and year, search, and keyboard paging (← →).
- **Your library:** artists, releases, tracks and labels, each ranked by plays, with covers, artist pictures and label logos.
- **MusicBrainz and the Cover Art Archive** fill in IDs, release dates, labels and covers in the background. When a match is
  unclear, Earlog asks you instead of guessing.
- **Tidy up as you like:** rename, merge duplicates (every merge can be undone), mark compilations, fix who a track is by, pick
  another edition of an album, move single listens to the right release.
- **The Nerd corner:** pixel grid, year to year, artist race, listening clock, binges, comebacks, decades and more ways to look
  at your listening.
- **Bring your past:** import from Last.fm, ListenBrainz, Spotify, Maloja, Koito or a Rockbox player, and export everything at
  any time.
- **A stats API** in the ListenBrainz style, to show your listens, what's playing and your top artists, releases, tracks and
  labels of any period on another website or in another program.
- **Several accounts** on one server, each with its own profile, public or private.
- **Works on a phone** too.
- **Themes:** 21 built in, dark and light, including classic palettes such as Monokai Pro and Gruvbox, and every colour & radius can be
  changed.

## Demo

**[dams.earlog.io](https://dams.earlog.io)**: my own listening history, open to everyone (read only). On shared hosting, so it
may be slow.

## Screenshots

<p align="center">
  <img src="docs/assets/img/readme/library.webp" alt="My Library: artists as covers, ranked by plays" title="My Library" width="49%">&nbsp;
  <img src="docs/assets/img/readme/year.webp" alt="A year: listens month by month, discoveries, top artists and releases" title="A year" width="49%">
</p>

<p align="center">
  <img src="docs/assets/img/release-editions.webp" alt="Every edition of an album on MusicBrainz, to pick another one" title="Picking another edition" width="49%">&nbsp;
  <img src="docs/assets/img/merge.webp" alt="Merging two misspellings of an album into the right one" title="Merging duplicates" width="49%">
</p>

<p align="center">
  <img src="docs/assets/img/readme/settings-theme.webp" alt="Settings › Theme: a ready-made theme, then any colour changed" title="Settings › Theme" width="49%">&nbsp;
  <img src="docs/assets/img/readme/settings-import.webp" alt="Settings › Data: importing listens from another service" title="Settings › Import" width="49%">
</p>

<p align="center">
  <img src="docs/assets/img/readme/nerd-corner.webp" alt="The Nerd corner: 14 ways to look at the whole history" title="The Nerd corner" width="49%">&nbsp;
  <img src="docs/assets/img/readme/nc-monthly-top.webp" alt="Artist of the month: the most played artist of every month" title="Artist of the month" width="49%">
</p>

<p align="center">
  <img src="docs/assets/img/readme/nc-pixel-grid.webp" alt="Pixel grid: one square per day, and the milestones" title="Pixel grid" width="49%">&nbsp;
  <img src="docs/assets/img/readme/nc-year-to-year.webp" alt="Year to year: one bar per year, day by day" title="Year to year" width="49%">
</p>

<p align="center">
  <img src="docs/assets/img/readme/nc-artist-race.webp" alt="Artist race: the listens of the top artists added up over time" title="Artist race" width="49%">&nbsp;
  <img src="docs/assets/img/readme/nc-lifespans.webp" alt="Lifespans: from the first listen to the last" title="Lifespans" width="49%">
</p>

<p align="center">
  <img src="docs/assets/img/readme/nc-binges.webp" alt="Binges: the most played in 7 days in a row" title="Binges" width="49%">&nbsp;
  <img src="docs/assets/img/readme/nc-comebacks.webp" alt="Comebacks: played again after a year or more of silence" title="Comebacks" width="49%">
</p>

<p align="center">
  <img src="docs/assets/img/readme/nc-on-repeat.webp" alt="On repeat: tracks played over and over, back to back" title="On repeat" width="49%">&nbsp;
  <img src="docs/assets/img/readme/nc-listening-clock.webp" alt="Listening clock: by day of the week and hour" title="Listening clock" width="49%">
</p>

<p align="center">
  <img src="docs/assets/img/readme/nc-curiosity.webp" alt="Curiosity meter: different artists in every 100 listens" title="Curiosity meter" width="49%">&nbsp;
  <img src="docs/assets/img/readme/nc-decades.webp" alt="Release decades: when the music you play first came out" title="Release decades" width="49%">
</p>

<p align="center">
  <img src="docs/assets/img/readme/nc-fresh-or-old.webp" alt="Fresh or old: how old releases were when first played" title="Fresh or old" width="49%">&nbsp;
  <img src="docs/assets/img/readme/nc-weird-stats.webp" alt="Weird stats: Eddington number, cut-over point and more" title="Weird stats" width="49%">
</p>

<p align="center">
  <img src="docs/assets/img/readme/nc-every-year.webp" alt="Every year: the artists heard in every single year" title="Every year" width="49%">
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

The [documentation](https://damsmcfly.github.io/earlog/) explains every step, every page and every setting. It is also built in:
the **Help** link of your server.

## Technical reference

Read the full <a href="TECHNICAL.md">technical reference</a>


## License

Copyright © 2026 Damien Gosset ([sweeep.fr](https://www.sweeep.fr))

Earlog is free software under the [GNU Affero General Public License v3.0](LICENSE). You may use, change and share it; if you
run a changed version for other people, offer them its source code too.

## Support

Earlog is free and made in my spare time. If you'd like to say thanks, a coffee or a beer keeps it going:

<a href="https://ko-fi.com/damsmcfly"><img src="docs/assets/img/donate-kofi.svg" alt="Donate on Ko-fi" width="140" height="33"></a>
