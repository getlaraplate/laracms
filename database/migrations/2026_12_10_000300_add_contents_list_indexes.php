<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\CMS\Enums\CMSTables;

/**
 * The tag translation lookup by (locale, slug) is already served by the live unique index
 * `cms_tags_translations_locale_slug_UN` created with the table, so it is not repeated here.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ($this->indexes() as $name => $definition) {
            if (Schema::hasIndex($definition['table'], $name)) {
                continue;
            }

            Schema::table($definition['table'], static function (Blueprint $table) use ($definition, $name): void {
                $table->index($definition['columns'], $name);
            });
        }
    }

    public function down(): void
    {
        foreach ($this->indexes() as $name => $definition) {
            if (! Schema::hasIndex($definition['table'], $name)) {
                continue;
            }

            Schema::table($definition['table'], static function (Blueprint $table) use ($name): void {
                $table->dropIndex($name);
            });
        }
    }

    /**
     * @return array<string, array{table: string, columns: list<string>}> index name => definition
     */
    private function indexes(): array
    {
        return [
            'cms_contents_created_at_id_idx' => [
                'table' => CMSTables::Contents->value,
                'columns' => ['created_at', 'id'],
            ],
        ];
    }
};
