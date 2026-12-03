<?php

use App\Platform\Modules\Generator\ModuleDefinition;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Modules\Generator\ModuleWriter;
use Illuminate\Database\Migrations\Migration;

/**
 * VB-6d-2 test fixture: the tables of a code module made from
 * tests/Fixtures/blueprints/move-desk.json, exactly as make:erp-module
 * writes them (the generator's own migration is run), so moving a no-code
 * app's records into its module is tested against the real shape.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->generated()->up();
    }

    public function down(): void
    {
        $this->generated()->down();
    }

    private function generated(): Migration
    {
        $data = json_decode((string) file_get_contents(base_path('tests/Fixtures/blueprints/move-desk.json')), true);
        $definition = ModuleDefinition::fromArray($data, app(ModuleGenerator::class)->icons(), []);
        foreach ((new ModuleWriter($definition))->files() as $path => $content) {
            if (str_contains($path, 'database/migrations/tenant/')) {
                $file = storage_path('framework/testing/move-desk-module-migration.php');
                if (! is_dir(dirname($file))) {
                    mkdir(dirname($file), 0775, true);
                }
                file_put_contents($file, $content);

                return require $file;
            }
        }

        throw new RuntimeException('The generator wrote no tenant migration for move_desk.');
    }
};
