<?php

declare(strict_types=1);

namespace Laraplate\CMS\Import\Upserters;

use Laraplate\CMS\Import\Dto\ImportCategoryDto;
use Laraplate\CMS\Import\Support\EntityPresetResolver;
use Laraplate\CMS\Import\Support\ExternalReferenceLocator;
use Laraplate\CMS\Import\Support\ImportConnectionContext;
use Laraplate\CMS\Import\Support\ImportReferenceResolver;
use Laraplate\CMS\Models\Category;
use Laraplate\Core\Import\Support\ImportFingerprint;

final class CategoryUpserter
{
    public function __construct(
        private readonly EntityPresetResolver $entity_preset_resolver,
        private readonly ExternalReferenceLocator $locator,
        private readonly ImportReferenceResolver $reference_resolver,
        private readonly string $locale,
    ) {}

    /**
     * @return list<class-string<\Illuminate\Database\Eloquent\Model>>
     */
    public function participantModelClasses(): array
    {
        return [Category::class, \Laraplate\Core\Models\Translations\TaxonomyTranslation::class, \Laraplate\Core\Models\RecordOrigin::class];
    }

    public function upsert(ImportCategoryDto $dto, ?ImportConnectionContext $context = null): int
    {
        $context ??= new ImportConnectionContext(new Category);
        $category_model = $context->model(Category::class);
        $existing_id = $this->reference_resolver->resolve(
            'categories',
            Category::class,
            $dto->externalId,
            $dto->sourceType,
            $context,
        );

        $entity_id = $this->entity_preset_resolver->entityId($dto->entityName, $context, $dto->preferredEntityName);
        $presettable = $this->entity_preset_resolver->presettable($dto->entityName, $dto->presetName, $context, $dto->preferredEntityName);
        $presettable_id = (int) $presettable->id;
        $parent_id = $dto->parentExternalId !== null
            ? $this->reference_resolver->resolve(
                'categories',
                Category::class,
                $dto->parentExternalId,
                $dto->sourceType,
                $context,
            )
            : null;

        if ($existing_id !== null) {
            $category = $category_model->newQueryWithoutScopes()->without('presettable')->whereKey($existing_id)->firstOrFail();

            // An existing category keeps its own preset version; only the one
            // the resolver already holds can be reused without a query. It is
            // set before any attribute, which would otherwise load it to tell
            // dynamic fields apart.
            if ($presettable_id === (int) $category->presettable_id) {
                $category->setRelation('presettable', $presettable);
            }

            $category->parent_id = $parent_id;
        } else {
            $category = $category_model->newInstance();
            $category->setRelation('presettable', $presettable);
            $category->fill([
                'entity_id' => $entity_id,
                'presettable_id' => $presettable_id,
                'parent_id' => $parent_id,
            ]);
        }

        // A record that reappears in the source must be revived before it can be
        // updated: soft-deleted models reject updates ("Cannot update a softdeleted
        // model"). reviveInMemory() lets the save() below persist the restoration in
        // a single write. If the source still marks it deleted, it is re-deleted below.
        if ($category->exists && $category->trashed()) {
            $category->reviveInMemory();
        }

        $category->is_active = $dto->isActive;

        // The source owns the position when it has one; otherwise the category keeps its own, and a new one
        // goes last.
        if ($dto->orderColumn !== null) {
            $category->order_column = $dto->orderColumn;
            $category->keepPositionWhenCreating();
        }

        $category->shared_components = $dto->sharedComponents;
        $category->save();

        $category->setTranslation($this->locale, [
            'name' => $dto->name,
            'slug' => $dto->slug,
            'components' => $dto->components,
        ]);
        $category->save();

        if ($dto->deletedAt !== null && ! $category->trashed()) {
            $category->delete();
        }

        $category_id = (int) $category->id;
        $this->reference_resolver->remember('categories', $dto->externalId, $category_id, $dto->sourceType, $context);

        $this->locator->register(
            $category,
            $dto->sourceType,
            $dto->externalId,
            $dto->originLabel,
            $dto->originUrl,
            ImportFingerprint::of($dto),
            $dto->updatedAt,
        );

        return $category_id;
    }
}
