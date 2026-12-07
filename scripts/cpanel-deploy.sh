#!/bin/bash
# Deploys the D100 game manager on cPanel shared hosting (no terminal needed).
# Run by .cpanel.yml from the repository folder. Safe to run again and again.
#
#   1. copies the code from the repository to DEPLOY_PATH (your .env and storage/ are never touched)
#   2. installs PHP packages with Composer (downloads composer.phar if the server has none)
#   3. builds the Vue front end with npm (then deletes node_modules to save disk space / inodes)
#   4. first deploy only: creates .env with production settings, an APP_KEY and a random D100_SETUP_CODE
#   5. migrates the database and loads the rules data (the seeder only updates rules, never players)
#   6. caches config, routes and views
#
# While it runs on an already-live site, visitors get a short "back soon" page (artisan down).

set -euo pipefail

REPO="$(pwd)"
DEPLOY="${DEPLOY_PATH:-$HOME/d100}"
DEPLOY="${DEPLOY%/}"
TOOLS="$HOME/.d100-deploy"
LINK_PUBLIC_HTML="${LINK_PUBLIC_HTML:-false}"
NOW="$(date +%Y%m%d-%H%M%S)"

say()  { echo "==> $*"; }
warn() { echo "!!! $*"; }
die()  { echo; echo "XXX DEPLOY FAILED: $*"; echo; exit 1; }

trap 'code=$?; if [ $code -ne 0 ] && [ "${WAS_LIVE:-false}" = true ]; then echo "!!! The site is still in maintenance mode. Fix the error above and deploy again."; fi' EXIT

say "Deploying $(git -C "$REPO" rev-parse --short HEAD 2>/dev/null || echo '?') from $REPO to $DEPLOY"
[ -f "$REPO/artisan" ] || die "run this from the project folder (artisan not found in $REPO)"
mkdir -p "$DEPLOY" "$TOOLS"

# ---------------------------------------------------------------- PHP (needs 8.3+)
php_ok() { [ -x "$1" ] && "$1" -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);' >/dev/null 2>&1; }
PHP=""
for c in "${PHP_BIN:-}" \
         /opt/cpanel/ea-php83/root/usr/bin/php /opt/cpanel/ea-php84/root/usr/bin/php /opt/cpanel/ea-php85/root/usr/bin/php \
         /opt/alt/php83/usr/bin/php /opt/alt/php84/usr/bin/php /opt/alt/php85/usr/bin/php \
         "$(command -v php 2>/dev/null || true)" /usr/local/bin/php /usr/bin/php; do
    if [ -n "$c" ] && php_ok "$c"; then PHP="$c"; break; fi
done
[ -n "$PHP" ] || die "no PHP 8.3+ found. Install/enable PHP 8.3 in cPanel (MultiPHP Manager) or set PHP_BIN in .cpanel.yml"
say "PHP: $PHP ($("$PHP" -r 'echo PHP_VERSION;'))"
for ext in pdo_mysql mbstring openssl tokenizer xml ctype fileinfo; do
    "$PHP" -r "exit(extension_loaded('$ext') ? 0 : 1);" || warn "PHP extension '$ext' is not loaded for $PHP - enable it in cPanel (Select PHP Version / PHP Extensions)"
done

# ---------------------------------------------------------------- Composer
COMPOSER="$TOOLS/composer.phar"
if [ ! -f "$COMPOSER" ]; then
    say "Downloading composer.phar"
    URL="https://getcomposer.org/download/latest-stable/composer.phar"
    if command -v curl >/dev/null; then
        curl -fsSL "$URL" -o "$COMPOSER.tmp" && curl -fsSL "$URL.sha256" -o "$COMPOSER.sha256"
    else
        "$PHP" -r "copy('$URL', '$COMPOSER.tmp'); copy('$URL.sha256', '$COMPOSER.sha256');"
    fi
    EXPECTED="$(cut -d' ' -f1 < "$COMPOSER.sha256")"
    ACTUAL="$("$PHP" -r "echo hash_file('sha256', '$COMPOSER.tmp');")"
    [ -n "$EXPECTED" ] && [ "$EXPECTED" = "$ACTUAL" ] || { rm -f "$COMPOSER.tmp"; die "composer.phar checksum did not match - try deploying again"; }
    mv "$COMPOSER.tmp" "$COMPOSER"
