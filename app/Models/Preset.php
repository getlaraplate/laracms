<?php

declare(strict_types=1);

namespace Laraplate\CMS\Models;

use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Laraplate\CMS\Casts\EntityType;
use Laraplate\CMS\Models\Pivot\Presettable;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Models\Preset as CorePreset;
use Override;

/**
 * CMS preset model; behaviour lives in Core — this class exists for the CMS namespace and Filament resources.
 */
final class Preset extends CorePreset
{
    /**
     * @return HasManyThrough<Content, Presettable, $this>
     */
    public function contents(): HasManyThrough
    {
        return $this->hasManyThrough(
            Content::class,
            Presettable::class,
            'preset_id',      // foreign key on presettables pointing to presets
            'presettable_id', // foreign key on contents pointing to presettables
        );
    }

    /**
     * Migrate all contents to the latest presettable version.
     * This reassigns every content's presettable_id to the current active version.
     */
    public function migrateContentsToLastVersion(): void
    {
        $this->migrateRelatedModelsToLastVersion();
    }

    #[Override]
    protected static function getRelatedModelClass(): string
    {
        return Content::class;
    }

    #[Override]
    protected function newBaseQueryBuilder(): Builder
    {
        return parent::newBaseQueryBuilder()->whereExists(function (Builder $query): void {
            $entities_table = CoreTables::Entities->value;
            $query->select(DB::raw('1'))
                ->from($entities_table)
                ->whereColumn("{$entities_table}.id", CoreTables::Presets->value . '.entity_id')
                ->whereIn("{$entities_table}.type", EntityType::values());
        });
    }
}
