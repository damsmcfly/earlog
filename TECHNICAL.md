<img src="public/assets/logo.svg" alt="" width="72" height="72">

# Earlog: technical reference

Everything about Earlog in one document: every feature in detail, configuration, background jobs, the HTTP API, the project
layout, tests and security. For a quick introduction, see the [README](README.md); for a guide page by page, the user guide in
[`docs/`](docs/index.html).

Earlog is a self-hosted, multi-user **scrobbling server** written in PHP with a SQLite database. It speaks the
ListenBrainz submission API, so any ListenBrainz-compatible player or scrobbler can send its listens to it. Every account
gets a profile at `/u/<username>/` with a minimalist dashboard, a day-by-day listening history, library pages for artists,
releases and tracks, and automatic enrichment from MusicBrainz and the Cover Art Archive (MBIDs, release data, cover art).
Profiles are public and read-only for visitors by default; each owner can make theirs private.

- Plain PHP, no framework, no external services required besides MusicBrainz and the Cover Art Archive.
- One SQLite file for all data; covers are stored on disk.
- Several accounts on one server, each with its own listens, API token, merge choices and profile URL.

**User guide:** [`docs/index.html`](docs/index.html) explains installing, connecting scrobblers, importing, editing, merging,
MusicBrainz lookups, settings and running a server, page by page. The server shows it at `/docs/` (the **Help** link of the
sidebar, for anyone signed in); it is plain HTML, so it also opens from disk.

---

## Features

### Profiles and URLs
Every page of an account lives under its profile: `/u/<username>/` (the overview), `/u/<username>/2024.html`,
`/u/<username>/artist/12-name`, `/u/<username>/history?q=…` and so on. The paths in this document are relative to that prefix.
- **One account, registration closed** (the usual personal server): the prefix is left out and the pages live at the root of the
  site: `/` (the overview), `/2024.html`, `/artist/12-name`. Links to `/u/<any name>/…` lead to the same page without the prefix.
  As soon as a second account exists, or registration is open, every profile is under `/u/<username>/` again.
- The name after an id is only a label: the page is found by its id. Accents and full-width letters are made plain (`Björk` →
  `bjork`), other scripts are kept (`ビョーク`), and a name made only of symbols gives no label (`/artist/12`).
- **Public by default, read-only for visitors.** Anyone with the link can browse the overview, listening history and search,
  the library, the timeline and whole-history pages and the artist, release and track pages, signed in or not. Visitors get no
  editing controls: no Edit / Actions buttons, no maintenance panels (same-name artists, MusicBrainz matches, credits lookup),
  no checkboxes, no delete. None of it is in a visitor's page at all, not even hidden: the editing windows (`views/partials/*-modal.php`
  return at once without `can_edit()`), the selection columns and the forms of the owner. The sidebar says *Profile of &lt;name&gt;*, wording follows ("DAMIEN'S MUSIC", "Search damien's listens…" on damien's profile),
  and a visitor's own name and email are the only ones ever shown. The live **Now Playing** and **Recently played** feeds work for
  visitors too (`/u/<username>/now-playing`, `/u/<username>/recent`).
- **Private profile:** Settings › Account › **Public profile** (on by default). Off: only the owner sees the profile; anyone else
  gets the same 404 as for an unknown name. Covers and artist pictures stay reachable by direct URL (they are shared by all accounts).
- **Search engines** are kept out: every page carries `<meta name="robots" content="noindex, nofollow">` and `public/robots.txt`
  disallows everything (the timeline pages are costly to build).
- **Renaming** an account keeps its old name in `username_history`: `/u/<old name>/…` redirects to the same page under the new name
  (an account that takes the old name later wins). Usernames made only of dots are refused, since `/u/../` would break.
- With several accounts, `/` sends a signed-in user to their profile and anyone else to the sign-in page, and a page path without
  the `/u/<username>` prefix leads a signed-in user to that page of their own profile (404 for anyone else). Settings stay at
  `/settings` (owner only), and every form, modal and JSON endpoint keeps its unprefixed URL and acts on the signed-in account.
- Page titles read "*&lt;page&gt;* - Earlog": the artist, release or track name, *Artists*, *2024-05*, *All-time*, *Top*,
  *Pixel Grid*, *Search: smuv*…

### Scrobbling
- ListenBrainz-compatible API (`/1/submit-listens`, `/1/validate-token`, …) authenticated with a per-user token.
- Accepts `single`, `import` (up to 1000 listens per request) and `playing_now` submissions.
- The metadata a client sends is kept as received. Release and artist MBIDs found in it are used right away.
- A listen identical to one already stored (same second, artist and track as sent) is accepted but not stored again: a client
  that retries because an answer was slow or lost does not double it.
- Optional **relay**: every new listen can be forwarded to your ListenBrainz profile.
- **History import** from ListenBrainz and Spotify exports (the `.zip` as downloaded), Last.fm, Maloja and Koito JSON exports and the `.scrobbler.log` of portable players (Rockbox), skipping listens already there.

### Dashboard and library
- **Overview**: totals and a live **Now Playing** card, then:
  - a stat strip: listens this month (against last month at the same point), current and longest listening streak, average per
    day with the busiest day, and the next milestone with an estimated date at the pace of the last 30 days;
  - **Recently played** and **Top artists** (eight, the first with a big square picture);
  - a **12-month heatmap** (one square per day, shaded like the pixel grid, milestones in their own colour) linking to the full
    pixel grid, with the year's active days, daily average, busiest day, best month and the milestones reached;
  - **On this day**: today's date in every previous year with its most played artist, album and track (it says so when none
    was played);
  - **Recent discoveries**: the nine most played artists heard for the first time in the period, linking to the Discovery page;
  - the all-time hour, day and month charts and the growth chart.

  Top artists and Recent discoveries each have a period menu (styled like the entity pages' Actions menu) (this / last week, month, year, a custom range, and all time
  for top artists) that reloads the block in place (`GET /u/<name>/overview-block`) and is remembered per block in a cookie (`ov_top`, `ov_disc`, one
  year) for the next visit; without JavaScript it is a plain
  `?top=…&disc=…` form. The total of listens, Recently played and Now playing are read on every visit; the artist, release
  and track totals, the period blocks, the heatmap, the stat strip and the charts are served from the cache (see Speed), and
  On this day is kept for the day.
- **Listening history** (menu) opens `/today.html`, which goes to the page of the newest day with listens (today's as soon as
  there is one): the history is the timeline's day pages, see below. The menu entry stays highlighted on every all-time, year,
  month and day page.
- **Search** (`/history?q=…`) shows the results in three sections: **Artists**, **Releases**, then **Tracks** whose name (as you
  renamed it) contains the term, most played first, with plays (a number, no bar) and last play. Only items you have listened to
  are listed. An artist shows "+ N credited" as in My Library (`CreditedArtists::playsCached()`, the same count) and is ranked on its
  own plays; one without listens of its own is listed with its credited plays alone, and one you merged into another is not listed.
  Each section shows its
  first 12 (tracks: 20) with a **Show all N** link after its title (`&type=artists|releases|tracks`, 100 per page). Artists and releases each have a
  **List** / **Covers** menu. The heading links to the **matching listens** (`&type=listens`, 30 per page): every listen matching an
  artist, track or release, which can be selected and deleted. `/history` without a search goes to `/today.html`.
- **My Library**: Artists, Releases, Tracks and Labels as tabs, most played first. A label counts the plays of the
  releases whose MusicBrainz release lists it, and shows its logo (else the cover of its most played release) and how many releases
  and artists it has (`/labels`, `App\Services\Labels::library()`). An artist also shows "+ N credited" under its plays: the
  listens of the period that count for a combination it is part of ("A & B"), as on its page (`App\Services\CreditedArtists::period()`,
  kept with the saved pages); it is still ranked by its own plays. Above each tab, a **Period** menu (the periods of the
  Overview's Top artists, custom dates included: `?period=`, `&from=`, `&to=`) counts only the plays inside it, and a **Sort** menu
  orders the list by most or fewest listens, A–Z, Z–A (the name you set, else the stored one; accented letters sort with their plain letter, full-width letters as
  ordinary ones: `Database::sortKey()`, `sort_key()` in SQL), or by last listen, most recent or
  oldest first (`?sort=plays|fewest|az|za|recent|oldest`, `App\Services\Timeline::SORTS`; `views/partials/library-tools.php`).
  The tabs and the Previous / Next links keep both choices. Each tab, and its Overview card, has its own colour from the
  theme (`--green`, `--warn`, `--milestone`, `--error`). Artists, Releases and Labels have a **List** /
  **Covers** menu; in Covers, the rank sits on the cover, the MusicBrainz icon comes before the name (releases: before the title and
  before the artist) and the plays read "N plays"; in List, the icon has a narrow column before the plays.
- **Layouts are remembered per kind** (**Covers** until you choose **List**), labels too (`label_view` cookie): one choice for every release list (artist pages, search, My Library, compilation artists:
  `release_view` cookie) and one for every artist list (search, My Library: `artist_view` cookie).
- **Detail pages** for every artist, release and track. On artist and release pages the plays column shows a bar next to the
  number: on an artist page the most played release (own or credited) is full width, and the most played track for the track tables;
  on a release page, its most played track.
- **Release date and labels** in a release page's header, once MusicBrainz has been asked: the original release date (of the release
  group, so a reissue shows when the music first came out; as precise as MusicBrainz knows it) and every label of that release, each
  linking to its label page. Beyond 4 labels, the first 3 show and **and N more** opens the rest. The labels come with the release's
  details (`release_cache.labels`, JSON, and the `labels` / `release_labels` tables); **Refresh** fetches them again.
- **Label pages** (`/label/{id}`, `App\Services\Labels`): a label's releases in your library (every release whose MusicBrainz
  release lists it), their artists and their tracks (each with its artist and release), each list most played first with its plays
  bar and last play; artists and releases have the **List** / **Covers** menu. The lists are tabs (below), Listens included.
- **Editions** on a release page with an MBID (signed in, `views/partials/release-editions-modal.php`): every edition of its album
  (`POST /release/{id}/editions`, `release_group_editions()`: the MusicBrainz release group, one request), the current one first and
  marked, then those with as many tracks, then the others, each part in `editions_sort()` order. Each row shows its cover (Cover Art
  Archive, loaded as it is scrolled to), date, country, format, labels, catalog number, number of tracks and status, with a link to
  MusicBrainz; a filter keeps the rows holding every word typed. **Use this edition** sends the picked MBID to Edit MBID.
- **Editions** on a label page (signed in, `views/partials/editions-modal.php`): moves the label's releases to their editions on
  another label. Pick the label (this one too, when labels were merged into it); each release is then checked on MusicBrainz, one
  request at a time from the browser (`POST /label/{id}/editions/find`, `label_edition_find()`): among the editions of its release
  group that list that label, one with as many tracks as the current edition, official first, then the same format, then the
  earliest (a date known only to the year comes after the precise ones of that year). Each row shows the current edition and the
  one found (date, country, format, labels, catalog number), or why there is none; releases already on that label, or without an
  MBID, are left out. **Switch** gives the ticked releases those MBIDs as Edit › MBID does (`release_mbid_replace()`, shared by
  every account), keeps the new edition's labels at once, and fetches their details and covers after the response.
