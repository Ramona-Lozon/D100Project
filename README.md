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
- **Register first.** The first account created becomes the game master (Overseer); everyone after
  that is a player.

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
- Players open **http://YOUR-IP:8000** on their phone or laptop and register an account.
- If your IP changes (new network, router restart), update `VITE_LAN_HOST` and restart `composer run dev`.

## Updating after code changes

- `composer install`
- `php artisan migrate` (adds new tables only; characters and inventories are kept)
- `npm install`
- `npm run build`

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
