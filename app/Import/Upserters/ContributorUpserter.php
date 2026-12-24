<?php

declare(strict_types=1);

namespace Laraplate\CMS\Import\Upserters;

use Laraplate\CMS\Import\Dto\ImportContributorDto;
use Laraplate\CMS\Import\Support\ContributorMatcher;
use Laraplate\CMS\Import\Support\EntityPresetResolver;
use Laraplate\CMS\Import\Support\ExternalReferenceLocator;
use Laraplate\CMS\Import\Support\ImportConnectionContext;
use Laraplate\CMS\Import\Support\ImportReferenceResolver;
use Laraplate\CMS\Models\Contributor;
use Laraplate\Core\Import\Support\ImportFingerprint;

final class ContributorUpserter
{
    public function __construct(
        private readonly EntityPresetResolver $entity_preset_resolver,
        private readonly ExternalReferenceLocator $locator,
        private readonly ImportReferenceResolver $reference_resolver,
        private readonly ContributorMatcher $contributor_matcher,
        private readonly string $locale,
    ) {}

    /**
     * @return list<class-string<\Illuminate\Database\Eloquent\Model>>
     */
    public function participantModelClasses(): array
    {
        return [Contributor::class, \Laraplate\CMS\Models\Translations\ContributorTranslation::class, \Laraplate\Core\Models\RecordOrigin::class];
    }

    public function upsert(ImportContributorDto $dto, ?ImportConnectionContext $context = null): int
    {
        $context ??= new ImportConnectionContext(new Contributor);
        $contributor_model = $context->model(Contributor::class);
        $origin_id = $this->reference_resolver->resolve(
            'contributors',
            Contributor::class,
            $dto->externalId,
            $dto->sourceType,
            $context,
        );

        $existing_id = $this->contributor_matcher->resolveImportTarget(
            $dto->slug,
            $dto->name,
            $origin_id,
            $context,
        );

        $entity_id = $this->entity_preset_resolver->entityId($dto->entityName, $context, $dto->preferredEntityName);
        $presettable = $this->entity_preset_resolver->presettable($dto->entityName, $dto->presetName, $context, $dto->preferredEntityName);
        $presettable_id = (int) $presettable->id;

        if ($existing_id !== null) {
            $contributor = $contributor_model->newQueryWithoutScopes()->without('presettable')->whereKey($existing_id)->firstOrFail();

            // An existing contributor keeps its own preset version; only the one
            // the resolver already holds can be reused without a query. It is set
            // before any attribute, which would otherwise load it to tell dynamic
            // fields apart.
            if ($presettable_id === (int) $contributor->presettable_id) {
                $contributor->setRelation('presettable', $presettable);
            }
        } else {
            $contributor = $contributor_model->newInstance();
            $contributor->setRelation('presettable', $presettable);
            $contributor->fill([
                'entity_id' => $entity_id,
                'presettable_id' => $presettable_id,
                'name' => $dto->name,
            ]);
        }

        // A record that reappears in the source must be revived before it can be
        // updated: soft-deleted models reject updates ("Cannot update a softdeleted
        // model"). reviveInMemory() lets the save() below persist the restoration in
        // a single write. If the source still marks it deleted, it is re-deleted below.
        if ($contributor->exists && $contributor->trashed()) {
            $contributor->reviveInMemory();
        }

        $contributor->name = $dto->name;
        $contributor->shared_components = $dto->sharedComponents;
        $contributor->save();

        if ($dto->slug !== null && $dto->slug !== '') {
            $contributor->setTranslation($this->locale, [
                'slug' => $dto->slug,
                'components' => $dto->components,
            ]);
            $contributor->save();
        }

        if ($dto->deletedAt !== null && ! $contributor->trashed()) {
            $contributor->delete();
        }

        $contributor_id = (int) $contributor->id;
        $this->reference_resolver->remember('contributors', $dto->externalId, $contributor_id, $dto->sourceType, $context);

        $this->locator->register(
            $contributor,
            $dto->sourceType,
            $dto->externalId,
            $dto->originLabel,
            $dto->originUrl,
            ImportFingerprint::of($dto),
            $dto->updatedAt,
        );

        return $contributor_id;
    }
}
