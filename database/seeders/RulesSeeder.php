<?php

namespace Database\Seeders;

use App\Models\GameTrait;
use App\Models\Item;
use App\Models\Mutation;
use App\Models\Origin;
use App\Models\Perk;
use App\Models\Phenotype;
use App\Models\Skill;
use App\Models\StatBlock;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Loads the rules data exported from the VDSG spreadsheet (database/data/*.json).
 * Safe to run again after updating the JSON: rows are matched by name and updated.
 */
class RulesSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            foreach ($this->data('skills') as $s) {
                Skill::updateOrCreate(['name' => $s['name']], $s);
            }
            foreach ($this->data('phenotypes') as $p) {
                Phenotype::updateOrCreate(['key' => $p['key']], $p);
            }
            foreach ($this->data('origins') as $o) {
                Origin::updateOrCreate(['name' => $o['name']], $o);
            }
            foreach ($this->data('traits') as $t) {
                GameTrait::updateOrCreate(['name' => $t['name']], $t);
            }
            foreach ($this->data('perks') as $p) {
                Perk::updateOrCreate(['name' => $p['name'], 'tree' => $p['tree']], $p);
            }
            foreach ($this->data('mutations') as $m) {
                Mutation::updateOrCreate(['name' => $m['name']], $m);
            }
            foreach ($this->data('items') as $i) {
                Item::updateOrCreate(['category' => $i['category'], 'name' => $i['name']], $i);
            }
            // NPC and creature stat blocks from the Overseer's Handbook (tools/extract_handbook.py)
            if (file_exists(database_path('data/npcs.json'))) {
                foreach ($this->data('npcs') as $n) {
                    StatBlock::updateOrCreate(['category' => $n['category'], 'name' => $n['name']], $n);
                }
            }
        });
    }

    private function data(string $name): array
    {
        return json_decode(file_get_contents(database_path("data/{$name}.json")), true, flags: JSON_THROW_ON_ERROR);
    }
}
