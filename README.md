# Release Pulse

WordPress plugin for desktop app authors:

- **Anonymous download counter**: counted links redirect to the real file (only GET, bots skipped, nothing personal stored). Public read-only totals at `/wp-json/release-pulse/v1/downloads`.
  - `key = https://url/file.zip` -> `/wp-json/release-pulse/v1/dl/<key>`
  - `key/ = https://url/folder/` -> `/wp-json/release-pulse/v1/dl/<key>?f=<file>`: every file of the folder, also future ones (the file must exist when the folder is on the same server)
- **Download history**: hourly aggregated rows with file, system, browser and, when the page passes them, `tz` (browser time zone -> country), `lang` and `ref` (referrer host). No IP, no cookies.
- **Per-installation update counter**: the app sends `POST /wp-json/release-pulse/v1/ping` with `id` (random UUID v4 of the installation), `version` and `event` (`check` or `update`). No IP is stored.
- **Admin page** (Tools > Release Pulse, admins only): download links setup, analysis by date range grouped by day, hour, month, hour of day, weekday, file, country, time zone, language, system, browser or origin, latest downloads, totals, versions, installations.

## Install

1. Zip the `release-pulse` folder.
2. WordPress admin > Plugins > Add New > Upload Plugin > Activate.
3. Tools > Release Pulse: add one `key = https://url/of/file.zip` per line, save.

## Notes

- Numbers are indicative: the endpoints are public, anyone could send fake pings.
- Exclude `/wp-json/` from page caches/CDN if counts do not move.
- Deleting the plugin from the admin removes its tables and settings.

License: GPLv2 or later.
