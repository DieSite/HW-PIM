<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Create the `voorraad_brinker` attribute: Brinker's free stock of a
     * variant, written nightly by App\Services\BrinkerVoorraadSync. It counts
     * as supplier stock, like `voorraad_eurogros`, which it mirrors so it shows
     * up next to it in every attribute group.
     */
    public function up(): void
    {
        if (DB::table('attributes')->where('code', 'voorraad_brinker')->exists()) {
            return;
        }

        $sibling = DB::table('attributes')->where('code', 'voorraad_eurogros')->first();

        if (! $sibling) {
            /**
             * The stock attributes only exist on installed instances (they
             * are not part of the installer seed). The sync reads and writes
             * the product `values` JSON rather than this attribute row, so
             * skipping keeps a fresh install working.
             */
            return;
        }

        $now = now();

        $attributeId = DB::table('attributes')->insertGetId([
            'code'              => 'voorraad_brinker',
            'type'              => $sibling->type,
            'visible_on'        => $sibling->visible_on,
            'swatch_type'       => $sibling->swatch_type,
            'validation'        => $sibling->validation,
            'regex_pattern'     => $sibling->regex_pattern,
            'position'          => $sibling->position,
            'is_required'       => 0,
            'is_unique'         => 0,
            'value_per_locale'  => 0,
            'value_per_channel' => 0,
            'default_value'     => null,
            'enable_wysiwyg'    => 0,
            'usable_in_grid'    => $sibling->usable_in_grid,
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        DB::table('attribute_translations')->insert([
            ['attribute_id' => $attributeId, 'locale' => 'en_US', 'name' => 'Voorraad Brinker'],
            ['attribute_id' => $attributeId, 'locale' => 'nl_NL', 'name' => 'Voorraad Brinker'],
        ]);

        $mappings = DB::table('attribute_group_mappings')
            ->where('attribute_id', $sibling->id)
            ->get();

        foreach ($mappings as $mapping) {
            DB::table('attribute_group_mappings')->insert([
                'attribute_id'              => $attributeId,
                'attribute_family_group_id' => $mapping->attribute_family_group_id,
                'position'                  => ($mapping->position ?? 0) + 1,
            ]);
        }
    }

    public function down(): void
    {
        $attributeId = DB::table('attributes')->where('code', 'voorraad_brinker')->value('id');

        if (! $attributeId) {
            return;
        }

        DB::table('attribute_group_mappings')->where('attribute_id', $attributeId)->delete();
        DB::table('attribute_translations')->where('attribute_id', $attributeId)->delete();
        DB::table('attributes')->where('id', $attributeId)->delete();
    }
};
