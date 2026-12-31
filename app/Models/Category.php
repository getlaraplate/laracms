<?php

declare(strict_types=1);

namespace Laraplate\CMS\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Laraplate\CMS\Casts\EntityType;
use Laraplate\CMS\Database\Factories\CategoryFactory;
use Laraplate\CMS\Enums\CMSTables;
use Laraplate\CMS\Helpers\HasMultimedia;
use Laraplate\CMS\Models\Pivot\Categorizable;
use Laraplate\CMS\Models\Pivot\Presettable;
use Laraplate\Core\Contracts\IDynamicEntityTypable;
use Laraplate\Core\Contracts\IPreloadsAppendedRelations;
use Laraplate\Core\Contracts\ProvidesFacetLabelSources;
use Laraplate\Core\Contracts\Taggable;
use Laraplate\Core\Helpers\HasTags;
use Laraplate\Core\Models\Taxonomy;
use Laraplate\Core\Services\Crud\DTOs\FacetLabelSource;
use Override;
use Spatie\EloquentSortable\Sortable;
use Spatie\MediaLibrary\HasMedia as IMediable;

/**
 * @phpstan-use HasMultimedia<Category>
 */
final class Category extends Taxonomy implements IMediable, IPreloadsAppendedRelations, ProvidesFacetLabelSources, Sortable, Taggable
{
    // region Traits
    use HasMultimedia;
    use HasTags;

    public function __construct(array $attributes = [])
    {
        $this->fillable[] = 'logo';
        $this->fillable[] = 'logo_full';
        parent::__construct($attributes);
    }
    // endregion

    #[Override]
    public static function getEntityModelClass(): string
    {
        return Entity::class;
    }

    #[Override]
    public static function getPresettableClass(): string
    {
        return Presettable::class;
    }

    /**
     * Facet label source for the self-referential parent facet: the parent id
     * (`parent_id`) labels from the parent category's locale-scoped translated name.
     *
     * @return array<string, FacetLabelSource>
     */
    #[Override]
    public function facetLabelSources(): array
    {
        return [
            'parent' => new FacetLabelSource(
                relatedClass: self::class,
                foreignKey: 'parent_id',
                translationRelation: 'translations',
                translationColumn: 'name',
            ),
        ];
    }

    /**
     * The contents that belong to the category.
     *
     * @return BelongsToMany<Content, $this, Categorizable, 'pivot'>
     */
    public function contents(): BelongsToMany
    {
        return $this->belongsToMany(Content::class, CMSTables::Categorizables->value, 'taxonomy_id', 'content_id')
            ->using(Categorizable::class)
            ->withTimestamps();
    }

    #[Override]
    protected static function getEntityType(): IDynamicEntityTypable
    {
        return EntityType::Categories;
    }

    protected static function newFactory(): CategoryFactory
    {
        return CategoryFactory::new();
    }
}
