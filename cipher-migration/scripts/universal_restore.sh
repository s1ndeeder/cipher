#!/usr/bin/env bash
#
# Cipher Restore Wizard — FULL (discovery + restore + .htaccess + health check)
# Run: bash universal_restore.sh
#
# WARNING: restore overwrites destination DB and wp-content.
# A DB safety dump is taken automatically before restore.
#
set -uo pipefail

# ---- colors (Namecheap orange) ----
if [ -t 1 ] || [ "${CIPHER_FORCE_COLOR:-0}" = "1" ]; then
  B=$'\e[1m'; D=$'\e[2m'; R=$'\e[0m'
  ORANGE=$'\e[38;5;208m'; AMBER=$'\e[38;5;214m'
  GREEN=$'\e[38;5;42m'; YELLOW=$'\e[38;5;221m'; RED=$'\e[38;5;203m'; GREY=$'\e[38;5;245m'
else
  B=''; D=''; R=''; ORANGE=''; AMBER=''; GREEN=''; YELLOW=''; RED=''; GREY=''
fi
line() { printf "${ORANGE}%s${R}\n" "────────────────────────────────────────────────────────────"; }
hdr()  {
  echo
  printf "${ORANGE}${B}  ╭──────────────────────────────────────────────────────╮${R}\n"
  printf "${ORANGE}${B}  │${R}  ${AMBER}${B}Cipher Restore Wizard${R}  ${GREY}· destination side${R}            ${ORANGE}${B}│${R}\n"
  printf "${ORANGE}${B}  ╰──────────────────────────────────────────────────────╯${R}\n"
  echo
}

WP_FLAGS=""; [ "$(id -u)" -eq 0 ] && WP_FLAGS="--allow-root"

