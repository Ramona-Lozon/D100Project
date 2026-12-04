# D100 Terminal

A game manager for the D100 Fallout TTRPG (Vault Dwellers Survival Guide rules), built with
Laravel 13, MySQL, Inertia and Vue 3.

What it does today:

- **Accounts.** The first account you register is the game master (Overseer); everyone after that is a
  player. The GM can promote other players on the Players page.
- **Character builder.** The VDSG creation steps: phenotype and subtype, 35-point ability buy, traits,
  origin, tag skills, and a bonus perk or mutations where the subtype allows them. Origin starting gear goes
  into the inventory and starting caps are rolled.
- **Character sheet.** Abilities with ability dice and check %, HP per hit location, skills with tag and rank
  bonuses, knowledge skills, perks, traits, mutations, inventory and notes. Click to roll any check.
- **Dice roller.** d100 checks with bonus/penalty dice (same sizes cancel), levels of success, crits based on
  Luck, any dice expression (`2d6+1d4+3`), hidden rolls for the GM, and a shared roll log that updates live.
- **Item mail.** Send items from one character's inventory to another's. The item leaves the sender
  straight away and arrives when the recipient accepts; declining or cancelling sends it back.
- **Compendium.** Browse every item, perk, trait, mutation, origin and phenotype from the spreadsheet.
- **Parties.** The Overseer starts a party and invites players; they accept from the Party page. Everyone
  in a party gets the **party dashboard**: your active characters, the party's vehicles, everyone else
  (the Overseer sees the whole party here), and an inventory viewer for each character or vehicle, plus a
  combined view of all active characters and vehicles.
- **Mounts, pets, beasts of burden, NPCs and vehicles** are all characters, so they have inventories, HP,
  status effects and can send and receive items. Make them from the dashboard ("+ NPC, mount or vehicle").
  Players can make mounts, pets, beasts and vehicles; only the Overseer makes NPCs. Vehicles can have their
  own hit locations (`Frame:40, Engine:20, Wheels:20`) and anyone in the party can load and unload them.
- **Sending items.** If you control both ends (your own characters, a party vehicle, or you're the
  Overseer) the item moves straight away; otherwise it goes through item mail and waits to be accepted.
- **Status effects** from the Rules tab (Bleeding, Burning, Blinded, Prone…) or custom ones, with status
  dice that drop at the start or end of the character's turn. Damage, healing and radiation can be typed
  as numbers or dice. Anyone can do all of this to their own sheet; the Overseer can do it to anyone's.
- **Equipment.** Equipped weapons need a weapon slot: everyone has 2, armour with `Equip Slots(+N)` adds
  more, and holsters add a slot for their weapon type (max 4 holsters). Worn armour soaks damage on the
  locations it covers and tracks its own HP.
- **Turn based mode.** The Overseer starts it from the party dashboard, picks who's in and their team
  colour (green is always friendly), and gives turns ("Next turn" or "Give turn" on anyone). On your
  turn, tap your character to highlight it and press **Interact** on anyone to attack, give or use an
  item, assist, or ride/get in. Off turn you can only react: when an attack hits one of your characters
  you choose a defense die or take the hit. The Overseer can act at any time, with any NPC or vehicle she
  controls or with nobody highlighted, and also has damage, heal, radiation, effects, new items and notes.
- **Mobile friendly tooltips.** Anything with a hover tooltip also has an ⓘ button that opens it as a
  pop up.

## First-time setup (Windows + WAMP)

You need **PHP 8.3 or newer** on the command line, plus Composer and Node.js. WAMP has PHP 8.3, 8.4 and
8.5 installed; check which one your terminal uses with `php -v`. If it's older than 8.3, put
`C:\wamp64\bin\php\php8.4.15` first in your PATH. You also need the `pdo_mysql` extension enabled in that
PHP's `php.ini`.

1. Start WAMP, open phpMyAdmin and create an empty database called **`d100`**
   (collation `utf8mb4_unicode_ci`).
2. Open a terminal in `C:\wamp64\www\D100Project` and run:

   ```
   composer install
   cp .env.example .env        (Git Bash; in Command Prompt use: copy .env.example .env)
   php artisan key:generate
   php artisan migrate --seed
   npm install
   npm run build
   ```

   `migrate --seed` creates the tables and loads the rules data from `database/data/*.json`.
   Tables are always created as InnoDB (set in `config/database.php`), even if WAMP's MySQL defaults
   to MyISAM.
   If your MySQL root user has a password, put it in `DB_PASSWORD` in `.env` first.
3. Start the app:

   ```
   composer run dev
   ```

   This runs `php artisan serve` and Vite together. Open http://127.0.0.1:8000, register the GM account,
   and have your players register theirs.

   If you'd rather use two terminals: `php artisan serve` in one and `npm run dev` in the other.

