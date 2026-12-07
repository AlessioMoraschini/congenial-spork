# Release Pulse

WordPress plugin for desktop app authors:

- **Anonymous download counter**: counted links redirect to the real file (GET only, nothing personal stored).
  - `key = https://url/file.zip` -> `/wp-json/release-pulse/v1/dl/<key>`
  - `key/ = https://url/folder/` -> `/wp-json/release-pulse/v1/dl/<key>?f=<file>`: every file of the folder, also future ones (the file must exist when the folder is on the same server)
- **Bots and repeats left out** (Settings): crawlers, link previews, monitors and scripts are not counted, and neither is the same visitor downloading the same file again within N minutes (default 30; only a salted hash of the address lives, as a temporary entry, for that time). The page shows how many requests were left out.
- **Download history**: hourly aggregated rows with file, version, system, browser and, when the page passes them, `tz` (browser time zone), `lang` and `ref` (referrer host). No IP, no cookies.
- **Where from**: world zone (Europe, Asia, North America...), country and region. Zone and country come from the time zone of the browser; the region is the one sent by the host when there is one (Cloudflare "Add visitor location headers", `HTTP_X_GEO_REGION`, or any GeoIP plugin through the filter `rp_region`), else the country with the city of the time zone when the country has more than one (`United States / Chicago`). The address is never stored.
- **Analysis** (Tools > Release Pulse): date range grouped by day, hour, month, hour of day, weekday, version, file, file type, world zone, country, region, time zone, language, system, browser or origin; filters by text on file/version, zone, country, region, system, browser, language and origin; bar chart for time groups; a "Versions compared" table (all time, history, 7 and 30 days, first and last download, per day); export of the table or of every row as CSV or JSON.
- **Public totals** `/wp-json/release-pulse/v1/downloads?days=30`: `total`, `perFile`, `perVersion`, `last7`, `last30`, `daily` (day, hits) and `perZone`. Nothing personal.
- **Shortcodes**: `[release_pulse_downloads file="0.9.105" period="all|today|week|month|year|<days>" label="Downloads:"]` (a number) and `[release_pulse_chart days="30" file="" height="120"]` (bars as an inline SVG, no script). A **dashboard widget** shows today, 7 and 30 days, all time, the top files and what was left out.
- **Per-installation update counter**: the app sends `POST /wp-json/release-pulse/v1/ping` with `id` (random UUID v4 of the installation), `version` and `event` (`check` or `update`). No IP is stored.

## Install

1. Zip the `release-pulse` folder.
2. WordPress admin > Plugins > Add New > Upload Plugin > Activate.
3. Tools > Release Pulse: add one `key = https://url/of/file.zip` per line, save.

## Notes

- Numbers are indicative: the endpoints are public, anyone could send fake pings.
- Exclude `/wp-json/` from page caches/CDN if counts do not move.
- Deleting the plugin from the admin removes its tables and settings.

License: GPLv2 or later.
