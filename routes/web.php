<?php

use App\Http\Controllers\AdjustController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\BuilderController;
use App\Http\Controllers\CharacterController;
use App\Http\Controllers\CharacterItemController;
use App\Http\Controllers\CompendiumController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DiceController;
use App\Http\Controllers\EncounterController;
use App\Http\Controllers\ItemTransferController;
use App\Http\Controllers\PartyCharacterController;
use App\Http\Controllers\PartyController;
use App\Http\Controllers\PlayerController;
use App\Http\Controllers\StatusEffectController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register']);
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/', DashboardController::class)->name('dashboard');

    // characters & builder
    Route::resource('characters', CharacterController::class)->except(['edit']);
    Route::post('/characters/{character}/rest', [CharacterController::class, 'rest'])->name('characters.rest');
    Route::get('/builder/random-mutation', [BuilderController::class, 'randomMutation'])->name('builder.random-mutation');

    Route::post('/characters/{character}/adjust', AdjustController::class)->name('characters.adjust');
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
    Route::post('/encounter-actions/{encounterAction}/react', [EncounterController::class, 'react'])->name('encounters.react');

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
        Route::patch('/players/{user}', [PlayerController::class, 'update'])->name('players.update');

        // the Overseer runs parties and turn based mode (each action also checks she runs that party)
        Route::post('/parties', [PartyController::class, 'store'])->name('parties.store');
        Route::patch('/parties/{party}', [PartyController::class, 'update'])->name('parties.update');
        Route::delete('/parties/{party}', [PartyController::class, 'destroy'])->name('parties.destroy');
        Route::post('/parties/{party}/invite', [PartyController::class, 'invite'])->name('parties.invite');
        Route::post('/parties/{party}/encounters', [EncounterController::class, 'store'])->name('encounters.store');
        Route::patch('/encounters/{encounter}', [EncounterController::class, 'update'])->name('encounters.update');
        Route::post('/encounters/{encounter}/combatants', [EncounterController::class, 'addCombatants'])->name('encounters.combatants.store');
        Route::patch('/combatants/{combatant}', [EncounterController::class, 'updateCombatant'])->name('combatants.update');
        Route::delete('/combatants/{combatant}', [EncounterController::class, 'removeCombatant'])->name('combatants.destroy');
    });
});
