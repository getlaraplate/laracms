<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\CMS\Enums\CMSTables;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Helpers\MigrateUtils;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $table_name = CMSTables::Categorizables->value;
        Schema::create($table_name, static function (Blueprint $table) use ($table_name): void {
            // $table->id();
            $table->unsignedBigInteger('content_id')->nullable(false)->comment('The content that the categorizable belongs to');
            $table->unsignedBigInteger('taxonomy_id')->nullable(false)->comment('The category that the categorizable belongs to');
            MigrateUtils::timestamps($table);

            $table->primary(['content_id', 'taxonomy_id']);
            $table->foreign(['content_id'], "{$table_name}_content_FK")
                ->references(['id'])
                ->on(CMSTables::Contents->value)
                ->cascadeOnDelete();
            $table->foreign(['taxonomy_id'], "{$table_name}_taxonomy_FK")
                ->references(['id'])
                ->on(CoreTables::Taxonomies->value)
                ->cascadeOnDelete();
            MigrateUtils::prefixIndex($table, 'taxonomy_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists(CMSTables::Categorizables->value);
    }
};
