# Release Pulse

WordPress plugin for desktop app authors:

- **Anonymous download counter**: counted links `/wp-json/release-pulse/v1/dl/<key>` redirect to the real file (only GET, bots skipped, nothing personal stored). Public read-only totals at `/wp-json/release-pulse/v1/downloads`.
- **Per-installation update counter**: the app sends `POST /wp-json/release-pulse/v1/ping` with `id` (random UUID v4 of the installation), `version` and `event` (`check` or `update`). No IP is stored.
- **Admin page** (Tools > Release Pulse, admins only): download links setup, totals, versions, installations.

## Install

1. Zip the `release-pulse` folder.
2. WordPress admin > Plugins > Add New > Upload Plugin > Activate.
3. Tools > Release Pulse: add one `key = https://url/of/file.zip` per line, save.

## Notes

- Numbers are indicative: the endpoints are public, anyone could send fake pings.
- Exclude `/wp-json/` from page caches/CDN if counts do not move.
- Deleting the plugin from the admin removes its tables and settings.

License: GPLv2 or later.
