<?php

use App\Http\Controllers\AdjustController;
use App\Http\Controllers\AttackController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\BuilderController;
use App\Http\Controllers\CharacterController;
use App\Http\Controllers\CharacterItemController;
use App\Http\Controllers\CharacterPerkController;
use App\Http\Controllers\CompendiumController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DiceController;
use App\Http\Controllers\EncounterBuilderController;
use App\Http\Controllers\EncounterController;
use App\Http\Controllers\InviteController;
use App\Http\Controllers\ItemTransferController;
use App\Http\Controllers\PartyCharacterController;
use App\Http\Controllers\PartyController;
use App\Http\Controllers\PhenotypeFeatureController;
use App\Http\Controllers\PlayerController;
use App\Http\Controllers\StatusEffectController;
use App\Http\Controllers\TurnController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']); // limited per email + IP inside
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])->middleware('throttle:password-email')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])->middleware('throttle:password-reset')->name('password.update');
    Route::get('/two-factor-challenge', [TwoFactorController::class, 'challenge'])->name('two-factor.challenge');
    Route::post('/two-factor-challenge', [TwoFactorController::class, 'verify'])->middleware('throttle:two-factor');
});

Route::middleware(['auth', 'two-factor', 'game-throttle'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // account security: two-factor authentication
    Route::get('/account/security', [TwoFactorController::class, 'show'])->name('account.security');
    Route::post('/account/security/two-factor', [TwoFactorController::class, 'start'])->name('account.security.start');
    Route::post('/account/security/two-factor/confirm', [TwoFactorController::class, 'confirm'])->name('account.security.confirm');
    Route::post('/account/security/recovery-codes', [TwoFactorController::class, 'regenerate'])->name('account.security.recovery');
    Route::delete('/account/security/two-factor', [TwoFactorController::class, 'disable'])->name('account.security.disable');

    Route::get('/', DashboardController::class)->name('dashboard');

    // characters & builder
    Route::resource('characters', CharacterController::class)->except(['edit']);
    Route::post('/characters/{character}/rest', [CharacterController::class, 'rest'])->name('characters.rest');
    Route::get('/builder/random-mutation', [BuilderController::class, 'randomMutation'])->name('builder.random-mutation');

    Route::post('/characters/{character}/adjust', AdjustController::class)->name('characters.adjust');
    Route::post('/characters/{character}/perks', [CharacterPerkController::class, 'store'])->name('characters.perks.store');
    Route::delete('/characters/{character}/perks/{perk}', [CharacterPerkController::class, 'destroy'])->name('characters.perks.destroy');
    Route::post('/characters/{character}/perks/{perk}/favourite', [CharacterPerkController::class, 'favourite'])->name('characters.perks.favourite');
    Route::post('/characters/{character}/level-up', [CharacterController::class, 'levelUp'])->name('characters.level-up');
    Route::post('/characters/{character}/reset-level', [CharacterController::class, 'resetLevel'])->name('characters.reset-level');
    Route::post('/characters/{character}/growth-check', [PhenotypeFeatureController::class, 'growth'])->name('characters.growth');
    Route::post('/characters/{character}/stress-check', [PhenotypeFeatureController::class, 'stress'])->name('characters.stress');
    Route::post('/characters/{character}/effects', [StatusEffectController::class, 'store'])->name('effects.store');
    Route::patch('/effects/{statusEffect}', [StatusEffectController::class, 'update'])->name('effects.update');
    Route::delete('/effects/{statusEffect}', [StatusEffectController::class, 'destroy'])->name('effects.destroy');

    // parties & party dashboard
    Route::get('/parties', [PartyController::class, 'index'])->name('parties.index');
    Route::get('/parties/{party}', [PartyController::class, 'show'])->name('parties.show');
    Route::post('/parties/{party}/respond', [PartyController::class, 'respond'])->name('parties.respond');
    Route::delete('/parties/{party}/members/{member}', [PartyController::class, 'removeMember'])->name('parties.members.remove');
    Route::post('/parties/{party}/characters', [PartyCharacterController::class, 'attach'])->name('parties.characters.attach');
    Route::delete('/parties/{party}/characters/{character}', [PartyCharacterController::class, 'detach'])->name('parties.characters.detach');
    Route::post('/parties/{party}/entities', [PartyCharacterController::class, 'store'])->name('parties.entities.store');

    // turn based mode
    Route::get('/encounters/{encounter}', [EncounterController::class, 'show'])->name('encounters.show');
    Route::post('/encounters/{encounter}/interact', [EncounterController::class, 'interact'])->name('encounters.interact');
    Route::post('/encounters/{encounter}/attacks', [AttackController::class, 'store'])->name('attacks.store');
    Route::patch('/attacks/{attack}', [AttackController::class, 'update'])->name('attacks.update');
    Route::post('/attacks/{attack}/roll', [AttackController::class, 'roll'])->name('attacks.roll');
    Route::post('/attacks/{attack}/cancel', [AttackController::class, 'cancel'])->name('attacks.cancel');
    Route::post('/attacks/{attack}/confirm', [AttackController::class, 'confirm'])->name('attacks.confirm');
    Route::post('/attacks/{attack}/deny', [AttackController::class, 'deny'])->name('attacks.deny');
    Route::post('/encounters/{encounter}/pick', [EncounterController::class, 'pick'])->name('encounters.pick');
    Route::post('/encounters/{encounter}/end-turn', [EncounterController::class, 'endTurn'])->name('encounters.end-turn');
    Route::post('/combatants/{combatant}/bonus', [EncounterController::class, 'bonus'])->name('combatants.bonus');
    Route::post('/combatants/{combatant}/act', [TurnController::class, 'act'])->name('combatants.act');
    Route::post('/contests/{contest}/respond', [TurnController::class, 'respond'])->name('contests.respond');

    // inventory
    Route::get('/items/search', [CharacterItemController::class, 'search'])->name('items.search');
    Route::post('/characters/{character}/items', [CharacterItemController::class, 'store'])->name('character-items.store');
    Route::patch('/character-items/{characterItem}', [CharacterItemController::class, 'update'])->name('character-items.update');
    Route::delete('/character-items/{characterItem}', [CharacterItemController::class, 'destroy'])->name('character-items.destroy');

    // sending items between sheets
    Route::get('/transfers', [ItemTransferController::class, 'index'])->name('transfers.index');
    Route::post('/character-items/{characterItem}/send', [ItemTransferController::class, 'store'])->name('transfers.store');
    Route::post('/transfers/{transfer}/accept', [ItemTransferController::class, 'accept'])->name('transfers.accept');
    Route::post('/transfers/{transfer}/decline', [ItemTransferController::class, 'decline'])->name('transfers.decline');
    Route::post('/transfers/{transfer}/cancel', [ItemTransferController::class, 'cancel'])->name('transfers.cancel');

    // dice
    Route::get('/dice', [DiceController::class, 'index'])->name('dice.index');
    Route::post('/dice', [DiceController::class, 'store'])->name('dice.store');

    // rules reference
    Route::get('/compendium', CompendiumController::class)->name('compendium');

    // game master
    Route::middleware('gm')->group(function () {
        Route::get('/players', [PlayerController::class, 'index'])->name('players.index');
        Route::post('/invites', [InviteController::class, 'store'])->name('invites.store');
        Route::delete('/invites/{invite}', [InviteController::class, 'destroy'])->name('invites.destroy');
        Route::patch('/players/{user}', [PlayerController::class, 'update'])->name('players.update');

        // the Overseer runs parties and turn based mode (each action also checks she runs that party)
        Route::post('/parties', [PartyController::class, 'store'])->name('parties.store');
        Route::patch('/parties/{party}', [PartyController::class, 'update'])->name('parties.update');
        Route::delete('/parties/{party}', [PartyController::class, 'destroy'])->name('parties.destroy');
        Route::post('/parties/{party}/invite', [PartyController::class, 'invite'])->name('parties.invite');
        Route::post('/parties/{party}/encounters', [EncounterController::class, 'store'])->name('encounters.store');

        // encounter builder
        Route::get('/encounter-builder', [EncounterBuilderController::class, 'index'])->name('builder.index');
        Route::post('/encounter-builder', [EncounterBuilderController::class, 'store'])->name('builder.store');
        Route::get('/encounter-builder/{encounter}', [EncounterBuilderController::class, 'show'])->name('builder.show');
        Route::patch('/encounter-builder/{encounter}', [EncounterBuilderController::class, 'update'])->name('builder.update');
        Route::delete('/encounter-builder/{encounter}', [EncounterBuilderController::class, 'destroy'])->name('builder.destroy');
        Route::post('/encounter-builder/{encounter}/stat-blocks', [EncounterBuilderController::class, 'addStatBlock'])->name('builder.stat-blocks');
        Route::post('/encounter-builder/{encounter}/quick', [EncounterBuilderController::class, 'addQuick'])->name('builder.quick');
        Route::post('/encounter-builder/{encounter}/characters', [EncounterBuilderController::class, 'addCharacter'])->name('builder.characters');
        Route::post('/encounter-builder/{encounter}/start', [EncounterBuilderController::class, 'start'])->name('builder.start');
        Route::post('/encounter-builder/{encounter}/save', [EncounterBuilderController::class, 'save'])->name('builder.save');
        Route::post('/encounter-builder/{encounter}/resume', [EncounterBuilderController::class, 'resume'])->name('builder.resume');
        Route::post('/encounter-builder/{encounter}/reset', [EncounterBuilderController::class, 'reset'])->name('builder.reset');
        Route::patch('/encounter-builder/combatants/{combatant}', [EncounterBuilderController::class, 'updateCombatant'])->name('builder.combatants.update');
        Route::post('/encounter-builder/combatants/{combatant}/duplicate', [EncounterBuilderController::class, 'duplicate'])->name('builder.combatants.duplicate');
        Route::post('/encounter-builder/combatants/{combatant}/loot', [EncounterBuilderController::class, 'loot'])->name('builder.combatants.loot');
        Route::delete('/encounter-builder/combatants/{combatant}', [EncounterBuilderController::class, 'removeCombatant'])->name('builder.combatants.destroy');
        Route::patch('/encounters/{encounter}', [EncounterController::class, 'update'])->name('encounters.update');
        Route::post('/encounters/{encounter}/combatants', [EncounterController::class, 'addCombatants'])->name('encounters.combatants.store');
        Route::patch('/combatants/{combatant}', [EncounterController::class, 'updateCombatant'])->name('combatants.update');
        Route::delete('/combatants/{combatant}', [EncounterController::class, 'removeCombatant'])->name('combatants.destroy');
    });
});