fi
composer() { "$PHP" -d memory_limit=-1 "$COMPOSER" "$@"; }

# ---------------------------------------------------------------- Node (Vite 8 needs 20.19+ or 22.12+)
node_ok() { [ -x "$1" ] && "$1" -e 'const [a,b]=process.versions.node.split(".").map(Number);process.exit((a===20&&b>=19)||(a===22&&b>=12)||a>22?0:1)' >/dev/null 2>&1; }
NODE=""
for c in "${NODE_BIN:-}" \
         /opt/alt/alt-nodejs24/root/usr/bin/node /opt/alt/alt-nodejs22/root/usr/bin/node /opt/alt/alt-nodejs20/root/usr/bin/node \
         /opt/cpanel/ea-nodejs24/bin/node /opt/cpanel/ea-nodejs22/bin/node /opt/cpanel/ea-nodejs20/bin/node \
         $(ls -d "$HOME"/nodevenv/*/*/bin/node 2>/dev/null || true) \
         "$(command -v node 2>/dev/null || true)" /usr/local/bin/node /usr/bin/node; do
    if [ -n "$c" ] && node_ok "$c"; then NODE="$c"; break; fi
done
if [ -n "$NODE" ]; then
    say "Node: $NODE ($("$NODE" -v))"
else
    warn "No Node.js 20.19+/22.12+ found - the front end can't be built on this server."
fi

# ---------------------------------------------------------------- maintenance mode (only if the site already runs)
# storage/d100-deployed is written at the end of a fully successful deploy (database included).
WAS_LIVE=false
if [ -f "$DEPLOY/storage/d100-deployed" ] && [ -f "$DEPLOY/vendor/autoload.php" ]; then
    if (cd "$DEPLOY" && "$PHP" artisan down --retry=15 >/dev/null 2>&1); then
        WAS_LIVE=true
        say "Site is in maintenance mode while it updates"
    fi
fi

# ---------------------------------------------------------------- copy the code
say "Copying files"
if command -v rsync >/dev/null; then
    # Excluded paths are neither copied nor deleted, so .env, storage, vendor and the build survive.
    rsync -a --delete \
        --exclude='/.git/' --exclude='/.env' --exclude='/.env.*.bak' \
        --exclude='/node_modules/' --exclude='/vendor/' \
        --exclude='/public/build/' --exclude='/public/hot' --exclude='/public/storage' \
        --exclude='/storage/' --exclude='/bootstrap/cache/*.php' \
        "$REPO/" "$DEPLOY/"
else
    warn "rsync not found - copying without removing deleted files"
    tar -C "$REPO" --exclude='./.git' --exclude='./node_modules' --exclude='./vendor' --exclude='./storage' \
        --exclude='./public/build' --exclude='./.env' -cf - . | tar -C "$DEPLOY" -xf -
fi
cd "$DEPLOY"

# storage/ is never copied over, so make sure Laravel's folders exist
mkdir -p storage/app/public storage/app/private storage/framework/cache/data storage/framework/sessions \
         storage/framework/views storage/logs bootstrap/cache
chmod -R u+rwX,go-w storage bootstrap/cache

# ---------------------------------------------------------------- .env (first deploy only)
FIRST_ENV=false
if [ ! -f .env ]; then
    FIRST_ENV=true
    say "Creating .env with production settings"
    cp .env.example .env
    setenv() {  # setenv KEY VALUE  - replace the line, or add it
        if grep -q "^$1=" .env; then
            "$PHP" -r '$f=".env"; file_put_contents($f, preg_replace("/^".preg_quote($argv[1],"/")."=.*$/m", $argv[1]."=".$argv[2], file_get_contents($f)));' "$1" "$2"
        else
            printf '%s=%s\n' "$1" "$2" >> .env
        fi
    }
    setenv APP_ENV production
    setenv APP_DEBUG false
    setenv LOG_LEVEL warning
    setenv DB_USERNAME CHANGE_ME
    setenv DB_DATABASE CHANGE_ME
    setenv SESSION_SECURE_COOKIE true
    setenv SESSION_ENCRYPT true
    setenv D100_SETUP_CODE "$("$PHP" -r 'echo implode("-", str_split(bin2hex(random_bytes(12)), 6));')"
    chmod 600 .env
