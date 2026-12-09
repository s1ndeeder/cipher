# Cipher Migration

PHP 8.x compatible fork of All-in-One WP Migration with support for new `.wpress` format archives (with checksum tail).

## Why this exists

The upstream patched plugin breaks on:
- **PHP 8.0+** — `mysqli_query()` throws `ValueError` on empty queries
- **PHP 8.1+** — Deprecated return type warnings on iterator/filter classes
- **PHP 8.2+** — Dynamic property creation deprecation
- **New `.wpress` archives** — Files exported by official ai1wm v7.x have an 8-byte checksum tail that the patched plugin treats as corruption

This fork fixes all of the above.

## Patches Applied

| # | File | Issue | Fix |
|---|------|-------|-----|
| 1 | `class-ai1wm-database-mysqli.php` | `mysqli_query()` empty arg ValueError | Empty input check before query |
| 2 | `class-ai1wm-archiver.php` | New format archives marked corrupted | `is_valid()` accepts both -4377 and -4385 EOF offsets |
| 3 | iterator/filter classes | PHP 8.1 deprecated return types | `#[\ReturnTypeWillChange]` attributes |
| 4 | `class-ai1wm-database.php`, `class-ai1wm-database-mysqli.php` | PHP 8.2 dynamic properties | `#[\AllowDynamicProperties]` attribute |

## Quick Install

```bash
# Via WP-CLI
cd /path/to/wordpress
wp plugin install https://github.com/s1ndeeder/cipher/releases/latest/download/cipher-migration.zip --activate

# Or download manually
wget https://github.com/s1ndeeder/cipher/releases/latest/download/cipher-migration.zip
unzip cipher-migration.zip -d wp-content/plugins/
wp plugin activate cipher-migration
```

## Manual Build from Source

```bash
git clone git@github.com:s1ndeeder/cipher.git
cd cipher
zip -r cipher-migration.zip cipher-migration/ -x "*/storage/*" "*.git*"
```

## Usage

Plugin registers itself as `ai1wm` in WP-CLI:

```bash
# Backup
wp ai1wm backup

# Restore
wp ai1wm restore /path/to/backup.wpress --yes

# List backups
wp ai1wm list-backups
```

### After restore (CLI)

`wp ncres restore <file>` finishes with three extra steps:

1. **.htaccess reset** — current `.htaccess` is copied to `.htaccess.cipher-<date>.bak`, then replaced with the WordPress default block (same output as *Settings → Permalinks → Save*). Cached `rewrite_rules` are dropped so WordPress rebuilds them on the next request. Fixes 404 on inner pages after a CLI restore.
2. **Site check through this server** — home, one inner page (latest post/page) and `wp-login.php` are requested with the host pinned to this server's IP (`CURLOPT_RESOLVE`, like `curl --resolve`), so it works before DNS is switched. Prints status codes, off-host redirects, last PHP fatal on 5xx, SSL validity, where DNS points now, and a ready hosts-file line.
3. **Delete plugin?** — asked only in an interactive terminal, default **No**.

| Flag | Effect |
|------|--------|
| `--keep-htaccess` | Do not touch `.htaccess` |
| `--skip-check` | Skip the HTTP check |
| `--check-ip=<ip>` | Server IP to check through (default: hostname IP, then `127.0.0.1`) |
| `--keep-plugin` | Do not ask to delete the plugin |
| `--delete-plugin` | Delete the plugin without asking |

Separate commands:

```bash
wp ncres post-restore [--keep-htaccess] [--check-ip=<ip>]   # steps 1–2 only, e.g. after a manual restore
wp ncres self-delete                                        # deactivate + delete plugin, backups stay
```

### Export and foreign symlinks

Entries that PHP cannot stat (symlink pointing outside `open_basedir`, dangling link, no permission) are skipped during export instead of aborting it with `Unable to export`. Skipped paths are written to `storage/error.log`.

## Restoring Archives Without the Plugin

For cases where the plugin won't run (different PHP version, missing dependencies), use the standalone Python extractor:

```bash
python3 scripts/wpress_extract.py backup.wpress /tmp/extracted/
```

This produces:
- `database.sql` — patched to use your `wp_` prefix and fix empty BLOBs
- `wp-content/` — uploads, themes, plugins to copy in place

## Credits

Based on the patched fork of All-in-One WP Migration. Original plugin by ServMask Inc., licensed under GPL v3.

## License

GPL v3 (inherited from upstream)
