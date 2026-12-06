# D100Project

This is a hobby project meant to be used by the creator and her friends, most of the code was generated using Claude but the d100 system is home brewed.

# Project Structure

this project uses Laravel alongside composer for its back end functionality, and it uses Vue.js for its front end.

# Installation and Use

only one person (the game master) needs to set up this project on their machine, players can access it through a local server hosted over wifi.
## What you need

- **WAMP** (Apache + MySQL), running
- **PHP 8.3 or newer** on the command line (check with `php -v`), with the `pdo_mysql` extension enabled
- **Composer**
- **Node.js** (includes npm)
- A terminal, e.g. **Git Bash**

## First-time setup

- In phpMyAdmin, create an empty database called **`d100`** (collation `utf8mb4_unicode_ci`).
- Open a terminal in the project folder (`C:\wamp64\www\D100Project`).
- Install the PHP packages: `composer install`
- Create your settings file: `cp .env.example .env`
  - If your MySQL `root` user has a password, add it to `DB_PASSWORD` in `.env`.
- Generate the app key: `php artisan key:generate`
- Create the tables and load the rules data: `php artisan migrate --seed`
- Install the front end packages: `npm install`
- Build the front end: `npm run build`

## Running it

- Start the server: `php artisan serve --host=0.0.0.0 --port=8000`
- On your computer, open **http://127.0.0.1:8000**
- **Create the Overseer account first.** Set `D100_SETUP_CODE` in `.env` to a long random phrase,
  open `/register` and enter it as the setup code (or run `php artisan d100:overseer`). The Overseer then
  sets up two-factor authentication with an authenticator app (required).
- **Players need an invite.** On the Players page, make an invite link for each player (single use,
  expires after a week).

## Letting players join over Wi-Fi

- Find your computer's local IP address: run `ipconfig` and look for **IPv4 Address** (e.g. `192.168.1.25`).
- Set your Wi-Fi network to **Private** in Windows settings.
- Allow ports 8000 (the app) and 5173 (the dev server) through the Windows firewall. Run once, in an
  administrator terminal:
  `netsh advfirewall firewall add rule name="D100 Terminal" dir=in action=allow protocol=TCP localport=8000,5173 profile=private`
- In `.env`, set:
  - `SERVER_HOST=0.0.0.0` so the app accepts connections from other devices
  - `VITE_LAN_HOST=192.168.1.25` (your IP) so phones can load the page's scripts in dev mode
- Start it with `composer run dev`, or with `npm run build` then `php artisan serve` if you don't need live reload.
- Players open the invite link (swap `localhost` for **YOUR-IP:8000**) on their phone or laptop and register.
- If your IP changes (new network, router restart), update `VITE_LAN_HOST` and restart `composer run dev`.

## Updating after code changes

- `composer install`
- `php artisan migrate` (adds new tables only; characters and inventories are kept)
- `npm install`
- `npm run build`

## Security

- **Accounts are invite-only.** The first account needs `D100_SETUP_CODE` from `.env`; everyone else needs
  an invite link from the Players page.