fi

# ---------------------------------------------------------------- PHP packages
say "Installing PHP packages"
composer install --no-dev --optimize-autoloader --no-interaction --no-progress --prefer-dist

grep -q '^APP_KEY=base64:' .env || { say "Generating APP_KEY"; "$PHP" artisan key:generate --force; }

# forget the old cached config/routes/views so .env changes always apply. (Not optimize:clear: that
# also empties the app cache in the database - rate-limit counters and used 2FA codes live there.)
for what in config route view event; do "$PHP" artisan "$what:clear" >/dev/null; done

# ---------------------------------------------------------------- front end
if [ -n "$NODE" ]; then
    say "Building the front end"
    NODE_DIR="$(dirname "$NODE")"
    ( export PATH="$NODE_DIR:$PATH"
      npm ci --no-audit --no-fund --include=dev
      npm run build )
    rm -rf node_modules
elif [ -f public/build/manifest.json ]; then
    warn "Keeping the previous front-end build (changes to Vue/CSS in this commit are NOT live)."
else
    die "the front end has never been built. Enable Node.js 22 in cPanel (Setup Node.js App or ask your host), or set NODE_BIN in .cpanel.yml"
fi

# ---------------------------------------------------------------- public_html link (opt-in)
if [ "$LINK_PUBLIC_HTML" = "true" ]; then
    if [ -L "$HOME/public_html" ]; then
        say "public_html already links to $(readlink "$HOME/public_html")"
    else
        [ -e "$HOME/public_html" ] && mv "$HOME/public_html" "$HOME/public_html.backup-$NOW"
        ln -s "$DEPLOY/public" "$HOME/public_html"
        say "public_html now links to $DEPLOY/public (old folder kept as public_html.backup-$NOW)"
    fi
fi

# ---------------------------------------------------------------- database
if grep -q '=CHANGE_ME$' .env || ! "$PHP" artisan db:show >/dev/null 2>&1; then
    echo
    echo "================================================================================"
    if [ "$FIRST_ENV" = true ]; then
        echo " First deploy done - the site is built but the database isn't set up yet."
    else
        echo " Can't connect to the database - check the DB_ settings in $DEPLOY/.env"
    fi
    echo
    echo " 1. cPanel > Manage My Databases (or Database Wizard): create a database and a"
    echo "    user, and give the user ALL PRIVILEGES on the database."
    echo " 2. File Manager > $DEPLOY/.env  (Settings > Show Hidden Files) and set:"
    echo "      APP_URL=https://your-domain        DB_DATABASE / DB_USERNAME / DB_PASSWORD"
    echo "      MAIL_* (for password reset emails)  TURNSTILE_* (optional)"
    echo "    D100_SETUP_CODE was filled in with a random code - you need it to make the"
    echo "    Overseer account on the Register page."
    echo " 3. Deploy HEAD Commit again."
    echo "================================================================================"
    [ "$WAS_LIVE" = true ] && die "database unreachable"
    exit 0
fi

say "Migrating the database"
"$PHP" artisan migrate --force
say "Loading rules data"
"$PHP" artisan db:seed --force

# ---------------------------------------------------------------- caches + back online
say "Caching config, routes and views"
"$PHP" artisan optimize

date > storage/d100-deployed
# also lifts maintenance mode left behind by an earlier failed deploy
[ -f storage/framework/down ] && "$PHP" artisan up
say "Deploy finished: $(grep '^APP_URL=' .env | cut -d= -f2-)"