- **Tabs** on artist, release and label pages (`views/partials/tabs.php`, `entity_tabs()`): one list at a time, each tab with its
  number of rows and an address of its own, the page's address with its name and the tab's word (`/artist/12-name/listens`,
  `/release/12-artist/34-title/listens`, `/label/5-name/releases`; the first tab is the page's own address, and `?tab=` of a label
  still opens its tab). Artist: **Releases** (credited releases under them), **Tracks** (tracks without a release first),
  **Listens**. Release: **Tracks**, **Artists** (a compilation's, and its first tab), **Listens**. Label: **Artists**, **Releases**, **Tracks**,
  **Listens**. A tab without rows is left out. The panels that ask the owner something (same name, credited artists, MusicBrainz
  matches) stay above the tabs. **Listens** lists the item's listens, newest first, as history rows (`Timeline::listensOf()`); an
  artist's are its own and its credited ones (as the plays in its header count them); a row is marked **Credited** unless the artists it shows are that artist alone (so a release whose artists were set to "A & B" has its listens marked on A's page, though they count in A's own plays). Only the open tab's
  listens are read. Signed in, they can be ticked, deleted and moved as on a day page, which then comes back to that page of the
  list (`listens_back()`).
- **Long lists are paged by 100** on the label, artist, release, track and period pages (artist, release and label: Listens; label: each tab; artist: releases, credited
  releases, tracks without a release, tracks; release: compilation artists, tracks; track: listens; all-time, year and month:
  listens), each list on its own:
  `?tracks=3` (`?releases=`, `?credited=`, `?loose=`, `?artists=`, `?listens=`). Below the list: "201–300 of 3,303" and the
  page links (‹ 1 … 2 3 [4] 5 6 … 34 ›); after the count in the list's title: "· 201–300". A page link swaps only that list's
  rows (`list_pager()` in `app/helpers.php`, the end of `assets/app.js`), puts the page in the address (reload, Back and links
  show it), brings the list's top into view when it was off the screen (at once when the system asks for less motion) and
  moves the focus to its title. `←` / `→` pick the previous / next page of the list taking the most of the screen (with none on
  the screen, the page's first list); they also work the Previous / Next links of the listening history, search and My Library
  (`rel="prev"` / `rel="next"`). A day page has no pager: there they go to the previous / next day. Not while typing in a
  field, with a window open, or with a modifier key. A selection (Move, Edit artists, Assign) covers the page shown; another page starts with none.
  Without JavaScript, the links open the page at the list. Plays bars are scaled on the whole list, so they compare across pages.
- **Compact bar** (artist, release, track and label pages, end of `assets/app.js`): once the page's header has scrolled out of
  view, a slim bar slides in at the top of the screen with the picture, the kind and the name (and the artists of a release or
  track), and on the right the list being read with its page ("850 Tracks · page 3 of 9"). Clicking the name goes back to the
  top, clicking the list goes to its top. It is built from the header and the lists' titles, takes no room in the page, and is
  hidden from screen readers (it repeats the page). On a phone it keeps only the picture, the name and the list. The day, month,
  year and all-time pages have one too (their header carries `data-mini-bar`, `$miniBar` in `views/partials/timeline-head.php`):
  the date as the header writes it, the number of listens and the previous / next arrows. Other pages set `$miniBar` (or
  `data-mini-bar` on their header) to `title`: the page's title (Overview, Artist of the month, Pixel grid, Year to
  year, Artist race, On repeat, Listening clock, Curiosity meter); `sections`: the title, the open tab on a page in tabs ("At a glance",
  "Releases") and the section being read, two side by side named together, the last one scrolled into while between two
  (Discovery, with its year, Top of each year, Binges, Release decades, Fresh or old, Weird stats, Every year); `sections tabs`:
  the same with the page's tabs after the section (Every year), on a second line on narrow screens. A section title with a count
  (`.ey-count`) reads "Every year: 6 artists" in the bar; `controls`: the title, the
  page's tabs and its order buttons (`[data-mini-controls]`; Lifespans, Comebacks), an order picked in the bar being picked in
  the page, then back to the top; My Library uses it too, with its four tabs and the page shown ("Page 3 · 201–300",
  `[data-mini-page]`). On narrow screens the order buttons take a second line.
  The header shows the label's logo (or, without one, the cover of its most played release), how many releases and artists, its
  plays and when you first heard it, and links to MusicBrainz and Discogs.
- **Documentation bar** (`docs/assets/docs.js`, `docs.css`; the documentation does not load the app's scripts): once a help
  page's title has scrolled away, a bar keeps the page's title and the section being read (the last `h2` reached) at the top;
  on phones they go in the top bar, which already stays there.
- **Label logos** (`App\Services\LabelLogos`, `storage/label-logos/`): one per label, shared by every account, kept as a PNG of at most
  600 px with its transparency, shown on a white tile (logos are mostly drawn for a white page). The **Label logos** job finds them
  on Wikidata: the label's MusicBrainz page links its Wikidata item, whose logo image (P154) is a Wikimedia Commons file, fetched
  as a PNG thumbnail through the Commons API. **Logo** on a label page (signed in) opens the same window as release artwork:
  upload, paste, a link, or a suggestion (its Wikidata logo, and the logo link MusicBrainz may have); **Invert colours** previews the
  negative (transparency kept) of the image about to be saved, or else of the current logo, and **Save logo** keeps it. A logo picked by hand is never
  replaced by the job; **Remove logo** leaves the label without one. Labels are told apart by their MusicBrainz id (by name when MusicBrainz gives none). Artists are
  the ones the listens were scrobbled under, counted on that label's releases only.
- **Release layouts** on artist pages: a menu in the Releases and Credited releases headings switches both lists between **List** (rows
  with plays and dates) and **Covers** (large artwork in a responsive grid, as many per line as fit; selecting and moving releases
  still works; a release with a MusicBrainz MBID shows the MusicBrainz icon, linking to it, before its title; in rows, in a narrow column before the plays). The choice is the
  one for every release list (`release_view` cookie).
- **Covers are links** in every list (My Library, listening history, day lists, top lists, Overview, milestones, artist pages): a cover
  opens the same page as the title next to it. The cover link is skipped by the keyboard and hidden from screen readers (`art_link()`),
  so each item is still reached once.
- **Discovery counts artists as credited**: the Discovery page, the discovery panel of the period pages and the Overview's Recent
  discoveries count a listen under the artists it is credited to (the track's or release's artists if you edited them, a combined
  artist "A & B" as its credited artists), so re-credited artists and combinations are never "discovered" themselves
  (`App\Services\CreditedArtists`). Releases and tracks are counted on their ids as before.
- **Artist page plays** come in two parts that never overlap: the plays that count for the artist (scrobbled under it, or moved to it
  by Edit artists; as My Library counts and ranks them) and, when there are any, "+ N credited plays": listens that count for a
  combination including it ("A & B" counts for A and for B) or for another artist of a list it is in (e.g. "14,438 plays + 2,108
  credited plays"). Renaming, merging and moving act on the listens that count for the artist only, so the select boxes, "Select all"
  and "Move selected…" only appear where something of the artist itself can be moved.
- **What comes next**: the **What comes next** link, on its own line in an artist or release page's header, opens a window with the artists (or releases) played right after it, up to 10, loaded only then (`GET /artist/{id}/next`, `/release/{id}/next`). One is listed when it came next twice or more (once is chance), and the link only shows when at least one did. A release counts only when 2 different songs of it or more were played before moving on: one song alone is shuffle or a playlist. Each time the artist's listens stop and another artist's listen follows within 30 minutes, that artist counts once; later than that, the session ended there. A bar per artist or release, and its share of those times (`App\Services\NextUp`).
- **Listening over time**: artist, release, track and label pages show a small chart in their header (right column; on a phone, full width under the heading, shorter): the listens of each year, from the year of the account's first listen to this one, hoverable with the common tooltip (and tapped on a touch screen, `data-tip-touch`). An artist's bars stack its own plays and, in a paler shade, its credited plays (counted as its page counts them); a label counts the listens of its releases. It is left out when every listen of the item falls on one day. A click opens a window, loaded only then (`GET /{artist|release|track|label}/{id}/over-time` with the `X-Earlog-Part: 1` header; without it the same content is a page of its own): the running total at the end of each month since the account's first listen (one axis), and one square per day from the item's first listen to today, shaded against the item's own busiest days, no milestones, scrolled to the week of its last listen. On a phone there is no window. Per-day counts are cached until the data changes (`App\Services\OverTime`).
- **Release pages and combinations:** a combined artist ("A & B") in the release header or the track list shows each member with a
  link to their own page, followed by a small ⧉ that links to the page of the combination. A track you have not edited shows the
  release's artists when you edited those (as it is credited), not the artist it was scrobbled under. The MusicBrainz icon (linking to MusicBrainz) comes before the title of an artist or release page that has an MBID,
  and before each artist (or member) with an MBID on the line under a release or track title, in a larger size. Both icons
  have the same size, so the title and the artist line up when both have one; a name without an icon starts at the left. The header
  starts with an ARTIST, RELEASE or TRACK eyebrow, at the same place as on the other pages; the cover, the title and the buttons sit at
  the same place on every artist, release and track page, however many lines the header has.
- **Rank and first listen** in the header of artist, release and track pages: the all-time rank in grey after the name (as in
  My Library, equal play counts share it; it links to the list page that holds it) and the date of the first listen after the play
  count (linking to that day, in grey and underlined). The play counts behind the ranks are cached up to an hour (`App\Services\Ranks`).
- **Artist badges** next to artist names (artist page title, Overview, listening history, My Library, top lists, day lists, Top, Discovery and the Nerd corner pages):
  a green **⬤ Every-Year Artist** for an artist listened to in every calendar year from your first listen's year through this one
  (needs at least two years of history; they are all listed on the Nerd corner's *Every year* page), and a gold **★** for an artist that was the #1 artist of at least one year (one star
  however many years; hover it for "#1 artist in 2019, 2020 & 2022"). The #1 is the same as on *Top of each year*. Nothing to set up.
- **Rename** artists, releases and tracks from their page (**Edit name**). Edits belong to your account only; the shared
  MusicBrainz data and other accounts are untouched, and **Reset to original** brings the original name back.

### Timeline (listening history by period)
Drill down from years to a single day. Every level shows linear bars (width = count relative to the largest bar of that chart),
the top artists and top releases of the period (also linear, against the first entry of each list) and the paginated listens.

| Page | Shows |
|---|---|
| `/all-time.html` | Scrobbles per year since your oldest listen, top artists and releases of all time |
| `/YYYY.html` | All 12 months of a year (months not reached yet are greyed out and not clickable) |
| `/YYYY-MM.html` | Every day of a month (future days greyed out and not clickable) |
| `/YYYY-MM-DD.html` | Full track list of one day, newest first: cover, track, artist, release and time, with checkboxes to delete listens |
| `/today.html` | Redirects to the newest day with listens (the **Listening history** menu entry) |

In the bar lists the date and count columns are only as wide as their widest entry, so the bars start right after them.
The breadcrumb (Years > year > month > day) is always visible; its *Years* link is the way to `/all-time.html`. The `<` / `>` buttons step by year, month or day and are
disabled at the date of your oldest listen and at the current date. Days are cut in the server's PHP time zone.
Year and month pages also show a **Discovery** panel (share of artists, releases and tracks heard for the first time in the
period, plus the most played new one of each). It is left out of the all-time page and of the first year's page, where everything is new
by definition. Year, month and all-time pages show top artists and top releases in their own panels, and vertical bar charts with hover tooltips: listens by hour of the day and by day of the week (plus by month of the year on the
all-time and year pages). Charts are linear and local to the server's time zone.

The all-time page ends with **Listens, artists, albums and tracks over time**: four running totals, month by month since the first
scrobble (an artist, album or track counts from the month it was first heard). Scrobbles use the left axis; artists, albums and tracks
share the right one. Both axes have the same number of steps (4, 5 or 6, whichever leaves the least empty room) so their gridlines line
up. It is a single SVG with no chart library; hovering a month shows its totals. A year's page shows the same chart, with that year's
months shaded.

Below the charts, the listens of the period, newest first, 100 a page (`?listens=2`), paged like the lists of an artist page;
`←` / `→` turn its pages. The `<` `>` buttons of the header move to the previous / next period; on a day page, which shows all
its listens on one page, `←` / `→` do the same.

### Credited artists, search, Now Playing
- **Several artists as one credited artist, without an import:** in **Edit artists** (release or track), a list of two or more artists
  is saved as one artist named "A & B" (another name can be typed), created or reused, whose credited artists are those artists; the
  release (or tracks) and their listens go to it. When artists are *added* to several tracks, each track's list is combined under its
  own name. The artists themselves, their pages and their other releases are not touched; the release shows under **Credited
  releases** on each of their pages, with all of its plays.
- **Credited artists card:** a red **Delete** button after Set/Change removes the MBID of a credited artist (after a confirmation); it is not
  looked up again until you set one. A credited artist without an MBID has a **Not on MusicBrainz** button (also a box when adding a new
  artist in the Credited artists modal), for an artist that MusicBrainz doesn't list: it is never looked up, so a namesake's MBID is not
  filled in. A credited artist without an MBID, deleted or marked this way, is not taken for a same-named artist of your library that has
  an MBID: it doesn't link to that artist's page, and the combined release doesn't show on it. Saving the list again keeps the mark. **Hide** (after Look up) says "this is one artist, not a combination" (for example "Antony and the
  Johnsons"): the credited artists disappear and its name is no longer split automatically, until you define credited artists by hand.
- **Search** is in the top bar of every page (press `/` to jump to it; on a phone it sits in the menu drawer, below the Highlights
  entries). Its matching listens (see Search above) match by artist, track or release, the artist as the history shows it: the
  artists credited to the track, else to the release (unless Various Artists), else the artist as scrobbled. A listen credited to
  other artists no longer matches the name it was scrobbled under. Invisible characters (zero-width spaces and joiners) are
  ignored: they are stripped from the search and from the names listens display, while the names as scrobbled keep them.
- The **merge search** matches names as you renamed them, and leaves out artists whose every listen is credited to other artists.
  Every word typed must appear in the name (so "Pt. I" also lists "Pt. II" and "Pt. III"); invisible characters (zero-width
  spaces) are ignored. Release searches show up to 100 results.
- **Now Playing** disappears when the track is over (the duration sent by the player) or after 10 minutes without an update.
- The Overview's **Top artists**, **On this day** and **Recent discoveries** show the artist's picture, else the cover of the artist's most
  played release in the period.

### Navigation, top bar, deleting listens
- **Now Playing** sits in the top bar of every page (cover, track, artist and release, LIVE) and hides itself when nothing plays. The
  Overview's **Recently played** list refreshes by itself (every 15 s, and shortly after a new track starts). The version is at the bottom
  of the sidebar.
- **On a phone** (620 px wide or less) the sidebar is a drawer: the ☰ button at the left of the top bar opens it; the backdrop, ✕,
  Escape or any menu link close it. The top bar keeps the logo (as in the sidebar, smaller) on the left and Now Playing on the right.
  Other phone layouts: the action buttons of artist, release and track pages fold into an **Actions ▾** dropdown (closed by a click
  outside, Escape or one of its buttons); the *Last* (last played) dates are short (`12-13` this year, `2025-12-13` before); the plays bars
  and the small headings above page titles are hidden.
- The **artist column** of the Overview and Listening history shows every artist: those you gave the track, else those you gave the
  release (Edit artists), else the artist the listen was scrobbled with.
- The **Last** column (last played) of My Library, artist and release pages shows the date; hovering it shows the date and time of that play.
  In My Library, search results and the release lists of artist pages, the date links to the page of that day.
- **Delete listens** (day pages and search results): tick listens (or select all; shift-click ticks every listen between the box clicked before and this one) and press the red **Delete selected** button at the
  bottom right; you come back to the same page. Only your own listens are deleted. Then, in this order, a track, release or artist is removed too **only if nothing at all
  needs it any more**: a *track* with no listen of any account, merge rule or other account's artist list; a *release* with no track, listen,
  merge rule or custom artwork; an *artist* with no listen, track or release, no merge rule, not credited by hand and not a credited artist of
  a combined artist. Anything still referenced is kept, as are metadata caches and cover files. It all happens in one transaction: if
  anything is still referenced the database refuses and nothing is deleted.

### Whole-history views
Top and Discovery have their own entries under **Highlights** in the menu; the others are cards on **Nerd corner** (`/nerd-corner.html`, also under Highlights, highlighted on each of them, whose breadcrumb leads back to it). The all-time, year, month and day pages are under **Listening history**:

| Page | Shows |
|---|---|
| `/top.html` | **Top of each year**, newest first, in two tabs. **At a glance**: the #1 artist, #1 release and #1 track of every year, one row per year, fixed row height so the three columns stay level (a year without a release or track keeps an invisible padding row). **Detailed** (`?view=detailed`): a panel per year, laid out like Discovery's: for artists, releases and tracks, the #1's listens as the big number with its share of the year's listens, then the 3 most played, each with a bar against the #1 (a close race or a clear winner). The year links to the year page. |
| `/monthly-top.html` | **Artist of the month**: the most played artist of every month, one row of twelve per year, newest first, with its picture (or the cover of its most played release that month), its listens, and on hover its share of the month. The picture opens the month's page, the name the artist's. Counted in one pass over the listens (per local month and artist), saved like the other whole-history pages. |
| `/discovery.html` | The Discovery panel of every year (new artists, releases and tracks with share, bar and top discovery), newest first; the running year is marked "so far". The oldest year is left out: nothing came before it, so it would always read 100 %. |
| `/pixel-grid.html` | One square per day since your first listen. Rows are Monday to Sunday, columns are weeks (oldest left, today right), with year and month labels along the top. Five red shades are picked by percentile of your own active days; milestone days are gold. Each square links to that day. |
| `/year-to-year.html` | A barcode: one row per year, one thin bar per day, placed by calendar date in 366 columns (Feb 29 has its own), so every month lines up across years. |
| `/lifespans.html` | **Lifespans**: two tabs like the library's, **Artists** (your 100 most played) and **Releases** (your 100 most played, with their artist; `?kind=releases`), one row each, with the artist's picture or the release's cover: a line from the first to the last listen, and a block for every month with listens, brighter the more you played them that month (against that artist's own busiest month). Each tab is sorted by first listen, most played, longest span or latest listen (kept in the address: `?sort=plays` for the artists, `?release-sort=plays` for the releases), each order with a short summary above the chart written from the rows (who was there from the first year, who leads, the longest and shortest spans, who was played lately and who is gone); hovering a month shows its listens. Saved like the other whole-history pages. |
| `/binges.html` | **Binges**: the 10 artists, releases and tracks you played most in 7 days in a row, one week each (an item's best week only). Each row gives the dates (linking to the first day), a bar per day of that week (hover for the day and its listens) and the total. A summary above names the biggest artist binge, its daily average and its busiest day. Saved like the other whole-history pages. |
| `/comebacks.html` | **Comebacks**: three tabs like the library's, **Artists**, **Releases** (`?kind=releases`) and **Tracks** (`?kind=tracks`), each row with the artist's picture or the cover: played again after a year or more without a listen, with at least 10 listens before the silence and 10 within 90 days of the return (a release needs as many as the tracks of it you played, at least 3: a 3-track EP played through once on each side counts; a track needs 3 on each side); each one once, with its longest silence. Per tab, the 25 longest silences, or the 25 latest returns (**Latest**, kept in the address as `?order=latest` for the artists, `?release-order=latest` for the releases, `?track-order=latest` for the tracks), or the 25 longest **Gaps** (`?order=gaps`): the longest time between two listens of each one, with none of the rules above, and a note under each order on how it is counted, drawn like the lifespans: a block per month with listens, the silence as a dashed line, the month of the return highlighted, its length on the right. Hovering a month shows its listens, hovering the silence its dates. A summary above names the longest (or latest) comeback, says when it came back on the very same date ("20 years later to the day"), and how many came back. Saved like the other whole-history pages. |
| `/on-repeat.html` | **On repeat**: tracks played over and over, back to back: a run is the same track scrobbled 3 times or more in a row (it breaks after 2 hours without a listen; a second scrobble within 30 seconds is not counted). A track on repeat comes back after about its own length each time, so at least 60 % of the gaps between the plays must be within 6 % (or 6 seconds) of their median: different tracks that only share a name ("Untitled", a beat tape whose tracks all have the same title) come back after uneven gaps and are left out. A chart of every run, one dot per run on the calendar, higher the more times (hover for the track and the day, click to open that day), then the 24 tracks with the longest runs: the day, from what time to what time, how many times and how long. A summary above names your record and counts the runs. Saved like the other whole-history pages. |
| `/listening-clock.html` | **Listening clock**: listens by day of the week and hour (local time), as a heatmap with the totals per day and per hour; a year picker shows one year alone (`?year=2012`). Below, the night artists and the morning artists of the year shown: of the artists with 100 listens or more (30 within one year), the 12 with the biggest share of their listens between 00:00 and 06:00, and between 06:00 and 12:00, with a bar for that share. A summary names your busiest slot, day and hour. Saved like the other whole-history pages. |
| `/curiosity.html` | **Curiosity meter**: how many different artists in every 100 listens, month by month. Each month is cut in blocks of 100 listens in a row (what is left at the end of the month is not counted) and scored with the average of its blocks, so busy and quiet months compare fairly. A bar per month with the 12-month average as a line (hover for the listens, the new artists and the most played artist; click to open the month), then the 8 most curious and the 8 most loyal months among those with 300 listens or more, each with a bar for its score and the picture of its most played artist; the curious months name their 3 most played artists, the loyal ones the first. Saved like the other whole-history pages. |
| `/decades.html` | **Release decades**: your listens by the year their release first came out (the original date, fetched with the release's details, not a reissue's; compilations and DJ mixes left out, their date says nothing about the music), with how many listens have one. A bar per release year, each decade in a color of its own, the same on every chart; each year of listening as a column split by decade (hover a part for its listens, its share and the average age of that year's music); and every decade with its share and its 3 most played releases. A summary gives the average age of the music when played, the year by which half of it came out and the leading decade. Built again once 100 more original dates have been fetched. |
| `/fresh-or-old.html` | **Fresh or old**: how old each release was when you first played it, in six groups: release week (or before it), first year, 1 to 5 years, 5 to 10 years, 10 to 20 years, 20 years or more. A release counts once 2 of its tracks were played and it has an original date (compilations and DJ mixes left out); one released before the history starts and first played in its first 90 days is left out too, as it may have been found before. A date given as a year only never counts as release week. One split bar for all the releases with their numbers, a column per year of first listens, then the 10 most played **Day-one finds** and the 10 **Oldest finds** (played 5 times or more). Built again once 100 more original dates have been fetched. |
| `/every-year.html` | **Every year**, in three tabs (Artists, Releases with `?kind=releases`, and Tracks with `?kind=tracks`): what you played in every calendar year from your first listen's year through this one, then what missed only 1, 2 or 3 of those years, in groups by years missed, most played first. A row each, with a cell per year, brighter the more it was played that year (against its own busiest year), and a dashed cell for a year without a listen. Needs two calendar years of history. |
| `/weird-stats.html` | **Weird stats**: six cards about the listening itself (first listen, days since then, the **Eddington number**: the largest E with E days of at least E listens each, and the most popular year, month and day, each a link to its page), then three tabs (Artists, Releases with `?kind=releases`, Tracks with `?kind=tracks`). Each tab gives its **cut-over point** (the largest X with X artists, releases or tracks of at least X listens each) and lists of 10: **Most weeks** (Monday to Sunday weeks with a listen), **Biggest climbers** (the biggest jump in the all-time ranking in a single month; a first listen climbs from below everything heard before), **New in a single month** (with the 3 most played of them), **Golden oldies** (the oldest average listen date, with 50, 30 or 15 listens or more), and for artists and releases **Most different tracks** (by name) and **One-hit wonders** (the most played with a single track). All in local time. |
| `/eddington.html` | The days behind the Eddington number, busiest first, each with its most played artist and the cover of its most played release, in My Library's list layout. |
| `/cut-over.html` | The artists (`?kind=releases`, `?kind=tracks`: releases, tracks) behind the cut-over point, as in My Library, without its tabs. |
| `/artist-race.html` | Up to 10 of your 200 most played artists (5 at first; **Reset** goes back to them), their running totals drawn against each other. **Absolute** puts them on the calendar; **Relative** starts each line at that artist's first listen, so it shows who caught on fastest. Hovering shows every artist's total at that point. The choice is kept in the address (`?a=12,34&mode=relative`), so a race can be bookmarked or shared. The list of artists is saved like the other whole-history pages; the listens of the artists picked are read from `/artist-race.json?ids=…`, counted per day. |

Pixel grid and year to year show a tooltip on hover and keyboard focus (date, listens, and on a milestone day the milestone and the
track that crossed it), and list the **Milestones** below. A milestone is the exact scrobble that crossed every `EARLOG_MILESTONE`
(default 25 000) listens, found by ordering your listens by time; hovering its date shows the date and time of that scrobble. Every date is walked, so a day without listens is shown as 0.

### Now Playing
The card shows the track playing right now, with its cover. It refreshes itself while the page is open (every few seconds
until a cover is found, then less often), and appears or disappears when playback starts or stops. When the release is not in
your library yet and the scrobble carries no release MBID, the cover is found by searching MusicBrainz for the release.

### Metadata from MusicBrainz
- **Releases**: title, credited artists, date, release group and a 250 px cover from the Cover Art Archive
  (release first, release group as fallback), keyed by release MBID.
- **Artist MBIDs** and **release MBIDs** are looked up automatically. A clear match is stored; when several MusicBrainz
  entries could match, the best candidates are saved and you choose on the artist or release page.
- **Combined credits** such as "AK420 & Alcynoos" (several artists in one field) are split, and every artist is matched
  to its own MusicBrainz artist.
  Each credited artist also gets an artist page of its own (an existing artist is reused, never duplicated), which lists the
  releases of the combination under **Credited releases**; the releases stay on the combined artist. A release already listed
  under the artist's own **Releases** is not repeated there: its row counts the combination's listens of it too.
- Pasting a MusicBrainz link into **Edit MBID** works as well as pasting the bare MBID.
- An artist MBID that another artist already has is refused (they are the same artist: merge them), unless that other artist
  is a left-over row nothing uses (no listens, tracks, releases, credits, edits or merges, for any account), or an artist you merged
  into this one: it then gives the MBID up. This holds for Edit MBID, the review suggestions and the **Artist MBIDs from releases**
  job; the refusal names the other artist (in Edit MBID, with a link to it).

### Release-less tracks and release artists
- **Tracks without a release.** On an artist page they get a panel of their own. Tick one or more,
  press **Assign to a release...**, search your releases (the artist's own come first) and confirm: you land on that release's page.
  Every track keeps its own artist; the release's artists are not changed. Later scrobbles of the same tracks go to the release too.
  A release that is not in your library can be given as a MusicBrainz release link or MBID instead. If a release with that MBID
  already exists, it is used. Otherwise the title and artist credit are read from MusicBrainz (one request, in turn with the jobs)
  and the release is created under this artist when the credit is its name, else under the credited artist. A release with the
  same title and artist that has no MBID yet gets this one rather than a twin. The cover and details are fetched in the background.
- **Edit artists** (release page). Add, remove or replace the artists a release is credited to in your library, in one modal.
  The list is per account (`user_release_artists`; the shared release keeps its original artist). It labels the release, puts it in
  that artist's discography, and moves its listens: they count for that artist (plays, charts, history, discoveries, exports), except
  those of tracks whose own artists you edited, and later scrobbles of the release follow (`App\Services\ArtistEdits`). The release and
  its tracks keep their rows, so their cover, merges and pages stay; only the listens' artist (`listens.artist_id`, `artist_name`)
  changes. A release needs at least one
  artist; **Reset** goes back to the original one, and its listens to the artists they were scrobbled under. Without an edit, a
  release MusicBrainz credits to a combination ("A & B", `releases.artist_id`) counts for it the listens of its tracks by A or by B,
  as if you had edited it; a track by another artist keeps its listens (a compilation credited to its first artist, for example).
  Your own edit, and Various Artists, come first. When the credited artists of a combination change (defined by hand, hidden, or
  found by the credits job), the listens of its releases follow (`ArtistEdits::creditsChanged()`).
- **With Various Artists:** a Various Artists release takes its artists from its tracks, so Edit artists is not offered; the hand-made
  list is kept (its listens count for their tracks' artists meanwhile) and applies again when you unmark it. **With combined credits:**
  you can credit a combined artist ("A & B") to a release, and it then also shows under **Credited releases** on the pages of A and B.

### Same-name artists, credits by hand, deleting MBIDs
- **Artists that share a name** have their own rows, pages, MBIDs, releases and tracks. A scrobble that carries an artist MBID goes to the
  artist that has it; a scrobble with only the name goes to the artist you chose for that name (**Use this artist for new scrobbles
  named...**, default: the oldest). To separate artists, tick releases or tracks on an artist page and **Move selected...** them to another
  artist of your library or to a **new artist** (same name, MBID optional). Your listening history follows (per account, nothing shared is
  rewritten) and later scrobbles of the moved items go there too. A release that other releases were merged into, or a Various Artists
  release, cannot be moved as a whole (move its tracks). A moved release or track loses the artists you gave it with Edit artists: the
  move sets its artist. The database structure is brought up to date automatically at start-up (ids and links are kept).
- **Spelling case:** a scrobble or an imported listen whose artist, release or track name is already in your library in another case
  ("smuv" for "SMUV") goes to that row and takes its spelling, so one artist is not split by how a scrobbler capitalised it. A row whose
  name matches exactly always comes first; renames and merges match names exactly.
- **One artists modal** serves the release artists (**Edit artists**), the track artists and the credited artists of an artist
  (**Credited artists**): pick artists of your library, or **add an artist by name and optional MBID** (created when you save; with an MBID
  it reuses the artist that has it). For credited artists, list the individual artists behind a name such as "Pedro Lima E Os Leonenses",
  even when it has no recognised separator; "Split" fills the list from a word or sign. Automatic parsing never overwrites it; **Look up**
  finds the MusicBrainz artists.
- **A release credited to a combination** ("A & B") counts all of its plays on the combination's page, and as credited plays on the
  pages of A and of B (their listens of other releases count only what counts for them).
- **Releases that share a title** (two different "Nervosas" by "Nervosas") have their own rows, pages, MBIDs and tracks, like artists. On a
  release page tick tracks and **Move selected tracks to another release...** to another release of your library or to a **new release**
  (same title, MBID optional). A scrobble that carries a release MBID goes to the release (of that title and artist) that has it; a title-only
  scrobble goes to the release you chose (**Use this release for new scrobbles of...**, default: the oldest); tracks you moved keep
  following their release.
- **Moving single listens** (day pages and listen searches, next to Delete): the ticked listens go to another release of your library or to
  a new one (title, MBID optional), each on the track of the same name, keeping its artist. Past listens only: no rule is added, so later
  scrobbles go where they always went. Each move is recorded (`listen_moves`, `listen_move_items`: where every listen was) and listed under
  **Moved listens** in Settings › Merges, where **Undo** puts the listens back (following the merges made since); undoing a merge leaves
  moved listens where they were put.
- **Delete MBID** (artist and release pages, in Edit MBID): removes a wrong MBID for good. Scrobbles carrying it and the workers do not put
  it back; Refresh or Edit MBID set a new one. Artist and release MBIDs are shared by all accounts.
- When a release's MBID is changed or deleted, the old MBID's cached details and cover are dropped, unless another release still
  uses that MBID. If the old MBID is used again later, its details and cover are fetched again.
- **Merging several at once**: the merge modal of an artist, release or track has a checkbox per candidate and **Select all shown** (a
  label merges one at a time). They are merged into the item you are on in one all-or-nothing operation (everything is checked first,
  duplicates count once, one confirmation). Each merge is recorded right after it runs, so each can be undone on its own.

### Track artists
Edit the artists of a track in your library, from the **track page** (**Edit artists**) or from a **release page** (tick one or more
tracks, then **Edit artists of N tracks**). With several tracks you choose between *setting exactly* these artists and *adding* them to
what each track already has; **Reset** goes back to the artist the track was scrobbled with. At least one artist is always kept.
- The list is per account (`user_track_artists`). It labels the track (track and release pages, rankings, top lists), puts it on the
  listed artist's page (the track leaves the page of an artist you removed) and moves its listens: they count for that artist, whatever
  its release's list says, and later scrobbles of the track follow. Two or more artists are saved as one credited artist ("A & B"). It
  never touches the release, its artists or the track's own row; **Reset** gives the listens back to the artist they were scrobbled under.
- The release's own artist list and the track's list are independent: editing one never changes the other. A Various Artists release
  lists the artists of its tracks, edited lists included. A combined credit ("A & B") can be added as one artist.

### Compilations (Various Artists)
A compilation scrobbled track by track creates one release per artist. Merge them, and tick **Mark the kept release as Various Artists**
in the merge modal (or use **Mark as Various Artists** on a release page; **Not Various Artists** undoes it).
- The release is listed as "Various Artists" (release page, rankings, top lists, merge search) instead of under one artist.
- Every track keeps its own artist; the release page shows a **Compilation artists** card with each participating artist once,
  linked to its artist page, with its picture, track count, plays and MusicBrainz link (in rows, in the same narrow column before the plays as the
  artist page's release lists). Like the artist page's release lists, it
  switches between **List** and **Covers** (one choice for every such list, kept in the `release_view` cookie).
- The mark is stored per account (`user_various_releases`), like merges: other accounts are not affected, and the shared `releases` row
  keeps its original artist. Merging a Various Artists release into another release makes the kept one Various Artists too.
- Later scrobbles join the compilation automatically: when they carry the compilation's release MBID, or when an artist is seen with
  that exact title for the first time. An artist's own existing release with the same title is never pulled in.
- Cover suggestions search by title only, since there is no single artist. Set the release MBID by hand if MusicBrainz lookups
  by artist would be wrong (the automatic lookup searches with the release's original artist).

### Artwork
- **Add / Edit artwork** on every release page: drag and drop, browse, paste from the clipboard, an image URL, or
  suggestions from the Cover Art Archive (this release, its release group and other editions), iTunes and Deezer.
- Local images are resized in the browser to at most 1500 × 1500 px (aspect ratio kept, never cropped). Images fetched from a
  URL are downloaded and resized by the server. The server re-encodes every image as JPEG, strips metadata, caps it at
  1500 px and creates a 250 px thumbnail for lists.
- Custom artwork is shared by all accounts and always wins over the MusicBrainz cover. It can be removed again to bring the
  MusicBrainz cover back, downloaded, and uploaded to MusicBrainz through a link to the release's *Add cover art* page.

### Merging
Artists, releases and tracks can be merged from their own page (**Merge** button). The page you are on is kept by default;
**Reverse merge order** keeps the other one. The modal lists close matches from your library with their cover, and states
which item is kept and which is merged into it.

- Merging artists moves releases, tracks and listens; merging releases moves tracks and listens; merging tracks moves listens.
- A merge only changes **your** library. Other accounts keep their data.
- The merge is remembered: later scrobbles of the merged item go to the kept one automatically.
- The page of a merged item leads to the kept one (a temporary redirect, since a merge can be undone), and so does a release or
  track address that still names a merged artist or release, so old links and bookmarks keep working. Arriving that way, the kept
  page says which item was merged into it, with a link to undo that merge.
- The merge box also offers artists with no listens of their own that you credited by hand (Edit artists), or that are part of a
  combination you listened to (matched by MBID, or else by name, as on the artist page): a duplicate met only as a member can be merged.
- A merged release loses the artists you set on it by hand (Edit artists); the kept release keeps its own. When they differ, the
  merge window and its confirmation say so, naming both (`Merger::releaseEdits()`).
- **Labels** merge the same way, from a label page (`App\Services\Labels::merge()`, rule kind `label`). No listen moves: the
  releases of the merged label are listed under the kept one in your library (My Library, label pages, release pages), and a release
  that has both labels shows the kept one once. Releases that come in later with the merged label go to the kept one too. Labels
  stay shared: the merge only changes which label your lists show, and other accounts still see both. Label merges are not part of
  an account export.

#### Undoing a merge
**Settings › Merges** lists everything you merged, newest first, with a filter by name: artist and label merges one per line, release and
track merges grouped under the item they went into (a compilation can take dozens; a click opens the group), Various Artists
releases marked with a **VA** badge. The page of a kept artist, release, track or label
also lists, under its title, what was merged into it (*Merged into this: … Undo*); a Various Artists release, which often has dozens,
only says how many (*99 releases merged into this ›*) and links to its group in Settings › Merges, opened and highlighted.

- **Undo…** opens a page that says what undoing changes before anything is done: how many listens go back and where, how many merge
  rules are removed, and which rows left without use are removed. **Undo merge** then does it in one go.
- Every listen keeps the names it was scrobbled with, so undoing does not depend on a record: the merge's rules are removed and the
  kept item's listens are routed again, exactly as new scrobbles would be. Those scrobbled as the merged item go back to it; the
  kept item's own listens stay. This works for every merge, old or new.
- Undoing an artist merge also brings back the releases and tracks it moved; undoing a release merge brings back its tracks.
- Merges also keep a record (`merge_log`) of what else they change: earlier merges they re-aimed, an MBID copied onto the kept item,
  hand-made artist lists, the Various Artists mark. Undoing puts those back too. Merges made before undo existed have no record:
  undoing them restores the listens, rules and releases, and leaves those other changes as they are (the undo page says so).
- Listens moved by hand to another release (**Moving single listens**) are not routed again: they stay where they were put.
- When none of the kept item's listens can be told apart (scrobbled with the same names), they all stay; undoing still separates
  the two items, so links and new scrobbles of the merged item stay on it.

### Other
- **Discogs search** button on artist, release and track pages.
- Registration, login by user name or e-mail, per-user API token that can be regenerated.
- User names: 2 to 32 characters among `a–z A–Z 0–9 . - _`, unique whatever their case (login and `/u/<name>` ignore case).
  Passwords: 10 to 128 characters, stored with Argon2id (or, where PHP lacks Argon2, bcrypt over a SHA-384 of the password, so
  no part of a long password is ignored). A password stored as plain bcrypt is accepted and re-stored in the current form at the
  next login.
- Settings page in tabs: profile visibility and the link to your profile, change your user name, email and password (each asks for
  the current password), connection details with copy buttons, relay, workers, import and deletion of your scrobbles.
- **Language:** English, French, and any language whose file is in `app/lang/` (see [Translating Earlog](#translating-earlog)).
  **Settings › Account › Language** stores the choice (`users.language`; empty means Automatic, the browser's `Accept-Language`,
  else English); visitors of a profile get their own browser's language. Every page is translated, with the messages of its forms
  and actions and the texts its scripts write (the Nerd corner's charts, the artist race, the Metadata jobs); the help pages
  (`docs/`), the API, the command-line scripts, the lines the Metadata jobs write in their logs and the error texts of the services
  (a failed merge, a refused download…) are in English. Cached results are kept per language and rebuilt when its file changes.
- **Theme:** every colour and corner radius is a CSS variable in the `:root` block at the top of `public/assets/app.css`; the
  stylesheet itself has no hard-coded colour. **Settings › Theme** lets each account change them: one row per variable (grouped:
  surfaces, text, accent, notices, jobs and badges, corners) with a short note on what it paints, a colour picker (plus an opacity
  slider for see-through colours) or a px field, a live preview, ↺ to put one value back to the chosen theme's and **Reset all to default**. Only the
  values that differ from the defaults are stored (`users.theme`, JSON); a profile is shown with its owner's theme, visitors
  included. Visitors (not signed in) also get a **Theme** menu at the bottom of the sidebar to try the ready-made themes or the
  original palette on that profile, as they come, with the default corners (`Theme::forVisitor()`): the choice is kept only in their browser
  (`earlog_theme` cookie, one year; only names from the menu are read) and changes nothing on the server. The list is read from `app.css` itself, so a new variable appears in the tab by itself (add its description in
  `app/Services/Theme.php`). Values are checked strictly (`#rrggbb`, `rgba()`, 0–40 px) before they reach the page.
  `--input-bg` (text fields and dropdowns), `--control-bg` (buttons, button groups, tabs) and `--inset-bg` (cover placeholders,
  tooltips, MBID chips, month labels, warning notices) start from `--side`, and `--input-text`, `--control-text` and `--inset-text`
  from `--text`; a saved theme keeps their own values, so changing the sidebar or the main text later leaves them alone.
  One colour is not offered: `--labels` (the Overview's Labels card, My Library's Labels tab) is worked out from the theme
  (`Theme::labelsColour()`): the hue farthest from the accent and from the artists, releases and tracks colours, as light and
  as colourful as the theme's `--error` (in OKLCH), so it never looks like the Listens card next to it, whatever the accent.
  A **Theme** dropdown above the rows fills in every colour from one of twenty ready-made themes (dark: Midnight,
  Forest, Amethyst, Ember, Ocean, Gruvbox Dark, Monokai Pro, Monokai Pro Classic, Monokai Pro Spectrum, Monokai Pro Ristretto, Monokai Pro Octagon, Monokai Pro Machine; light: Paper, Sky, Mint, Lavender, Sand, Gruvbox Light, Monokai Pro Light, Monokai Pro Sun) or the original palette, leaving corners alone;
  nothing is saved until **Save theme**. The chosen theme is stored with the colours (`preset`; for themes saved without it, the ready-made theme with the same background and accent) and is the baseline of the rows: a colour shows a dot when it differs from that theme's value, corners when they differ from the defaults. Light themes also store `color-scheme: light` so native controls and scrollbars follow.
  The palettes live in `Theme::PALETTES`; overlays, notices and inputs are derived from them. Gruvbox and Monokai themes take their accent from a non-red colour of their palette (Gruvbox: blue; Monokai Pro Classic and Machine: green; Spectrum, Octagon and Light: blue; Ristretto: purple; Sun: green), so red stays the colour of warnings and deletions; Monokai Pro keeps its pink. The text on primary buttons (`--on-accent`) is white or the theme's dark tone, whichever contrasts more with the accent.

---

## Requirements

- **PHP 8.1 or newer** with these extensions: `pdo_sqlite`, `curl`, `gd` (with JPEG, PNG, GIF and WebP), `sodium`,
  `mbstring`. `exif` is optional (it only helps with rotated JPEGs).
- A web server whose document root is **`public/`** and that sends every request that is not a file to `public/index.php`.
- A writable **`storage/`** directory (database, covers, lock file).
- Outgoing HTTPS access to `musicbrainz.org`, `coverartarchive.org`, `archive.org` and, for artwork suggestions,
  `itunes.apple.com` and `api.deezer.com`; for label logos and Commons pictures, `www.wikidata.org`, `commons.wikimedia.org`
  and Wikimedia's image servers (`*.wikimedia.org`).

## Installation

### With Docker
The image is published on the GitHub Container Registry, `ghcr.io/damsmcfly/earlog`, for amd64 (PCs, most servers) and arm64
(Raspberry Pi, many NAS). Only `docker-compose.yml` is needed: put it in an empty folder, set `TZ` and `EARLOG_CONTACT` in it (see
below), then in that folder:

```sh
docker compose up -d
```

Then open `http://localhost:4180` (or the server's address on port 4180; to use another port, change the left number of `ports:` in `docker-compose.yml`) and go on with step 3 below.

- **Versions:** `:latest` is the newest release; a version number (`ghcr.io/damsmcfly/earlog:1.2.1`) stays on that version.
- **Building it yourself** from the project files: in `docker-compose.yml`, replace the `image:` line with `build: .`, then run
  `docker compose up -d --build` in the project folder.
- **Publishing** (for whoever maintains a copy): `.github/workflows/docker.yml` runs the tests, builds both images and publishes
  them to `ghcr.io/<owner>/<repository>` when a version tag such as `v1.2.1` is pushed (`:1.2.1`, `:1.2` and `:latest`); **Run
  workflow** on the Actions tab publishes the current branch as `:edge`. A new package is private: make it public once, in its
  package settings on GitHub.

- **Settings** are in the `environment:` block of `docker-compose.yml`: set `TZ` to your time zone (it decides what "today" and
  each day of your history are) and `EARLOG_CONTACT` to an e-mail or URL for MusicBrainz, then run
  `docker compose up -d` again. Every setting of *Configuration* below can be added there.
- **Your data** is in `./storage` (database, covers, artist pictures, sessions, exports): back this folder up.
- **Importing:** put export files in `./import`, then use Settings › Data › Import.
- **Folder permissions:** the web server and the jobs run as `www-data` (id 33). At start-up the container hands `./storage` and
  `./import` to that user, then checks that it can write to them; when it cannot, the container's log says which folder and what to
  do. A Synology NAS applies its own permissions (ACLs) on top: in File Station, give *Everyone* Read and Write on the project folder,
  its child folders and files, then restart the project.
- **Background jobs** run inside the container, as the cron lines of *Command-line scripts* would: the ListenBrainz relay every
  minute, and the three MusicBrainz lookup workers every 15 minutes (`EARLOG_WORKER_MINUTES`, `0` = never;
  `EARLOG_WORKERS=0` stops every background job). A round starts only when the previous one is over. `docker compose logs -f`
  shows what they report: one line per worker that did something, such as
  `release-metadata-worker: Done: 412 ok, 37 to review, 9 without a match or failed.`
- **Command-line scripts:** `docker compose exec -u www-data earlog php scripts/<script>.php …`, for example
  `docker compose exec -u www-data earlog php scripts/import-history.php <username> --source=lastfm`.
- **Backups:** a copy of the database every day in `./storage/backups`, the newest 7 kept (`EARLOG_BACKUPS`); see
  [Backing up and updating](#backing-up-and-updating).
- **Updating:** `docker compose pull`, then `docker compose up -d` (`./storage` and `./import` stay as they are). The database is
  upgraded at start-up. Built yourself: replace the project files, then `docker compose up -d --build`.
- **HTTPS:** put a reverse proxy (Caddy, Traefik, nginx…) in front of port 4180. When it sends `X-Forwarded-Proto: https`, sign-in
  cookies are marked Secure and Settings shows `https://` addresses. Visitors' own addresses are read from `X-Forwarded-For` when
  the proxy is on a private network, so the sign-in limits apply per visitor, not to the proxy.

### Without Docker

1. Put the project somewhere your web server can serve `public/` from.
2. Make sure `storage/` is writable by the PHP process. The database and the tables are created on the first request.
   If your host cannot point the site at `public/` (shared hosting often serves the folder you upload), upload the project as it is,
   **with its hidden `.htaccess` files** (some FTP clients skip files whose name starts with a dot): the one at the root sends
   every request to `public/`, and those in `storage/` and `import/` refuse all access, so the database can never be downloaded.
   `public/.htaccess` sends `http://` visits to `https://` (except on `localhost`, `127.0.0.1`, `*.test`, `*.local`, private network
   addresses, machine names without a dot and addresses with a port such as `:4180`), so the
   site needs a certificate; most hosts offer a free one. With `mod_headers`, it also lets browsers keep the files of `/assets/` for a
   year (the pages link them with `?v=<file date>`, so a new version is fetched at once).
3. Open the site, **create your account** (the first account can always be created; after it, registration is closed unless
   `EARLOG_REGISTRATION=open`, see *Configuration*), and open **Settings** to find your API token, connection details and
   profile link (profiles are public unless you switch it off there).
4. Point your scrobbler at the server (see below).
5. If you want the ListenBrainz relay, create an encryption key first (see *Configuration*).

### Connect a scrobbler
In any ListenBrainz-compatible client, set:

| Setting | Value |
|---|---|
| Server / API URL | the address of your Earlog site (shown in Settings) |
| Submission endpoint | `/1/submit-listens` |
| Authorization | `Token YOUR_API_TOKEN` |

The token is shown **once** when it is generated. It is stored only as a hash, so a lost token cannot be read back; use
**Regenerate API token** in Settings to get a new one.

## Configuration

| Variable | Purpose | Default |
|---|---|---|
| `EARLOG_STORAGE` | Folder of everything the server writes: database, covers, artist pictures, caches, sessions, exports, backups | `storage/` |
| `EARLOG_DB` | Path of the SQLite database file | `earlog.sqlite` in the storage folder |
| `EARLOG_AUTO_METADATA` | Set to `0` to switch off the automatic background lookups after each scrobble | on |
| `EARLOG_CONTACT` | E-mail or URL put in the User-Agent sent to MusicBrainz, the Cover Art Archive and Wikimedia (`Earlog/<version> ( … )`; other image hosts get a browser-like one), as they ask. It identifies whoever runs the server, never a user. While it is unset, Settings → Metadata shows a reminder, and a job's log suggests it when MusicBrainz starts throttling | `self-hosted scrobbler` (for Wikimedia, which refuses a User-Agent without a contact: Earlog's GitHub address) |
| `EARLOG_MUSICBRAINZ_URL` | Address of a MusicBrainz mirror (such as one run with musicbrainz-docker), without `/ws/2`, for example `http://192.168.1.20:5000`. Every MusicBrainz request goes there instead, without the one-request-per-second pace. The mirror needs its search indexes, since most lookups are searches by name. Covers still come from the Cover Art Archive. An address that is not `http(s)://` is ignored | musicbrainz.org |
| `EARLOG_PUBLIC_URL` | The address people reach the server at (`https://music.example.com`, an optional path allowed). The stats API's links (pages, covers, pictures) start with it, whatever address the program called, such as `http://earlog` inside Docker or a LAN address | the address of the call (`Host` header, `https` behind a proxy that says so) |
| `EARLOG_UPDATE_CHECK` | `0` stops the daily question to GitHub about a newer version (see *Updating*) | on |
| `EARLOG_MILESTONE` | A milestone every N listens on the pixel grid and year-to-year pages | `25000` |
| `EARLOG_REGISTRATION` | `open`: anyone who reaches the site can create an account. `closed`: only the first account can be created, and the sign-in page no longer offers to create one. Artists, releases and MBIDs are shared between accounts, so open it only to people you trust (for example while they sign up, then close it again) | `closed` |
| `EARLOG_LOGIN_PATH` | A sign-in address of your own, such as `/my-door` (one path segment: letters, digits, `.` `_` `~` `-`). `/login` then answers 404, the *Sign in* link disappears for visitors, and pages that need an account (Settings, a private profile) answer 404 instead of leading to the sign-in page. Signing out leads to it. Bookmark it: nothing on the site shows it. This keeps bots that look for sign-in pages away; the sign-in limits below are what protect the account. A value that is not valid or that another page already uses is ignored (the page stays at `/login`), and removing the setting brings `/login` back | `/login` |
| `EARLOG_SOURCE_URL` | Address of this copy's source code, linked as **Source** next to the version in the sidebar (an `http(s)://` address). A changed copy points it to its own code, as the AGPL asks | `https://github.com/damsmcfly/earlog` |

**Without access to the server configuration** (shared hosting): copy `config.example.ini` to `config.ini` in the project
folder (next to `app/` and `public/`, outside the web root) and set the values there, one `EARLOG_… = value` per line. It is
read by the site and the scripts alike, and stays when you update. A variable set in the environment (Docker, `SetEnv`) wins
over the same line in `config.ini`.

**Relay key.** ListenBrainz tokens saved for the relay are encrypted at rest with libsodium. Generate a key with
`php scripts/generate-app-key.php` and set it as `EARLOG_APP_KEY` (with Docker, in `docker-compose.yml`). Keep it: tokens saved
with a key cannot be read with another one. Until a valid key is set, Settings › ListenBrainz relay says so.

---

## Backing up and updating

### What to back up
Everything Earlog keeps is in `storage/`:

| What | Where | If it is lost |
|---|---|---|
| The database: every listen, your library, merges, name edits, settings | `earlog.sqlite` | Gone. Back it up. |
| Covers and artist pictures you uploaded | `artwork/custom/`, `artist-images/gallery/` | Gone. Back up `artwork/custom/` and all of `artist-images/`. |
| Covers and artist pictures downloaded by the workers | `artwork/`, `artist-images/` | Downloaded again by the workers, which takes hours for a big library. |
| Caches, sessions, exports, locks | `cache/`, `sessions/`, `exports/`, `*.lock` | Nothing: they are rebuilt. |
| PHP error log | `php-errors.log` (with Docker: `docker compose logs`) | Nothing. Read it when a page answers "error 500". |

Do not copy `earlog.sqlite` while the server runs: a copy taken in the middle of a write can be damaged, and recent listens
may still be in `earlog.sqlite-wal`. Use the backup script, which is safe at any time:

```sh
php scripts/backup.php --keep=7
```

It writes a consistent copy of the database to `storage/backups/earlog-YYYY-MM-DD_HHMMSS.sqlite` (a few seconds for 400k
listens), checks it, and with `--keep=N` removes all but the N newest copies it made. Without `--keep`, `EARLOG_BACKUPS`
(environment or `config.ini`) gives N; with neither, every copy is kept. Other files in that folder are never removed. A
folder can be given instead of `storage/backups`, such as a mounted disk. The copy is made with SQLite's `VACUUM INTO`
(SQLite 3.27+), else its online backup (PHP's `sqlite3` extension), else a file copy while writes wait a moment; the
script says which. Run it from cron or the Task Scheduler, for example every night:

```cron
30 3 * * *   php /path/to/earlog/scripts/backup.php --keep=7
```

**Shared hosting whose scheduled tasks take no arguments** (OVH's, for one): add `EARLOG_BACKUPS = 7` to `config.ini` and
schedule `scripts/backup.php` itself, every day, with the server's PHP version. The copies land in `storage/backups/`, to be
downloaded by FTP now and then.

With Docker this runs by itself: a copy every day (the first one hour after the container starts), keeping the newest 7
(`EARLOG_BACKUPS`, `0` = none). Copy `./storage/backups`, `./storage/artwork/custom` and `./storage/artist-images` to
another disk or machine now and then: a backup on the same disk does not survive the disk.

An account export (Settings › Data › Export › **For another Earlog**) is a second kind of backup: one file with the whole
account and, if chosen, every cover and picture, which any Earlog server can import.

**Restoring:** stop the web server (and the workers), delete `earlog.sqlite-wal` and `earlog.sqlite-shm`, put the backup
in place of `earlog.sqlite`, then start the server again.

### Updating
1. Make a backup (`php scripts/backup.php`).
2. Replace the project files with the new version. Keep `storage/` and `import/`: they hold your data, and the new version does
   not include them.
3. Open the site. The database structure is upgraded on the first request (ids and links are kept). Going back to an older
   version afterwards is not supported: restore the backup made in step 1 together with the old files instead.

With Docker: back up, then `docker compose pull` and `docker compose up -d` (built yourself: replace the project files, then
`docker compose up -d --build`). The version you run is shown at the bottom of the sidebar and by `/health`.

**New version notice.** Once a day at most, the server asks GitHub for the latest release of the repository of `EARLOG_SOURCE_URL`
(`App\Services\UpdateCheck`; only the User-Agent `Earlog/<version>` is sent) and keeps the answer, with the release notes, in
`storage/cache/update-check.json`.
The question is asked after the page has been sent where PHP allows it (PHP-FPM, LiteSpeed); elsewhere it is asked during one page a day,
for 4 seconds at most. When the release is newer than the running version, signed-in accounts see an **earlog x.y.z is out** button
above the version. It opens the release notes in a window (`views/partials/release-modal.php`): the Markdown GitHub gave, shown
as HTML by `UpdateCheck::notesHtml()` (titles, lists, bold, code, https links; any HTML of the notes is escaped), with a link to
the release page. The notes are saved with the answer, so the window asks GitHub nothing; without them, or without JavaScript,
the button opens the release page. A source address that is not on GitHub means no question. `EARLOG_UPDATE_CHECK=0`
switches it off.

## The library model

Scrobbles name an artist, a release and a track. Earlog turns those names into shared rows:

- **Artists, releases and tracks** are shared by all accounts and created from the exact names in the scrobbles.
- **Listens** belong to one account. Each listen stores links to its artist, release and track, plus the names for fast
  history and statistics.
- **Name edits** are stored per account in `user_names` (kind, item id, name); the shared rows keep the original name. Listens
  carry the edited name for fast history and statistics, and new scrobbles pick the edit up automatically.
- **Merges** are stored per account (a "this item is that item" rule). Listens are moved to the kept item, and the rule is
  applied to future scrobbles, so merged items do not come back.
- **Combined credits** ("A & B", "A feat. B", "A x B", "A vs. B", "A / B", "A, B; C", "A with B", "A + B", "A and B") stay one
  artist row, with one credit entry per credited artist that carries the MusicBrainz MBID.

---

## Workers and jobs

Everything that talks to MusicBrainz or the Cover Art Archive is done by **workers** that share the same code and the same
rules. There are three ways to run them, and they can be combined.

### Rate limit and lock (all workers)
- MusicBrainz is queried at most about **once per second**, measured between request starts and shared across all
  workers and requests.
- Only **one worker run at a time per service** is allowed. A shared lock makes the others wait or skip: `storage/worker.lock`
  for MusicBrainz and the Cover Art Archive (all jobs except the Deezer artist pictures, plus the automatic lookups after a scrobble), and
  `storage/worker-deezer.lock` for the Deezer artist pictures. So Deezer pictures can run at the same time as a MusicBrainz job.
  The lock file also remembers when MusicBrainz was last asked and when a cool-down ends.
- The **command-line workers hand the turn over between their batches** (`batch_take_turn`: half a second without the lock, then
  they queue for it again), so a job started in Settings goes in between and the two alternate batch by batch, instead of the
  Settings job waiting for a whole run. A Settings job waits at most 20 seconds for the turn, then its log says another job has it,
  and the page asks again a few seconds later. A second command-line run is refused while one is going (`storage/worker-run.lock`).
- If MusicBrainz or the Cover Art Archive answers with a rate-limit status (429/503), the item is **not** counted as a
  failure. The worker stops, and automatic runs pause for 2 minutes.

### 1. Automatic background step (after every scrobble)
After each `submit-listens` request is answered, the server keeps working for a few seconds (about 6 s, 15 s hard
limit) without making the client wait (it uses `fastcgi_finish_request()` / `litespeed_finish_request()` when
available, otherwise it closes the connection first). In this order it handles:

1. **The track playing right now**: if its release has no cover and the scrobble has no release MBID, it searches
   MusicBrainz once for that release, remembers the answer, and queues the cover download.
2. Up to **3 pending release jobs** (cover art and release data).
3. Up to **6 artists** never looked up, newest first.
4. Up to **3 releases** without an MBID never looked up, newest first.
5. **The picture of the artist just scrobbled** (only when artist images are on): one Deezer request, when the app has no
   picture for that artist yet and has not looked it up before. For a combined credit ("A & B"), the first credited artist
   without one. It follows the Artist pictures job's rules (pause between requests, daily limit, pauses after errors) and
   waits when one of them applies or when that job is running; the next scrobble or the job catches up.
6. Up to **3 artists** whose photo was never looked for on Wikimedia Commons (only when artist images are on), after the label
   logos.

The MusicBrainz part does nothing when no work is waiting, when another worker holds the lock, or during a cool-down; the
picture part does not depend on it. Disable both with `EARLOG_AUTO_METADATA=0`. Because every scrobble triggers it, normal listening keeps new artists and releases up to date by
itself; the other two ways are for backlogs and retries. While a MusicBrainz job runs from Settings (Release MBIDs, Unmatched releases,
Artist MBIDs, Unmatched artists, Artist MBIDs from releases), it holds the lock, so each of its chunks first fetches up to 2 pending release jobs (newest
first): a release whose MBID was just found gets its details and cover within seconds, not when the job ends.

### 2. Workers in Settings (buttons)
Settings is split into tabs: Account, Theme, Scrobbling, Metadata, Merges and Data (the open tab stays in the URL, e.g.
`/settings#metadata`). The **Metadata** tab starts with the state of the automatic lookups after each scrobble (on, or off
because of `EARLOG_AUTO_METADATA=0`) and when they last ran. Below it, two sections hold the jobs, one tab per job, in the
order they build on each other:

- **Releases**: Lookup (Release MBIDs), Unmatched, Covers, To review.
- **Artists**: Lookup (Artist MBIDs), Unmatched, From releases, Pictures, To review. Pictures also holds the artist image
  settings (on/off, pause, daily limit).

Every tab shows what it is waiting for: the number to run (grey), to review (amber), not found or failed (red), or ✓ when
nothing is waiting. A section's header adds up its tabs, and a pulsing dot marks the tab of a running job. The counts follow
the jobs as they run. A job's address opens its tab, e.g. `/settings#metadata-artists-review`. A job's status line, progress
bar and log open below it while it runs, and **Hide log** closes them afterwards.

**Run all waiting** runs the jobs of a section one after the other with their **Run** button: Releases runs Lookup,
Unmatched, Covers and Label logos; Artists runs Lookup, Unmatched, From releases, and Pictures and Commons (when artist images are on). Each job's tab
opens while it runs. What could not be found or failed is not tried again (that stays with each job's retry button). The
chain stops at the first job that does not finish (stopped, an error, or running in another tab), and the line next to the
button says which. **Stop** ends the job running after its current request, and the jobs after it do not run.

The tabs run the same workers from the browser. Each request does a small, bounded chunk of work and returns a
cursor; a script on the page calls the endpoint again until the queue is empty. This keeps every request well inside host
execution-time limits.

- The page keeps at least 1.5 s between the start of two requests, backs off automatically (3 s, doubling up to 60 s,
  honouring `Retry-After`) when the host answers 429 or 503, and retries without giving up.
- When MusicBrainz sheds load, it answers 503 to a share of the requests at random: the server asks again up to 5 times, at the
  usual pace of one request a second, before the page backs off.
- When a request runs out of time, the items it did not reach are left for the next one. If MusicBrainz is so slow that even
  the first item does not fit in a request, that item is marked failed ("MusicBrainz answered too slowly") and the job moves
  on; the job's retry button looks it up again later.
- The log shows every processed item, appended once per response, and keeps at most 3,000 lines. When over the limit the
  oldest routine lines are dropped first and error lines are kept longest; a note at the top says lines were dropped.
- Any other failure (server error, network error, expired session) stops the run visibly. **Resume** continues from where
  it stopped; **Stop** ends it after the current request. Leaving the page during a run asks for confirmation.
- Runs keep going in a background tab: the waits between requests run on a timer inside a Web Worker (browsers slow the
  page's own timers to about one a minute in a background tab), and a running job holds a Web Lock, which browsers take into
  account before freezing a tab. The same job cannot run in two tabs at once. Each job's position is saved in the tab after
  every request: if the browser unloads the tab to save memory (Chrome's Memory Saver, Edge's sleeping tabs), the job
  resumes by itself when you come back to the tab; after a reload, **Resume** continues from the saved position. For
  unattended runs, use the command-line workers (`scripts/*-worker.php`) instead.
- Each job shows live counters and lists recent errors; the items waiting for a decision are in the section's **To review** tab.

| Job | What **Run** does | The retry button |
|---|---|---|
| **Release MBIDs** | Looks up releases without an MBID never looked up. | None: a release it cannot find goes to **Unmatched releases**. |
| **Unmatched releases** | Searches again, more loosely, for the releases Release MBIDs could not find (see below). | **Check again the ones not found**. |
| **Covers and release data** | Processes all *pending* release jobs (see below): each release's details, cover and labels, and its release group's original date and types (`release_groups`), from one MusicBrainz answer. A release MBID MusicBrainz answers 404 for is not a failure: it is kept in `dead_release_mbids` and taken off its releases (not those whose MBID the user deleted), which go back to the title lookup (*Release MBIDs*); scrobbles, imports, Refresh and the release page read a scrobble without it (`Library::dropReleaseMbid()`, `deadReleaseMbid()`). | **Retry failed** puts failed jobs back in the queue. |
| **Label logos** | Looks for the logo of each label with a MusicBrainz id on Wikidata (one MusicBrainz request, then Wikidata and Wikimedia Commons) and keeps it (`labels.logo_*`). A logo picked by hand is left alone. The background step after a scrobble also looks up a few, last. | **Retry failed** tries again the ones that failed 5 times. |
| **Artist MBIDs** | Looks up artists never looked up. | None: an artist it cannot find goes to **Unmatched artists**. |
| **Unmatched artists** | Searches again, more loosely, for the artists Artist MBIDs could not find (see below). | **Check again the ones not found**. |
| **Artist MBIDs from releases** | Checks artists without an MBID against the credits of their releases. | **Check again the ones not found**. |
| **Artist pictures** | Looks up pictures on Deezer (only when artist images are on). | **Retry errors**. |
| **Commons pictures** | Looks for a photo of each artist with a MusicBrainz id on Wikimedia Commons (only when artist images are on): one MusicBrainz request, then the image of its Wikidata item (P18) and its author and licence from Commons. The photo joins the artist's gallery with its credit (`artist_pictures.credit`); each artist is looked at once per MBID (`artist_commons`), and a new MBID is looked at again. A picture far from square (wider than 2.2 : 1, a logo or banner) or under 200 px is not used. The background step after a scrobble also looks up a few, last. | **Retry failed** tries again the ones that failed 5 times. |

**Artists nobody sees are skipped.** The artist jobs (Artist MBIDs, Unmatched artists, Artist MBIDs from releases, Artist pictures, Commons pictures) and their
review and error lists leave out artists whose every listen is credited to other artists (by your track or release edits), and
artists with no listens that no edit credits.

**Artist lookups: exact search first, approximate search second.** An artist lookup searches MusicBrainz for the exact name.
Only when that finds nothing at all, one more search is made, approximate: each word of 4 letters or more tolerates small
differences. A result of the approximate search is taken only when its name is exactly the right one; otherwise the results are
listed for you to pick from ("Needs review … (approximate search)"), so a wrong artist is never stored by itself. An artist
still not found, or that fails on an error (MusicBrainz too slow or unreachable), waits in the **Unmatched artists** job.

**Unmatched artists.** This job searches again, in one request, for every form of the name: as written, with case, accents,
punctuation and a leading "The" ignored, without spaces ("Danger Doom" for "DANGERDOOM"), each as a name and as an alias, the
sort name, and every word approximate (70 % alike). Exactly one artist whose name or alias is the same once those differences
are ignored is taken. Otherwise a second request searches the artist's most played tracks and releases, by an artist named
roughly like this one, and looks at who MusicBrainz credits them to. That artist is taken when it is the only one with a close
name (80 % alike) and 2 of the titles, a rough name (60 %) and 3 titles, or the same name and 1 title. Otherwise the same
names, the artists credited with a title and the close names are listed for review ("Needs review … (looser search)"). For a
combined credit ("A & B"), each credited artist still unknown is searched that way. When the artist found already belongs to
another artist of your library, the two are the same artist: the note says so ("Same MusicBrainz artist as …: merge the two
artists") and the MBID is not stored twice. An artist still not found keeps the note "No MusicBrainz match found, also with a
looser search" and is not tried again until **Check again the ones not found**. The job's row lists those notes.

**Release lookups: one search, judged in order.** A release lookup sends MusicBrainz a single search that holds every form of
the title (as scrobbled; approximate, where each word of 4 letters or more tolerates small differences; the loose forms below; a
cut-off title as the start of a title) and every way to name the artist (its MBIDs; its name; for a combined credit, every
credited artist). Up to 100 results come back, and Earlog judges them in this order, the most precise rule first:
1. **Exact title.** The results whose title contains the scrobbled title, with the right artists: exactly one with the same
   title is taken; several are listed for you to pick from, unless they are editions of one album (see below).
2. **Loose rules.** Exactly one result matching the loose rules below is taken.
3. **Cleaned title.** The title cleaned of what scrobblers add in brackets or after a dash ("(CD 1)", "[Deluxe Edition]",
   "(Remastered 2011)", "- EP"…): exactly one result with that title and the right artists is taken; otherwise the results that
   credit at least one of the right artists are listed for review ("Needs review … (approximate search)"). Results the loose
   rules call close come next, for review too.

The loose rules compare titles more loosely than a search can:
- case, accents and punctuation are ignored, and "&" reads as "and";
- the format words scrobblers add anywhere in a title are dropped: 7", 4x7", 5 inch, LP, E.P., CD-R, flexi, cassette, tape,
  split, a final "demo";
- "s/t", "ST" or "Self Titled" stands for the artist's name, and "Artist - Title" for "Title";
- the two sides of a split match in either order ("A & B" and "B / A");
- a title of 20 letters or more that ends in the middle of a word matches a MusicBrainz title that starts with it (titles cut
  off by the scrobbler: "…Wasteland Blu" for "…Wasteland Blues").

Titles 80 % alike are listed for review when none matches.

**Several editions of one album.** When several results have the right title and artists (by the exact rule or the loose
rules) and they all belong to the same MusicBrainz release group, one album, Earlog takes one instead of asking: an
official edition first, then the one whose number of tracks is closest to the number of different tracks scrobbled from the
release, then the earliest. The job's log says which edition was taken and why. Results from more than one album are listed
for review. A title that only says "Split" lists the artist's splits for review.

When the search finds nothing at all, a second one uses the title alone (without bracketed parts, first side of an "A / B"
single, two words at least): it finds compilations scrobbled under the artist of a track. Its results are always for review,
and only those with the same title that are credited to Various Artists, credit one of the release's artists, or have a title of
5 words or more are kept. When that finds nothing either and the artist has an MBID, Release MBIDs fetches every release of that
artist on MusicBrainz (up to 400), then the releases where the artist only appears on some tracks (splits, compilations, up to
200), and compares their titles with the loose rules. A large discography takes several requests: when the request is short of
time, this step is left to the **Unmatched releases** job.

**Unmatched releases.** A release that Release MBIDs cannot find, or that fails on an error (MusicBrainz too slow or
unreachable), waits in the **Unmatched releases** job. A release that failed on an error gets the release lookup again first.
Then, if Release MBIDs has not done it, the job compares the releases of the artist on MusicBrainz as above; a release whose
artist has no MBID gets one approximate search instead, with the title without its format words and the artist's name, and only
results credited to that artist are compared. A release still not found keeps the note "No MusicBrainz match found, also among
the releases of the artist" and is not tried again until **Check again the ones not found**.

**When to use them:** after importing history, after connecting a scrobbler that has been running for a while, when
counters show a backlog, or to retry failures once the cause is fixed. For everyday listening the automatic step is enough.

### 3. Command-line scripts (cron / Task Scheduler)
The scripts in `scripts/` are meant for the command line and live outside the web root. The three lookup scripts use the same code, lock and pacing as the other two ways.

| Script | What it does | When to run it |
|---|---|---|
| `relay-worker.php` | Sends queued listens to ListenBrainz (up to 30 per run). | **Every minute**, if you use the relay. It is the only way relay jobs are processed. |
| `metadata-worker.php` | Processes pending release jobs until none are left. Option `--retry-failed`. | After large imports; optionally every 10–15 minutes. |
| `artist-metadata-worker.php` | Looks up artists never looked up until none are left. Option `--retry-errors`. | After large imports; optionally every 10–15 minutes. |
| `artist-mbid-from-releases.php` | Fills missing artist MBIDs from the MusicBrainz artist credits of releases that already have an MBID (exact name match only). Option `--retry`. | After the artist worker, once. Also a job panel in Settings. |
| `release-metadata-worker.php` | Looks up releases without an MBID until none are left. Option `--retry-errors`. | After large imports; optionally every 10–15 minutes. |
| `metadata-backfill.php` | Queues a release job for every release MBID found in the scrobble data of all listens. | Once, to fetch covers for old listens; then run `metadata-worker.php`. |
| `export-history.php` | `php scripts/export-history.php <username> [output.zip] [--earlog [--no-pictures]]` writes the account's history to a ListenBrainz export, exactly like **Export for another platform**; with `--earlog`, the whole account, like **Export for another Earlog** (`--no-pictures` leaves out the downloaded covers and artist pictures). See [Exporting your history](#exporting-your-history). With `output.zip`, copies the file there; without it, the file stays in `storage/exports/`, where Settings offers it for download for 24 hours. | Any time; a few seconds per 100k listens. |
| `import-history.php` | `php scripts/import-history.php <username> --source=listenbrainz\|lastfm\|spotify\|maloja\|koito\|rockbox\|earlog [file \| folder ...] [--dry-run] [--window=60] [--no-dedupe]` streams the exports of one source into an account, exactly like the **Import** button (see [Importing your history](#importing-your-history)). Without a file, reads the files of that source in the `import` folder. `--dry-run` prints the counts and writes nothing; `--window` sets the seconds within which the same track title counts as already there. | For big histories (400k+ listens: a few minutes, no web time-out). Nothing to backfill afterwards; then run the three lookup workers. |
| `backup.php` | `php scripts/backup.php [folder] [--keep=N]` writes a consistent, checked copy of the database to `storage/backups/` (or the folder given), safe while the server runs; `--keep=N` keeps the N newest copies it made. See [Backing up and updating](#backing-up-and-updating). | Every night, and before every update. |
| `translations.php` | `php scripts/translations.php` shows how far each language is; `php scripts/translations.php <code>` what one lacks; `new <code> <name> <locale>` writes a new language's file, `update <code>` adds the texts the code gained since. See [Translating Earlog](#translating-earlog). | When starting or updating a translation. |
| `reset-password.php` | `php scripts/reset-password.php <username or email>` sets a new random password for an account whose password is lost and prints it (with Docker: `docker compose exec -u www-data earlog php scripts/reset-password.php <username>`). The account's failed sign-ins are cleared; its API token does not change. Sign in with it, then choose your own in Settings › Account. | When a password is forgotten. |
| `generate-app-key.php` | Prints a new random encryption key for the relay (needs `sodium`). | Once, before enabling the relay. |

The three lookup scripts exit with code **2** when MusicBrainz is rate limiting; run them again later.

Scheduling examples (replace the paths):

```cron
* * * * *      php /path/to/earlog/scripts/relay-worker.php
*/15 * * * *   php /path/to/earlog/scripts/metadata-worker.php
*/15 * * * *   php /path/to/earlog/scripts/artist-metadata-worker.php
*/15 * * * *   php /path/to/earlog/scripts/release-metadata-worker.php
```

```bat
schtasks /create /sc minute /mo 1 /tn "Earlog relay" /tr "C:\php\php.exe C:\earlog\scripts\relay-worker.php"
```

### Jobs and what they mean

**Release jobs** (`metadata_jobs`) fetch the MusicBrainz data and cover of one release MBID.
- Created when a scrobble or an import carries a release MBID, and when a release MBID is stored for a release.
- `pending` → `done`. A failed attempt is retried after **15 minutes**; after **5 attempts** the job is `failed`. A MusicBrainz request
  may take 25 seconds, 20 of them to connect: when loaded, MusicBrainz can take over 10 seconds for the TLS handshake alone.
- An invalid MBID or a MusicBrainz 404/400 makes the job `failed` immediately (retrying cannot help).
- No cover in the Cover Art Archive (404) is not an error: the job is `done` without artwork. Other cover errors count as a failed attempt.
- The result is stored in `release_cache`. The cover is downloaded large (`front-1200`) and kept in
  `storage/artwork/full/<release-mbid>.<jpg|png|webp>`; a 250 px JPEG made from it, `storage/artwork/<release-mbid>.jpg`, is
  the one lists and grids show (without PHP's gd, the large file is used everywhere).
- On the release page, a click on the cover opens it larger (`GET /artwork/<release-mbid>/full`). A cover downloaded before
  covers were kept large has only its small file: the first time it is opened that way, the server fetches its 1200 px
  version (else 500 px; the release's, else the release group's) and keeps it. When there is none, the small one is shown and
  the Archive is not asked again for a day. A new or removed cover drops its large copy. Covers picked in the Artwork window
  (Cover Art Archive, iTunes up to 1500 px, Deezer 1000 px) or uploaded are kept at full size too.
- On the artist page, the picture opens the same way. The pictures job downloads Deezer's largest picture (1000 px) and makes
  the 250 px one from it. A picture found before that is 500 px: the first time one is opened larger, its 1000 px version
  replaces the large file (`GET /artist-image/<key>/full`; the small one stays; done once, retried a day later after a
  failure). Pictures added by hand are kept as they are.

**Relay jobs** (`relay_jobs`) forward one listen to ListenBrainz.
- Created for every listen submitted through the API by an account that has the relay enabled.
- `pending` → `sent`. A failed attempt is retried with growing delays (30 s doubling, at most 1 hour); after **8 attempts** the job is `failed`.
- If the relay was disabled or the token removed in the meantime, the job is `skipped`.
- The listen is sent with the metadata exactly as it was scrobbled.

**Artist lookups** (state on the `artists` row)
- No MBID yet and never tried → waits for a worker.
- Tried → the row is marked and not searched again by Artist MBIDs; a note explains the outcome (*No MusicBrainz match
  found*, *Needs review…*). The ones not found go to **Unmatched artists**.
- Rules:
  1. The name is searched on MusicBrainz. Exactly **one** result with the same name or alias is accepted. If no result has
     the same name, a single result scoring 100 is accepted when the runner-up scores 80 or less.
  2. Otherwise, if the name is a combined credit, every credited artist is searched on its own (artists already known are kept).
     A name can contain the separator itself: when the search for one piece finds an artist named like that piece joined to the
     next one ("The Last Electro‐Acoustic Space Jazz" finds "The Last Electro‐Acoustic Space Jazz & Percussion Ensemble"), the
     two pieces become one credited artist with that MBID.
  3. Otherwise the best 5 results are saved as **candidates** and the artist is marked *Needs review*.
- When a scrobble lists one artist MBID per credited artist, the credits are filled in directly with no request.

**Release lookups** (state on the `releases` row)
- A release without an MBID and never tried waits for a worker.
- Rules, most precise first:
  1. The release MBID its own scrobbles carried (no request).
  2. A MusicBrainz search by the **artists' MBIDs** when they are known.
  3. A search by the artist as written, and for combined credits by every artist separately.
- A match is accepted automatically only when **exactly one** release has the same title and the same artists (order and
  the joining word are ignored: "A & B" equals "B and A"). Reissues and editions often share a title, so several matches
  go to the **pick list** instead: up to 5 releases with date, country, format, track count and status.
- Accepting a match stores the MBID and answers at once; the release's details and cover are fetched right after, in the background,
  as soon as no other MusicBrainz job request is running. A line under the release's MBID shows how it stands (fetching, also while a failed
  attempt waits for its retry; the error only once it is given up after 5 attempts), and the page reloads by itself once the cover and details are in. **Refresh** on a release waits for a running job's current request
  (about 12 seconds at most) instead of calling MusicBrainz alongside it.

**Where to review.** Items waiting for a decision are listed in the **To review** tab of the Releases or Artists section in Settings › Metadata and show a *MusicBrainz matches* panel
on their artist or release page, with **Use this** and **None of these**. A combined credit shows one entry per credited
artist, each with its own suggestions and a field to enter an MBID or MusicBrainz link by hand.

**Same title, several artists.** A compilation scrobbled under the artist of each track becomes one release per artist, all with
the same title ("Wounds of Love: Khmer Oldies, Pt. I" by ten singers). Under the matches of such a release, a box (ticked by
default) reads *Also use it for the N other releases titled …*: **Use this** then gives the chosen MBID to every played release of
your library with that title (case, spaces and punctuation ignored: "Vol.1" and "Vol. 1" are the same title, "Pt. I" and
"Pt. II" are not; accents count) and no MBID, and clears their suggestions. Each stays its own release, with
its own artist, unless the second box is ticked: when a match is credited to Various Artists, *…and merge them into this
release, marked as Various Artists* (ticked by default) also merges them into the release of the page, as the merge window does
(all or nothing; each merge can be undone from the release's page) and marks it as Various Artists, so every track keeps its own
artist. A title too common to say which release it is never offers the box: "Self Titled", "s/t", "Untitled", "Album",
"Demo", "EP", "LP", "Single", "Split", "Live", "Greatest Hits", "Best Of" and the like (also followed by a number, as in
"Demo 2005"), and a title that is the artist's own name.

The same two boxes are in **Edit MBID**, for an MBID entered by hand. There, an MBID says nothing about its credit, so before
merging Earlog checks that the release is credited to Various Artists: from its cached details, else with one MusicBrainz
request. When it is not, the MBID is still given to the other releases, nothing is merged, and the message says why.

The Settings lists are ordered for the reviewer: your most played first, skipped items last. Each entry shows its plays and how
many matches it has. **Start reviewing** opens the first one with a bar on top of the page (*Reviewing releases · 3 of 83*,
**Skip**, **Stop reviewing**). **Use this**, **None of these**, an MBID set by hand and **Skip** all open the next item, until
none is left. Skip sends an item to the end of the queue (`review_skips`), and items merged into another are left out.

Under each match, markers compare it with your library: ✓ agrees, ≈ is close, ✗ differs. Release matches are checked on:
- the title (≈ when only a bracketed part such as "(Deluxe)" differs);
- the artist (or Various Artists for a compilation);
- the track count against the tracks you played (≈ when the match has more);
- the cover: each release match shows its front cover from the Cover Art Archive (loaded by your browser, as in the artwork
  window) with ✓ *cover art*; without one, its release group's cover with ≈ *cover from another edition*; else ✗ *no cover art*.
  The cover links to the match's cover art page on MusicBrainz. Matches found before release groups were kept show only their
  own cover until they are searched again.

Artist matches show a name marker only when the names differ between matches; between namesakes, the disambiguation, type
and country decide.

---

## HTTP API

Authentication: `Authorization: Token YOUR_API_TOKEN`. The reading requests (`/1/user/…`, `/1/stats/…`, in `app/api.php`) need no
token when the profile is public; a private one answers only its owner's token (without one, the same `404` as an unknown name).

| Method and path | Purpose |
|---|---|
| `GET /health` | Status, application name and version. |
| `GET /1/validate-token` | Checks a token. |
| `POST /1/submit-listens` | Submits `single`, `import` or `playing_now` listens (`single` and `playing_now` take exactly one). |
| `GET /1/user/{username}/info` | The profile, the Overview's card numbers (listens, artists, releases, tracks, labels, first and last listen) and Weird stats' cards (first listen, days since it, days with listens, Eddington number, busiest year, month and day; each of the last three `null` when the period lies within one year, month or day, from its first day to its last one or today) over a period, as for the stats. |
| `GET /1/user/{username}/listen-count` | Number of listens. |
| `GET /1/user/{username}/listens` | Listens, newest first (`count` up to 1000, `min_ts`, `max_ts`; `raw=1` for the scrobbled names; `artist_id`, `release_id`, `track_id` or `label_id` for one item's, as its page's Listens tab). Artists credited together ("A & B") are given one by one in `artists`, with their MBIDs and `join_phrase`, and the combination in `artist_credit` (else `null`). |
| `GET /1/user/{username}/playing-now` | The track playing now. |
| `GET /1/stats/user/{username}/{list}` | Most played `artists`, `releases`, `recordings` (or `tracks`) or `labels` of a period (`range`: calendar periods, a year, month or day, or rolling `last_7_days` … `last_365_days`; or `from`/`to`, or `min_ts`/`max_ts`; `count` up to 1000, `offset`). |

A listen needs `artist_name`, `track_name` and, except for `playing_now`, a `listened_at` timestamp.

The reading requests answer with `Access-Control-Allow-Origin: *`, so websites can call them from the browser. Listens come with
the names the pages show (after merges and edits), every artist of the track, the release and track, their pages, MBIDs and
cover, as full addresses. The lists are My Library's (`library_rows()`, `Labels::library()`), in the profile owner's language
whatever the caller's. The first page of a usual period (all time, today, this or last week, month and year) is My Library's saved
page; other pages and periods are worked out each time and not saved (the artists' credited plays included), so a program going
through many of them cannot push the pages' saved results out of the cache. `info` over all time gives the Overview's saved
numbers; over a period, they are counted each time. Its Weird stats cards come from `WeirdStats::days()` (the page uses it too), on the listens per local day: saved for the whole history until the data changes, worked out for a period. Full reference: `docs/api.html` and the `docs/api-*.html` pages.

## Importing your history
Put export files in the **`import`** folder at the project root, then open the **Data** tab of Settings: it
lists the files found there with their format. An import comes from one source at a time: choose **ListenBrainz**, **Last.fm**, **Spotify**, **Maloja**, **Koito**, **Rockbox** or **Earlog** (each choice
shows how many of its files are in the folder and when it was last imported, with the number of listens added), and only the files and
listens of that source are read. **Check** counts the new listens without writing anything; **Import** imports them. A spinner and a timer
show the work in progress.

An import has priority over the background jobs (`App\Services\ImportGate`, the lock file `storage/import.lock`): while it runs,
the lookup scripts stop at their next batch, the automatic step after a scrobble is skipped, and the job buttons of Settings wait
and go on afterwards. Each chunk of 2,000 listens takes the write lock first (`BEGIN IMMEDIATE`) and waits up to 5 minutes for a
write in progress, such as a scrobble, instead of failing with "database is locked".

Formats, recognised per file:
- **ListenBrainz**: the export `.zip` of *Settings › Export* on listenbrainz.org, as downloaded (its `listens/` files are read from it directly;
  feedback and pinned recordings are not imported), one of its `.jsonl` files, or a JSON array of listens.
- **Last.fm**: Last.fm has no export of its own. On [lastfmstats.com](https://lastfmstats.com), enter your Last.fm username, then download
  the `.json` file. Pages of the Last.fm API (`recenttracks`) are read too.
- **Spotify**: the `.zip` of *Account › Privacy › Download your data*, as downloaded, or its history JSON files. The *Extended streaming history*
  (`Streaming_History_Audio_*.json`) covers the whole life of the account, with albums; *Account data* (`StreamingHistory_music_*.json`) only
  the last year, to the minute and without albums. Spotify logs every stream with the time it ended: each stream becomes a listen, however short,
  dated when it started (end time minus time played), and one Spotify marks as skipped keeps that mark in its metadata; only a stream
  that played nothing (0 ms) is left out. Playlists and the
  library are not imported. Podcast episodes (audio and video) and audiobook chapters are imported like songs, named as scrobblers name them: the show (or
  the book) as artist and release, the episode (or the chapter) as track. Podcasts in Last.fm and ListenBrainz exports are ordinary
  listens and are imported as they are. The Spotify track link is kept in the listen's metadata.
- **Maloja**: the `maloja_export_….json` file that `maloja export` writes. Maloja keeps the artists of a track as a list (it takes "feat."
  artists out of the title): they are credited together as one artist, "A, B & C", the way Earlog writes several artists, and the
  list is kept in the listen's metadata. The export has no MusicBrainz IDs: the lookups find them afterwards.
- **Koito**: its `koito_export.json` (Koito's export, `/apis/web/v1/export`). Each name is the one Koito marks as primary. The artists of a
  track are credited together, "A, B & C", the primary ones first; the MBIDs Koito has (recording, release and, when every artist of the
  track has one, the artists') are used like those a scrobbler sends, so credits are linked to their artists and covers are queued right away.
- **Rockbox** (and other portable players): the `.scrobbler.log` file the player writes at the root of its disk (Audioscrobbler portable
  format: artist, album, title, track number, length, `L` listened or `S` skipped, start time, recording MBID). Skipped plays are
  imported like the others, marked as skipped in their metadata. A log whose header says `#TZ/UTC` is read as it is; with `#TZ/UNKNOWN` (the usual case) the times are the player's clock,
  read as local time in the server's time zone, so set the player's clock to your local time.
- **Earlog**: the file of *Export for another Earlog* of another Earlog server (one at a time). It brings the whole account,
  not only the listens: see [For another Earlog](#for-another-earlog).

Each listen is linked to its artist, release and track exactly like a live scrobble: merge rules and name edits apply, the MBIDs the player sent
are stored and release MBIDs are queued for cover download. ListenBrainz's automatic matching (`mbid_mapping`) stays in the listen's
metadata but is not applied to artists or releases. A listen is skipped when your history, as it was before its file, already has a listen within 10 seconds of it
(whatever its title: the same play renamed on one service), or the same track title (case, punctuation and "(feat. …)" ignored) within a
minute of it, so a scrobbler that sent the same plays to Earlog and ListenBrainz does not double them, and a file can be imported again
safely; two overlapping exports imported together add their common listens once. A listen you deleted is never brought back: Earlog keeps the time and title of every deleted listen, and an import skips a listen that matches one by the same rule (**Check** and **Import** count them as listens you deleted). The listens of one file are not compared with each
other: an export is imported as it is, short tracks played back to back and the doubles the service itself has included. For large histories, `scripts/import-history.php` does the
same from the command line.

## Exporting your history
The **Data** tab of Settings has two exports. Each file is written on the server, then offered for download with its date, number of
listens and size; it is kept for 24 hours, and exporting again replaces it. `scripts/export-history.php` does the same from the command line.

### For another platform
**Export for another platform** writes all the listens of your account to a ListenBrainz export: a `.zip` with one
`listens/YEAR/MONTH.jsonl` file per month (months in UTC) and a `user.json`, in the format of *Settings › Export* on listenbrainz.org, so
ListenBrainz and other services and tools can read it.

Each listen has the names you see in Earlog: the artist as the pages credit it (the track's artists, else the release's, else the listen's),
the release and track names after your name edits and merges, and the MBIDs Earlog has for them (`artist_mbids` when every artist of the
credit has one, a combination such as "A & B" giving its members' MBIDs in order when every member was matched, `release_mbid`, and the scrobbled `recording_mbid` when the track title is unchanged). When a name differs from the one that was
scrobbled, the scrobbled one is kept in `additional_info` as `original_artist_name`, `original_release_name` or `original_track_name`. The rest of
the metadata the scrobbler sent (player, duration, track number…) is kept as it is; ListenBrainz's automatic matching (`mbid_mapping`) is not
exported. Listens only: merges, settings and pictures are not in this file.

### For another Earlog
**Export for another Earlog** writes the whole account, to move it to another Earlog server or to keep a copy, and the **Earlog**
import reads it back. The `.zip` holds:
- every listen as stored: time, names shown, the scrobble as received, and its artist, release and track;
- the artists, releases and tracks of your library, with their MusicBrainz IDs and lookup state, the credits of combined artists, the lookup
  candidates of the review queues, and your custom covers;
- your account's own data: merge rules with their undo records, name edits, artist lists and Various Artists marks set by hand, the artists
  and releases chosen among namesakes, skipped review items, deleted listens, past imports, profile visibility and theme;
- the artist galleries (every picture added by hand to your artists or found on Wikimedia Commons, with its credit, which ones you added, and your picks; imported again, a
  picture the server already has is recognised by its content and not added twice), and, with **Include downloaded covers and artist pictures** (on by default), the covers and the data cached
  for your releases and the Deezer pictures of your artists, so the other server has nothing to download again.

Not in the file: the password, the scrobbler token and the ListenBrainz token (they stay on the server), and the settings of the server itself.

The import matches each artist, release and track of the file with a row of the receiving server, else creates it: an artist by its MBID, else
by its name (rows of the same name stay apart); a release the same way within its artist; a track by name, artist and release. A created row
gets everything the file has for it; a row that was already there is shared with the other accounts and stays as it is, except for an MBID it
does not have yet and a custom cover it lacks. Then the account's rows are added, pointing to those rows. Into an account that already has
listens, the listens already there (the rule of the other imports) and the ones deleted there are skipped, and what the account already has (its
own merges, names…) wins over the file. The whole import is one transaction: if it stops, nothing is written. Pictures are copied once it is
committed, never over a file the server has. Importing the same file again adds nothing.

### Moving to another Earlog
1. On this server: **Export for another Earlog**, then **Download**. Keep the `.zip` as it is.
2. On the other server: create your account and put the `.zip` in its `import` folder.
3. There, in Settings › Data › Import: choose **Earlog**, **Check**, then **Import** (or
   `php scripts/import-history.php <username> --source=earlog` for a very big history).
4. Connect your scrobblers to the new server, with the token of its Settings; if you forward your listens to ListenBrainz, enter your
   ListenBrainz token there again.

## Deleting your data
**Delete all scrobbles**, in the *Danger zone* of the **Data** tab of Settings, asks you to type `DELETE` first (checked on the server too). It removes all listens, relay jobs, now-playing state, merge rules, name edits and the record of deleted listens of **your account**, so a later import can bring everything back. Deleting single listens (history, day pages) keeps their time and title, so that an import does not add them again.
Artists, releases, tracks, covers and metadata caches are shared with other accounts and stay.

---

## Translating Earlog

**A language is one file**, `app/lang/<code>.php` (`fr.php`): an array of English text => translated text. As soon as the file is
there, the language is in **Settings › Account › Language** and the browsers that ask for it get it. A text set to `null`, or not in
the file, shows in English, so a language can go online half done.

- **Start a language:** `php scripts/translations.php new de Deutsch de-DE` writes `app/lang/de.php` with every text of the pages
  set to `null`, grouped by the file they come from, and notes at its top for the translator. Translating is replacing each `null`.
- **See where each language is:** `php scripts/translations.php` (texts translated, missing, problems); `php scripts/translations.php
  de` lists what German lacks, its problems and the texts the code no longer has.
- **When the code gains texts:** `php scripts/translations.php update de` adds them to `de.php`, set to `null`.
- **Check a file:** `php tests/run.php I18n`. It fails on a `{placeholder}` the English does not have (it would show as it is) or one
  left out (only a singular may leave out `{n}`), a bad `@language` entry, and texts the code no longer has. French must have every
  text.

What a language file holds:

- `'@language' => ['name' => 'Deutsch', 'locale' => 'de-DE', 'plural' => 'one', 'decimal' => ',', 'thousands' => '.', 'day1' => '1']`:
  its own name for the menu, its locale for the scripts (dates and numbers they write), its plural rule (`one`: only 1 takes the
  singular, as in English and German; `zero-one`: 0 and 1 do, as in French), its decimal mark and thousands separator, and how the
  first day of a month is written (French `1er`).
- `'@names'`: the 12 short and full month names and the 7 short and full day names (Monday first).
- `'@date:<format>'`: the language's order for a date format of the code (PHP `date()` letters): `'@date:M j, Y' => 'j M Y'`.
- The texts. `'{n} listen'` / `'{n} listens'` are the singular and the plural of one count. A text whose English says "your" can
  give three wordings: `['own' => …, 'other' => … {name} …, 'solo' => …]`, for your own pages, someone else's profile and a server with a
  single profile. `'Cancel|undo merge'`: the part after "|" says where the text is used, to translate it there apart from the same
  English elsewhere.

Plurals have two forms (singular, plural): enough for English, French, German, Spanish, Italian, Dutch, Portuguese and the like;
languages with more forms (Polish, Russian, Czech…) would need a third one in `I18n::plural()`.

In the code, the English text is the key: `t('Overview')`, `tn($n, '{n} listen', '{n} listens')`, `th()` (a sentence with markup
in it: `th('Run {cmd}', ['cmd' => '<code>…</code>'])`), `thn()` (the same with a plural), `your_t()` (the three wordings), `num()`,
`ldate()` (helpers.php, over `App\I18n`). Scripts write with `earlogT()` / `earlogTn()` and `earlogNum()`, which the layout defines in
the page head with `window.earlogText` (the translations of the texts listed in `app/lang/scripts.php`, the same list for every
language) and `window.earlogLang` (locale and plural rule). Words the stylesheet writes ("Last played", the colon after "Edit")
come from `--t-*` variables the layout sets. A sentence that changes with the kind (artist, release, track) is written out once per
kind, so a language can make its words agree; a text picked through a variable is written `t_key('…')` where it is listed.
`App\I18nKeys` finds every text in the code (`t()` and the others in `app/`, `views/` and `public/index.php`, `earlogT()` in the
scripts) for the test and `scripts/translations.php`.
## Project layout

```
earlog/
├── public/              web root: index.php (router and API), assets/, robots.txt
├── app/
│   ├── bootstrap.php    session, autoloading, database
│   ├── Config.php       environment settings (EARLOG_*), version and database path
│   ├── SessionFiles.php sign-in sessions, written as files in storage/sessions/
│   ├── helpers.php      escaping, CSRF, sessions, page rendering, profile URLs (purl, can_edit), translation (t, tn)
│   ├── I18n.php         the language of a request, translated texts, plurals, numbers and dates
│   ├── I18nKeys.php     every text of the code, for the translation test and scripts/translations.php
│   ├── lang/            translations, one file per language (fr.php), and scripts.php (the texts the scripts write)
│   ├── workers.php      MusicBrainz / artwork workers shared by web and scripts
│   ├── api.php          the reading API: profile numbers, listens, playing now, the most played of a period (/1/user/…, /1/stats/…)
│   ├── Database/        SQLite connection and migrations
│   └── Services/        AccountExport, AccountImport, ArtistCredits, Artwork, HistoryExport, HistoryImport, Library, LoginThrottle, Merger, MergeUndo, Search, SecretBox, Timeline, UserNames
├── views/               page templates and partials (merge, artwork and edit-name modals)
├── scripts/             command-line workers and maintenance scripts
├── tests/               automated tests (php tests/run.php) and their example export files
├── storage/             database, artwork/, artwork/custom/, exports/, worker*.lock (writable)
├── import/             export files for the importer (ListenBrainz, Last.fm, Spotify, Maloja, Koito, Rockbox, Earlog)
├── docs/                user guide (static HTML, open docs/index.html; screenshots in docs/assets/img/, fonts in docs/assets/fonts/)
├── docker/              Apache and PHP settings, entrypoint and background-job scheduler of the Docker image
├── Dockerfile, docker-compose.yml
├── config.example.ini   settings for hosts without environment variables (copy to config.ini)
└── LICENSE              GNU AGPL v3.0
```

### Main tables
`users` (with `public`, `theme` and `language`), `username_history`, `login_failures`, `listens`, `playing_now`, `artists`, `releases`, `tracks`, `merge_rules`, `merge_log`, `listen_moves`, `listen_move_items`, `history_imports`, `deleted_listens`, `artist_credits`, `user_names`, `user_various_releases`, `release_cache`,
`release_artwork`, `metadata_jobs`, `relay_settings`, `relay_jobs`, and the candidate and lookup caches
(`artist_candidates`, `artist_credit_candidates`, `release_candidates`, `release_lookup_cache`).
The schema is created and upgraded automatically.

## Tests

```sh
php tests/run.php            # every test
php tests/run.php Spotify    # only the tests whose file or name contains "Spotify"
```

No dependencies: the runner is a single file. The tests never open your data: they run in a temporary storage folder
(`EARLOG_STORAGE`), each with a new empty database, and the folder is deleted at the end. They cover:

- **Import formats** (`ImportFormatsTest.php`): one small example file per source in `tests/fixtures/` (Last.fm API pages and
  lastfmstats.com files, ListenBrainz and Spotify ZIPs, Spotify's two histories, Maloja, Koito, `.scrobbler.log` in UTC and local
  time): recognised, and read into the right times, names and metadata.
- **The "already there" rule** (`DuplicateRuleTest.php`): re-imports, the same play under another title, the title window,
  doubles inside one file, deleted listens, dry runs, the source filter.
- **The library** (`LibraryTest.php`): MBIDs first, names in another case, exact names for edits, merges.
- **Sign-in** (`AuthTest.php`): sign-in limits, registration, the one-profile mode, the sign-in address, passwords.
- **Exports** (`ExportTest.php`): ZIP files, and an account moved to an empty server and imported twice.
- **Translation** (`I18nTest.php`): the browser's language, French plurals, numbers and dates, the "your" wordings, and a
  French entry for every text of the pages and of the scripts in `public/assets/`, the list of the scripts' texts, and every language
  file (its settings, its placeholders, no texts the code no longer has).

To add a format or fix an import bug, put a small example file in `tests/fixtures/` and a test next to the others: a file the
importer misreads is the most useful bug report. On GitHub the tests run on every push, with PHP 8.2 to 8.4
(`.github/workflows/tests.yml`).

## Security notes
- Registration is closed once the first account exists, unless `EARLOG_REGISTRATION=open`.
- There is no password reset by e-mail: whoever runs the server sets a new password with `scripts/reset-password.php`.
- The sign-in page can be given an address of its own with `EARLOG_LOGIN_PATH`; nothing on the site then links or leads to it.
- Failed sign-ins are counted per username (or email, as typed) and per IP address over 15 minutes. After 5 failures for a
  username, or 20 from one IP address, each further attempt must wait: 30 seconds, then twice as long after every new failure,
  up to 15 minutes. While the wait runs, the password is not checked. A successful sign-in clears the count. Behind a reverse
  proxy every visitor has the proxy's address, so only the per-username limit tells them apart.
- Every form and every state-changing request is protected by a CSRF token; sessions use `HttpOnly` and `SameSite=Lax`
  cookies (and `Secure` over HTTPS).
- A sign-in lasts 30 days from the last visit (the cookie is renewed once a day). Earlog writes sessions itself, as files in
  `storage/sessions/`: some hosts keep PHP's own session files in a shared folder whatever the settings say, and their defaults
  (24 minutes without a visit) and clean-ups would sign you out early.
  Signing out ends the session at once.
- API tokens are stored as hashes. Relay tokens are encrypted with libsodium and never shown again.
- Images from a URL are fetched only over http(s) on ports 80/443, from hosts that resolve to public addresses only (checked
  for every redirect), with a 15 MB limit. Every image is decoded and re-encoded server-side, whatever its source.
- Only `public/` is served; the scripts, the application code and `storage/` stay outside the web root.
- Profiles are read-only for anyone but their owner: profile URLs answer GET only, and every change goes through the unprefixed
  endpoints, which require a signed-in account and act on it. Hiding the editing controls is not the protection: artists, releases
  and MBIDs are shared, and any signed-in user could already edit those. A user's listens can only be deleted by that user.
- Covers and artist pictures are served to everyone (profiles are public).

## Artist images (optional, off by default)

Settings › Metadata › Artists › Pictures. When enabled, the Artist pictures job looks artists up by name on Deezer's public search API (no key) and stores the picture in `storage/artist-images/`. Only the name is sent. A result is used only when its name equals the artist's after normalising (case, accents, `&`/`and`, leading "The", punctuation); namesakes: most fans wins; no exact match = no picture. The job is paced (pause 1-60 s, daily limit), honours 429/403/503/451 and Deezer's quota error by pausing, and caches every answer (ok / none for 180 days / error with growing retry delays). After each scrobble, the automatic step also looks up the artist just played when it has no picture yet (one request, same rules; see the automatic background step). Pages never contact Deezer; they only show cached pictures, on the artist page and wherever an artist cover is shown (Overview, Library, Timeline).

**Commons pictures.** While artist images are on, the Commons pictures job (Settings › Metadata › Artists › Commons) also looks for a photo of each artist on Wikimedia Commons: the image of the Wikidata item its MusicBrainz page links (see the jobs table). Only the artist's MusicBrainz id is sent to MusicBrainz, and its Wikidata id to Wikimedia. The photo joins the artist's gallery, added by nobody in particular, with its author, licence and the links to its Commons page and licence text, which the licence asks to show: they are under the photo in the picture window and in the zoom window. While artist images are off, these photos do not show (a pick of one is kept).

On the artist page, **Picture** opens the artist's gallery (`artist_pictures`, files in `storage/artist-images/gallery/`): the Deezer picture, if any, the Commons photo, if any, and every picture added by hand, each with its source, who added it, its size and how many accounts picked it.

- **Adding** works like the release artwork window: upload, paste or drop an image, give a URL, or pick one of the Deezer suggestions (one request, only when you open the window). A picture belongs to that one artist (not its namesakes), is shared by every account, shows even when the Deezer feature is off, and is never replaced by the job. The new picture becomes the pick of the account that added it.
- **Each account picks** the picture its profile shows (`artist_picture_picks`; **Use this**, **Unpick**). Without a pick, the picture picked by most accounts shows; on a tie, the newest added by hand, then the Deezer picture, then the Commons photo (so a Commons photo shows when the artist has no Deezer picture, or when accounts picked it). Pictures of an artist you merged into another show in that other one's gallery.
- **Removing**: a picture added by hand can be removed by the account that added it (or by anyone once that account is deleted; the picture stays when its account goes). Its picks are dropped. Removing the Deezer picture keeps a mark so the job does not fetch it again. A Commons photo can be removed by anyone, and the job does not add it again.
- The pictures added by hand before the gallery existed (`artist-images/custom.json`) became gallery pictures on first use, added by nobody in particular; their old files are kept and `custom.json` is renamed `custom.migrated.json`.
- A click on the artist's picture opens it large; with several pictures, the one shown comes first and the arrows (or the ← → keys) go through the others, for visitors too. A Commons photo has its credit under it. Signed in, **Use this picture** under it makes the one on screen your pick.
- A gallery picture's address contains a random name never reused, so browsers keep it for good; a new pick shows at once.

## Speed

Rankings and counts are computed on ids from covering indexes (no listen rows are read), hours/days are grouped by SQLite instead of PHP, and the whole-history pages (all-time, years, months, top, discovery, pixel grid, year to year) and the Overview's blocks are kept in `storage/cache/` (`App\Services\ResultCache`). The cache key includes the
profile prefix, because the cached pages carry their links. The cache folder can be deleted at any time. It keeps the 150
results used last: reading a result marks it as used (at most once every 5 minutes), so a page visited often stays even when many
day or month pages are opened in between.

- **Labels.** The Labels tab of My Library and the label pages are saved too. Their key includes a version of the label data
  (labels of releases, labels, logos checked or fetched, release MBIDs set), which the metadata jobs change without sending
  a form, so a label or logo the jobs add shows at the next visit.

- **What ends a saved page.** A change you make (any form you send: edits, merges, deletions, settings; signing in or out
  does not count) ends every saved page. New scrobbles, new covers and a new day end most of them too.
- **Past periods keep their page.** A year, month or day that is over, and a My Library period that is over (last month,
  last year, a past custom range), is checked against the listens before its end only (their count and newest id), so new scrobbles do not end its saved page; an import of older listens, a change you make, a
  new cover or a new day still do.
- **Shared parts.** The growth chart of the all-time and year pages is the Overview's saved one. Discovery on a period page
  reads one saved map of the first listen of every artist, release and track (`Timeline::firsts()`) instead of looking into the
  past for each item; it is made again at once when an imported listen is older than the period's end.
- **Served as saved, refreshed after.** Top, Discovery, the all-time page, this year's page, the Overview's blocks and the
  pages of My Library's Artists, Releases and Tracks tabs (the Labels tab too) change with every scrobble. They are served
  as saved while only scrobbles, covers or the date changed since; once the answer has been sent, the server builds them again for the next visit, so they are at most one visit behind. The newest
  listens on the all-time and year pages are always read fresh. A change you make is never served from an older copy.
- **Built again after a change.** After a change you make, the all-time page, this year's page, the Overview's charts (with
  the growth chart those pages share), Top, Discovery and the first page of My Library's Artists, Releases, Tracks and Labels tabs
  (in their default order and period) are built again in the background, so the next visit does not wait for them.
- Work after the answer needs PHP-FPM or LiteSpeed (`fastcgi_finish_request()` / `litespeed_finish_request()`; most shared
  hosts, OVH included). Elsewhere (Apache's mod_php, `php -S`) nothing runs in the background: a saved page is served
  for up to 10 minutes after new scrobbles, then built while you wait. Only one request at a time does background work
  (`cache/later.lock`).
- **Pictures** (covers, artist pictures) are sent without a session, with `ETag` and `Last-Modified`: a reload gets a short
  `304` instead of the file. Their addresses carry a version (`?v=`: when a cover was fetched, the date of an artist
  picture's file, the hash of a cover added by hand), which changes with the picture, so browsers keep them for a year
  without asking again. An address without its current version (a page saved before) is kept a week (covers) or 30 days
  (artist pictures); the large version of a downloaded cover or of an artist picture, 30 days.
- **Artist pictures' records** (one `artist-images/meta/<key>.json` per artist) are also gathered in
  `artist-images/meta/index.json`, so Settings and the pictures job read one file instead of thousands. The index is built
  from the per-artist files when it is missing (after an account import too); it can be deleted at any time.
- **Picture files and their records are spread over subfolders** (`App\Shards`) named after the first two characters of the file
  name: `artwork/6f/6f0c….jpg`, `artwork/full/6f/…`, `artwork/custom/12/12-….jpg`, `artist-images/a3/a3….jpg`,
  `artist-images/meta/a3/a3….json`, `artist-images/gallery/7-/7-….jpg`, `label-logos/45/45-….png`. A folder then holds a few
  hundred files, so FTP clients list it whole (some hosts stop listing after a few thousand entries). `index.json`, `state.json`,
  `custom.json` and the locks stay in their folder. A file found directly in its folder (from a copy made the old way, or an
  older version) is still read, and moved to its subfolder by the background work: up to 500 files in 2 seconds after each
  scrobble, and up to 20 seconds per run of `scripts/metadata-worker.php`. A folder with nothing left to move is noted in
  `storage/shards.json` and looked at again a day later.

SQLite's table statistics (`sqlite_stat1`, which let it pick the right index) are built when missing and refreshed once a week, from a
sample of each index (`PRAGMA analysis_limit`), in a fraction of a second. The listen search reads its own covering index
(`idx_listens_search`) instead of the listen rows.

## License
Earlog is free software under the [GNU Affero General Public License v3.0](LICENSE). You may use, change and share it.
If you run a changed version on a server that other people use, you must offer them its source code too.
The **Source** link next to the version, at the bottom of the sidebar, leads to https://github.com/damsmcfly/earlog; a changed copy
points it to its own code with `EARLOG_SOURCE_URL`.