find_wp_root() {
  local cands=( "$PWD" "$PWD/public_html" ); for d in ./*/public_html ./*/ ; do cands+=( "$d" ); done
  for d in "${cands[@]}"; do [ -f "$d/wp-load.php" ] && { ( cd "$d" && pwd ); return 0; }; done; return 1
}
find_wp() {
  command -v wp >/dev/null 2>&1 && { echo "wp"; return 0; }
  for p in /usr/local/bin/wp /opt/cpanel/*/wp ; do [ -x "$p" ] && { echo "$p"; return 0; }; done; return 1
}

hdr
WP_ROOT="$(find_wp_root)" || { printf "${RED}${B}x wp-load.php not found${R} (CWD: %s)\n" "$PWD"; exit 1; }
WP_BIN="$(find_wp)"        || { printf "${RED}${B}x wp-cli not found${R}\n"; exit 1; }
WP() { "$WP_BIN" "$@" --path="$WP_ROOT" $WP_FLAGS; }

printf "  ${GREEN}+${R} WP root: ${B}%s${R}\n" "$WP_ROOT"
printf "  ${GREEN}+${R} wp-cli:  ${B}%s${R} ${GREY}%s${R}\n" "$WP_BIN" "$WP_FLAGS"
DOMAIN="$( WP option get siteurl 2>/dev/null | sed -E 's#https?://##; s#/.*##' )"
[ -z "$DOMAIN" ] && DOMAIN="unknown-domain"
printf "  ${GREEN}+${R} Domain:  ${B}%s${R}\n" "$DOMAIN"

# ---- collect ----
BACKUP_DIR="$WP_ROOT/wp-content/ai1wm-backups"; declare -a FILES=()
collect() {
  { [ -d "$BACKUP_DIR" ] && find "$BACKUP_DIR" -maxdepth 1 -type f \( -name '*.ncpress' -o -name '*.wpress' \) 2>/dev/null
    find "$WP_ROOT" -maxdepth 3 -type f \( -name '*.ncpress' -o -name '*.wpress' \) 2>/dev/null; } | sort -u
}
while IFS= read -r f; do [ -n "$f" ] && FILES+=( "$f" ); done < <(
  collect | while IFS= read -r p; do printf '%s\t%s\n' "$(stat -c %Y "$p" 2>/dev/null||echo 0)" "$p"; done | sort -rn | cut -f2- )

echo; line
[ ${#FILES[@]} -eq 0 ] && { printf "  ${YELLOW}${B}! No backups found${R}\n"; exit 0; }
printf "  ${AMBER}${B}Backups found: %d${R}\n\n" "${#FILES[@]}"
i=1; for f in "${FILES[@]}"; do
  name="$(basename "$f")"; size="$(du -h "$f" 2>/dev/null|cut -f1)"; date="$(stat -c '%y' "$f" 2>/dev/null|cut -d. -f1)"
  loc=""; [ "$(dirname "$f")" != "$BACKUP_DIR" ] && loc=" ${YELLOW}[outside ai1wm-backups]${R}"
  printf "  ${B}%2d)${R} ${AMBER}%s${R}%s\n      ${GREY}%s · %s${R}\n" "$i" "$name" "$loc" "$size" "$date"; i=$((i+1))
done
line; echo

# ---- select ----
if [ ${#FILES[@]} -eq 1 ]; then CHOICE=1; printf "  ${GREY}Single backup, auto-selected.${R}\n"
else
  printf "  ${B}Select backup to restore${R} ${GREY}[1-%d, q=quit]:${R} " "${#FILES[@]}"; read -r CHOICE
  [ "$CHOICE" = "q" ] && { echo "  Aborted."; exit 0; }
  { ! [[ "$CHOICE" =~ ^[0-9]+$ ]] || [ "$CHOICE" -lt 1 ] || [ "$CHOICE" -gt ${#FILES[@]} ]; } && { printf "  ${RED}Invalid.${R}\n"; exit 1; }
fi
SEL="${FILES[$((CHOICE-1))]}"; SEL_NAME="$(basename "$SEL")"

# ---- read source PHP from archive package.json (fact, not guess) ----
SRC_PHP=""
SRC_PHP="$( { head -c 2000000 "$SEL" 2>/dev/null | strings | grep -o '"PHP":{"Version":"[0-9.]*"' | head -1 | grep -o '[0-9][0-9.]*'; } 2>/dev/null )"
DST_PHP="$(php -r 'echo PHP_VERSION;' 2>/dev/null)"

# ---- confirm ----
echo; line
printf "  ${RED}${B}! OVERWRITES DATABASE AND wp-content OF:${R}\n      ${B}%s${R} ${GREY}(%s)${R}\n" "$DOMAIN" "$WP_ROOT"
printf "  ${GREY}Backup: %s${R}\n" "$SEL_NAME"
line
printf "  ${AMBER}${B}Do you wish to restore '%s' on %s?${R} ${GREY}[y/N]:${R} " "$SEL_NAME" "$DOMAIN"
read -r CONF; case "$CONF" in y|Y|yes|YES) ;; *) echo "  Aborted."; exit 0;; esac

# ---- safety dump ----
TS="$(date +%Y%m%d-%H%M%S)"; SAFETY="/tmp/cipher-pre-restore-${DOMAIN}-${TS}.sql"
printf "\n  ${GREY}Safety DB dump -> %s${R}\n" "$SAFETY"
if WP db export "$SAFETY" >/dev/null 2>&1; then
  printf "  ${GREEN}+ Safety dump OK${R} ${GREY}(%s)${R}\n" "$(du -h "$SAFETY" 2>/dev/null|cut -f1)"
else
  printf "  ${YELLOW}! Safety dump FAILED. ${AMBER}Continue WITHOUT rollback? [y/N]:${R} "; read -r C2
  case "$C2" in y|Y|yes|YES) ;; *) echo "  Aborted."; exit 1;; esac
fi

# ---- ensure in ai1wm-backups ----
if [ "$(dirname "$SEL")" != "$BACKUP_DIR" ]; then
  printf "  ${GREY}Copying into ai1wm-backups/ ...${R}\n"; mkdir -p "$BACKUP_DIR"
  cp -f "$SEL" "$BACKUP_DIR/$SEL_NAME" || { printf "  ${RED}Copy failed.${R}\n"; exit 1; }
fi

# ---- restore ----
echo; line; printf "  ${AMBER}${B}Restoring...${R}\n"; line
WP ncres restore "$SEL_NAME"; RC=$?
echo; line
if [ $RC -ne 0 ]; then
  printf "  ${RED}${B}x Restore exited with code %d${R}\n" "$RC"
  printf "  ${GREY}Rollback: wp db import %s %s${R}\n" "$SAFETY" "$WP_FLAGS"; line; exit $RC
fi
printf "  ${GREEN}${B}+ Restore finished.${R}\n"; line

# =====================================================
# .htaccess fix (preserve non-WP rules, fix only WP block)
# =====================================================
echo; printf "  ${AMBER}${B}Fixing .htaccess / permalinks...${R}\n"
HT="$WP_ROOT/.htaccess"
[ -f "$HT" ] && cp -f "$HT" "/tmp/cipher-htaccess-${DOMAIN}-${TS}.bak" && printf "  ${GREY}Old .htaccess backed up to /tmp/${R}\n"

# proper way first: let WP regenerate
WP rewrite flush --hard >/dev/null 2>&1

# verify WP block exists; if not, inject it (root install, RewriteBase /)
if [ ! -f "$HT" ] || ! grep -q "BEGIN WordPress" "$HT" 2>/dev/null; then
  {
    [ -f "$HT" ] && grep -v "BEGIN WordPress" "$HT" 2>/dev/null  # keep any non-WP lines
    cat <<'EOF'
# BEGIN WordPress
<IfModule mod_rewrite.c>
RewriteEngine On
RewriteBase /
RewriteRule ^index\.php$ - [L]
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule . /index.php [L]
</IfModule>
# END WordPress
EOF
  } > "${HT}.new" && mv -f "${HT}.new" "$HT"
  printf "  ${GREEN}+ WP rewrite block written${R}\n"
else
  printf "  ${GREEN}+ WP rewrite block present${R}\n"
fi

# =====================================================
# Health check — FACTS + EVIDENCE, single verdict
# =====================================================
echo; line; printf "  ${AMBER}${B}Health check${R}\n"; line

# PHP source vs destination (fact)
if [ -n "$SRC_PHP" ]; then
  printf "  ${B}PHP:${R} source ${AMBER}%s${R} -> destination ${AMBER}%s${R}" "$SRC_PHP" "$DST_PHP"
  if [ "${SRC_PHP%%.*}" != "${DST_PHP%%.*}" ]; then printf "  ${YELLOW}(major mismatch — check if site needs source PHP)${R}\n"
  else printf "  ${GREY}(same major)${R}\n"; fi
else
  printf "  ${B}PHP:${R} destination ${AMBER}%s${R} ${GREY}(source version not found in archive)${R}\n" "$DST_PHP"
fi

# WP installed + table count + users
WP core is-installed >/dev/null 2>&1 && WP_OK=1 || WP_OK=0
TBL="$(WP db query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE();" --skip-column-names 2>/dev/null | tr -d '[:space:]')"
USERS="$(WP user list --format=count 2>/dev/null)"
printf "  ${B}WP installed:${R} %s   ${B}Tables:${R} %s   ${B}Users:${R} %s\n" \
  "$([ "$WP_OK" = 1 ] && echo "${GREEN}yes${R}" || echo "${RED}no${R}")" "${TBL:-?}" "${USERS:-?}"

# Hello World check (DB-not-restored signature)
HELLO="$(WP post list --post_type=post --field=post_title 2>/dev/null | grep -ic 'Hello world')"
POSTS="$(WP post list --post_type=post --format=count 2>/dev/null)"

# local HTTP code + redirect target (domain still points to source, so hit locally with Host header)
HDRS="$(curl -s -o /dev/null -D - -H "Host: $DOMAIN" "http://127.0.0.1/" 2>/dev/null)"
HTTP="$(printf '%s' "$HDRS" | grep -oiE 'HTTP/[0-9.]+ [0-9]+' | head -1 | grep -oE '[0-9]+$')"
LOC="$(printf '%s' "$HDRS" | grep -oiE '^location: .*' | head -1 | sed 's/^[Ll]ocation: //; s/[[:space:]]*$//')"
[ -z "$HTTP" ] && HTTP="$(curl -s -o /dev/null -w '%{http_code}' "https://$DOMAIN/" 2>/dev/null)"
DB_SITEURL="$(WP option get siteurl 2>/dev/null | sed -E 's#https?://##; s#/.*##')"
printf "  ${B}HTTP (home, local):${R} %s" "${HTTP:-no-response}"
[ -n "$LOC" ] && printf "  ${GREY}-> %s${R}" "$LOC"
printf "\n"
printf "  ${B}DB siteurl:${R} %s   ${B}This host:${R} %s\n" "${DB_SITEURL:-?}" "$DOMAIN"

# =========== DIAGNOSTICS (multiple checks, not one verdict) ===========
DBG="$WP_ROOT/wp-content/debug.log"
TBL_N="${TBL:-0}"; USERS_N="${USERS:-0}"
echo

ok()   { printf "  ${GREEN}+${R} %s\n" "$1"; }
warn() { printf "  ${YELLOW}!${R} %s\n" "$1"; }
bad()  { printf "  ${RED}x${R} %s\n" "$1"; }
hint() { printf "    ${GREY}%s${R}\n" "$1"; }

# 1. Database presence (only table count is a reliable signal)
if [ "$TBL_N" -lt 15 ]; then
  bad  "Database almost empty ($TBL_N tables) — DB did not restore"
  hint "Likely .wpress without database.sql (known new-AIO issue). Import DB separately."
else
  ok   "Database present ($TBL_N tables, $USERS_N users)"
fi

# 2. HTTP response
case "$HTTP" in
  200)        ok   "Home responds 200 OK" ;;
  301|302)
    if [ -n "$DB_SITEURL" ] && [ "$DB_SITEURL" != "$DOMAIN" ]; then
      warn "Home redirects to old domain ($DB_SITEURL)"
      hint "wp search-replace '$DB_SITEURL' '$DOMAIN' --all-tables $WP_FLAGS"
    else
      ok   "Home responds $HTTP (self-redirect, e.g. http->https — normal)"
    fi ;;
  500|503)
    bad  "Home returns $HTTP (fatal error)"
    if [ -f "$DBG" ]; then
      printf "${GREY}"; grep -i "fatal" "$DBG" 2>/dev/null | tail -3; printf "${R}"
    else
      hint "No debug.log. Enable: wp config set WP_DEBUG true --raw && wp config set WP_DEBUG_LOG true --raw"
    fi ;;
  ""|000)     warn "Home gave no local response (vhost/Host-header mismatch — open in browser)" ;;
  *)          warn "Home returned HTTP $HTTP — open the site and check" ;;
esac

# 3. PHP major mismatch (already printed source->dest above; flag only if major differs)
if [ -n "$SRC_PHP" ] && [ "${SRC_PHP%%.*}" != "${DST_PHP%%.*}" ]; then
  warn "PHP major differs: source ${SRC_PHP%%.*}.x vs destination ${DST_PHP%%.*}.x"
  hint "If site errors, switch destination PHP to ${SRC_PHP%%.*}.x in the panel."
fi

# 4. Cosmetic note
[ "$HELLO" -ge 1 ] && hint "Note: default 'Hello world' post still present (cosmetic)."

line
printf "  ${GREY}Manual step: open the site and compare against source.${R}\n"
printf "  ${GREY}Rollback dump: %s${R}\n" "$SAFETY"
echo