- **Passwords:** 12+ characters, and passwords found in known data breaches are refused (checked with
  haveibeenpwned.com using only the first 5 characters of the password's hash).
- **Two-factor authentication:** required for the Overseer (`D100_REQUIRE_OVERSEER_2FA`), optional for
  players, under your name → Account security. Save the recovery codes it shows.
- **Bots:** login, register and forgot-password forms have a hidden honeypot field and a time check. Add
  Cloudflare Turnstile keys (`TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY`) to show the "I am human" check.
- **Rate limits:** 5 failed logins per email per 5 minutes, 5 registrations per hour per IP, 3 password
  reset emails per 15 minutes, and 60 game actions a minute per account.
- **Password reset emails:** in development they're written to `storage/logs/laravel.log`
  (`MAIL_MAILER=log`). Online, set the `MAIL_*` values to a real email provider.
- **Before going online:** `APP_ENV=production`, `APP_DEBUG=false`, HTTPS, `SESSION_SECURE_COOKIE=true`,
  `SESSION_ENCRYPT=true`, and `APP_URL` set to the site's address (reset links use it).
- **Security headers:** every page tells browsers not to show the site inside another site's frame and
  not to guess file types. With `APP_ENV=production` it also sends a Content-Security-Policy (scripts
  only from this site and Cloudflare Turnstile) and, over HTTPS, HSTS. These are off in development so
  Vite and your Wi-Fi setup keep working. If a page breaks online, set `D100_CSP_REPORT_ONLY=true` and
  check the browser console.

## Deploying to cPanel

Deploys use cPanel's **Git Version Control** and `.cpanel.yml` (which runs `scripts/cpanel-deploy.sh`), so
no terminal is needed. Each deploy copies the code to `~/d100`, installs PHP packages, builds the front
end, migrates the database, loads the rules data and caches everything. `.env` and `storage/` on the
server are never overwritten.

1. **PHP and Node:** in *MultiPHP Manager* pick PHP 8.3+ for the domain. Node.js 22 must exist on the
   server (*Setup Node.js App* lists the versions; if there's none, ask your host).
2. **Repository:** *Git Version Control* → *Create* → turn on *Clone a Repository*, paste the GitHub URL
   (a private repo needs a deploy key: cPanel → *SSH Access* → generate a key, add the public key to the
   GitHub repo under *Settings → Deploy keys*, and clone with the `git@github.com:...` URL).
3. **Document root:** point the domain at `/home/<you>/d100/public` (*Domains* → *Manage*). If it's your
   main domain and the document root can't be changed, set `LINK_PUBLIC_HTML=true` in `.cpanel.yml`
   instead (your current `public_html` is kept as a backup folder).
4. **First deploy:** *Manage* → *Pull or Deploy* → *Deploy HEAD Commit*. This builds the site and creates
   `~/d100/.env` with production settings, a key and a random `D100_SETUP_CODE`, then stops.
5. **Database:** *Manage My Databases* → create a database and a user, add the user to the database with
   *ALL PRIVILEGES*.
6. **Settings:** *File Manager* → *Settings* → *Show Hidden Files*, open `~/d100/.env` and set `APP_URL`
   (https), `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, the `MAIL_*` values (an email account from
   cPanel's *Email Accounts* works: `MAIL_MAILER=smtp`, `MAIL_HOST=mail.<your domain>`, `MAIL_PORT=465`,
   `MAIL_SCHEME=smtps`) and optionally `TURNSTILE_*`.
7. **Deploy again.** Then open the site, register with the `D100_SETUP_CODE` from `.env`, and set up 2FA.

**Updating:** push to GitHub, then *Update from Remote* and *Deploy HEAD Commit*. The site shows a short
"back soon" page while it updates. After editing `.env`, deploy again so the new settings are used.
The log of each deploy is in `~/.cpanel/logs/` (files ending `_git_deploy.log`).

## Troubleshooting

- **White page:** delete the file `public/hot` (`rm public/hot`), then run `npm run build` again.
- **Phone shows a blank page with just "D100 Terminal":** the page loaded but its scripts didn't. Either
  set `VITE_LAN_HOST` and open port 5173 (see above), or stop `composer run dev`, `rm public/hot` and
  `npm run build`.
- **"Found another Vite dev process":** an old dev server is still running. Run
  `taskkill //PID <the PID in the message> //F` in Git Bash, then start again.
- **"Specified key was too long" when migrating:** make sure `config/database.php` has
  `'engine' => env('DB_ENGINE', 'InnoDB')`, then run `php artisan migrate:fresh --seed`
  (this wipes the database).
- **Players can't connect:** check the firewall rule, that the network is set to Private, and that the
  server was started with `--host=0.0.0.0`.

## Running the tests

- `php artisan test` (uses a separate in-memory database, so your game data is safe)