Playing over your home network: run `php artisan serve --host=0.0.0.0` and have players open
`http://<your-PC's-IP>:8000`. They also need `npm run build` to have been run (or Vite running with
`--host`).

## Running the tests

```
php artisan test
```

The tests use an in-memory SQLite database, so they never touch your game data. They cover the rules
formulas, dice maths, character builder validation, permissions, item transfers, hidden rolls, parties,
weapon slots, armour soak, status effects and turn based mode.

## Updating the rules data from the spreadsheet

The rules data comes from the VDSG Google Sheet, exported to JSON in `database/data/`. To refresh it after
editing the sheet:

1. In Google Sheets: File → Download → Microsoft Excel (.xlsx).
2. With Python 3 and `openpyxl` installed (`pip install openpyxl`):

   ```
   python tools/extract_vdsg.py "Fallout - VDSG.xlsx" database/data
   php artisan db:seed --class=RulesSeeder
   ```

   The seeder updates rows by name, so existing characters keep working. `phenotypes.json` isn't
   generated by the script; it's written by hand because that tab is prose, not a table. The stat
   modifiers on traits and mutations (the `modifiers` field, e.g. Bruiser's +2 Strength) are also
   hand-written. The script keeps them when you re-run it, but a **new** trait or mutation that changes
   abilities needs its modifiers added to `traits.json` or `mutations.json`.

## Where things live

| What | Where |
|---|---|
| Rules formulas (point buy, ability dice, skills, HP) | `app/Game/Vdsg.php` |
| Dice and d100 checks | `app/Game/Dice.php` |
| Character builder validation | `app/Services/CharacterBuilder.php` |
| Starting gear parsing | `app/Services/StartingItems.php` |
| Item mail and moving items | `app/Services/ItemTransferService.php` |
| Status effect catalogue | `app/Game/Conditions.php` |
| Weapon slots, armour soak, defense dice | `app/Game/Equipment.php` |
| Attacks, hit locations, damage, status dice ticking | `app/Game/Combat.php` |
| Turn based mode rules (who can act, reactions) | `app/Services/EncounterService.php` |
| Routes | `routes/web.php` |
| Pages (Vue) | `resources/js/pages/` |
| Shared Vue components | `resources/js/components/` |
| Theme colours | `resources/css/app.css` (`@theme`) |
| Builder preview maths (mirrors Vdsg.php) | `resources/js/lib/vdsg.js` |

## Rules choices to check

These follow the Rules tab, but a few points were ambiguous:

- Critical failure is a natural d100 above 100 − Luck (Luck 5 → 96–100), so crits and fumbles are
  equally likely.
- Base action points are 6 (the value your NPC sheets use), adjusted by traits like Bruiser.
- The general ability maximum is 10. Phenotypes, traits and mutations raise or lower it.
- Skill ranks give 15/20/30/40/50% and don't stack (only the highest rank counts).
- Origin tag skills that aren't in the Rules tab skill list are mapped where obvious
  (Sneak → Stealth, Observance → Search) and hidden otherwise (Barter).
- Robots and prototype synths can be created, but their parts-based stats aren't automated yet. Abilities
  can be corrected on the sheet (Core abilities → Edit).

Combat (turn based mode):

- **Attack:** d100 under the weapon skill. Ranged skills add the ability die as a bonus die (Long Guns,
  Big Guns, Explosives → Perception; Handguns, Archery, Throw → Dexterity). Melee and Unarmed add the
  Strength die to damage instead. These are in `Combat::ATTACK_ABILITY` if you want to change them.
- **Called shot:** 2d10 penalty dice, and the hit lands on the called location.
- **Defense:** the defender adds one die to the attack roll (their Agility die, or the armour or shield
  die they're wearing). If that pushes it over the attacker's skill, it misses. Critical hits still hit.
- **Hit location** is the ones digit of the d100: 1 head, 2 torso, 3–4 right arm, 5–6 left arm,
  7–8 right leg, 9–0 left leg. Custom anatomies pick one of their locations.
- **Critical hits** double the number of damage dice.
- **Soak:** damage up to the armour's Soak comes off the armour's own HP; the rest goes to the hit
  location. Only the best piece on that location soaks. Shields count for defense dice but not soak.
- **Weapon damage** uses the first damage mode listed (e.g. `1d6e/1d6b` → 1d6); you can edit the dice
  before rolling.
- Status dice tick when a turn starts or ends. Burning and Bleeding damage per turn isn't automatic; use
  Damage on the character.

## Updating an existing install

After pulling new code:

```
composer install
php artisan migrate
npm install
npm run build
```

`php artisan migrate` only adds the new tables and columns; your characters and inventories are kept.
