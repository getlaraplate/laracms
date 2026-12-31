<?php

declare(strict_types=1);

namespace Laraplate\CMS\Import\Pipeline;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Laraplate\CMS\Import\Dto\ImportGraphDto;
use Laraplate\CMS\Import\Support\CategoryHierarchySorter;
use Laraplate\CMS\Import\Support\ContributorDefaults;
use Laraplate\CMS\Import\Support\ImportConnectionContext;
use Laraplate\CMS\Import\Support\ImportIdMap;
use Laraplate\CMS\Import\Support\ImportPresetProvisioner;
use Laraplate\CMS\Import\Support\ImportReferenceResolver;
use Laraplate\CMS\Import\Upserters\CategoryUpserter;
use Laraplate\CMS\Import\Upserters\ContentUpserter;
use Laraplate\CMS\Import\Upserters\ContributorUpserter;
use Laraplate\CMS\Import\Upserters\LocationUpserter;
use Laraplate\CMS\Import\Upserters\TagUpserter;
use Laraplate\CMS\Models\Category;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Models\Contributor;
use Laraplate\CMS\Models\Location;
use Laraplate\Core\Cache\Labels\CacheLabelInvalidator;
use Laraplate\Core\Import\Support\ImportFingerprint;
use Laraplate\Core\Models\Tag;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class ImportPipeline
{
    private int $deferral_depth = 0;

    /**
     * The root model of the first graph imported inside a deferral scope, whose connection the flush at its end
     * goes through; null while the scope has imported nothing.
     */
    private ?Model $deferred_flush_owner = null;

    public function __construct(
        private readonly ImportPresetProvisioner $preset_provisioner,
        private readonly CategoryHierarchySorter $category_sorter,
        private readonly CategoryUpserter $category_upserter,
        private readonly ContributorUpserter $contributor_upserter,
        private readonly TagUpserter $tag_upserter,
        private readonly LocationUpserter $location_upserter,
        private readonly ContentUpserter $content_upserter,
        private readonly ContributorDefaults $contributor_defaults,
        private readonly ImportIdMap $id_map,
        private readonly CacheLabelInvalidator $cache_label_invalidator,
        private readonly ImportReferenceResolver $reference_resolver,
    ) {}

    public function import(
        ImportGraphDto $graph,
        ?Model $root_model = null,
        ?OutputInterface $output = null,
    ): int {
        $root_model ??= new Content;
        $context = new ImportConnectionContext($root_model);

        $context->preflight($this->participantModelClasses($graph));
        $this->id_map->beginGraph();

        try {
            $content_id = $context->connection()->transaction(
                fn (): int => $this->importGraph($graph, $context, $output),
            );
            $this->id_map->commitGraph();

            return $content_id;
        } catch (Throwable $exception) {
            // The rollback removed the rows this graph wrote: forget them, and what the defaults and presets cached.
            // What earlier graphs of the run wrote stays.
            $this->id_map->rollbackGraph();
            $this->contributor_defaults->reset();
            $this->preset_provisioner->reset();

            throw $exception;
        } finally {
            if ($this->deferral_depth > 0) {
                $this->deferred_flush_owner ??= $root_model;
            } else {
                $this->flushWrittenTables($root_model);
            }
        }
    }

    /**
     * Runs a whole import with the flush of the written tables held back to its end: one flush for the run instead
     * of one per graph, each of which empties the cached rows of every table an import writes. The labels of the
     * records each graph writes are still flushed with its transaction. The flush runs when the run fails too.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $run
     * @return TResult
     */
    public function deferTableFlush(Closure $run): mixed
    {
        $this->deferral_depth++;

        try {
            return $run();
        } finally {
            $this->deferral_depth--;

            if ($this->deferral_depth === 0 && $this->deferred_flush_owner !== null) {
                $owner = $this->deferred_flush_owner;
                $this->deferred_flush_owner = null;
                $this->flushWrittenTables($owner);
            }
        }
    }

    /**
     * Whether this run already wrote the content with this source identity, for example as the related content of
     * another graph. Answered from the run's memory, without a query; a new run forgets it, and a failed graph
     * forgets only what it wrote itself.
     */
    public function importedInThisRun(string $source_type, int $external_id, ?Model $root_model = null): bool
    {
        $context = new ImportConnectionContext($root_model ?? new Content);

        return $this->id_map->resolve('contents', $external_id, $context->connectionName(), $source_type) !== null;
    }

    public function resetState(): void
    {
        $this->id_map->reset();
        $this->contributor_defaults->reset();
        $this->preset_provisioner->reset();
    }

    /**
     * The import writes through Eloquent, whose model events and relation overrides already flush the labels of each
     * record and pivot it writes. This is a defensive guarantee on top of them: every table a run can write is flushed
     * whole (its table label and every row of it), in a single flush call, after the run, so a write path that ever
     * bypasses the events is still covered. A failed run is flushed too: a flush that was not needed only costs a
     * cache miss.
     */
    private function flushWrittenTables(Model $root_model): void
    {
        $content = new Content;
        $tables = [
            $content->getTable(),
            (new Category)->getTable(),
            (new Contributor)->getTable(),
            (new Tag)->getTable(),
            (new Location)->getTable(),
            $content->categories()->getTable(),
            $content->contributors()->getTable(),
            $content->tags()->getTable(),
            $content->locations()->getTable(),
            $content->related()->getTable(),
        ];

        $this->cache_label_invalidator->flushTables(array_values(array_unique($tables)), $root_model);
    }

    private function importGraph(
        ImportGraphDto $graph,
        ImportConnectionContext $context,
        ?OutputInterface $output = null,
    ): int {
        $this->preset_provisioner->provisionFromGraph($graph, $context);

        foreach ($this->category_sorter->sort($graph->categories) as $category) {
            $this->upsertUnlessWritten(
                'categories',
                $category->externalId,
                $category->sourceType,
                $category,
                $context,
                fn (): int => $this->category_upserter->upsert($category, $context),
            );
        }

        foreach ($graph->contributors as $contributor) {
            $this->upsertUnlessWritten(
                'contributors',
                $contributor->externalId,
                $contributor->sourceType,
                $contributor,
                $context,
                fn (): int => $this->contributor_upserter->upsert($contributor, $context),
            );
        }

        foreach ($graph->tags as $tag) {
            $this->upsertUnlessWritten(
                'tags',
                $tag->externalId,
                $tag->sourceType,
                $tag,
                $context,
                fn (): int => $this->tag_upserter->upsert($tag, $context),
            );
        }

        $location_ids = [];

        foreach ($graph->locations as $location) {
            $location_ids[] = $this->location_upserter->upsert($location, $context);
        }

        $category_ids = $this->id_map->resolveMany(
            'categories',
            $graph->content->categoryExternalIds,
            $context->connectionName(),
            $graph->content->sourceType,
        );
        $contributor_ids = $this->id_map->resolveMany(
            'contributors',
            $graph->content->contributorExternalIds,
            $context->connectionName(),
            $graph->content->sourceType,
        );

        if ($contributor_ids === []) {
            $contributor_ids = [$this->contributor_defaults->resolveContributorId($context)];
        }

        $tag_ids = $this->id_map->resolveMany(
            'tags',
            $graph->content->tagExternalIds,
            $context->connectionName(),
            $graph->content->sourceType,
        );

        foreach ($graph->relatedGraphs as $related_graph) {
            // A related content imported before is only linked. The parent carries a partial copy of it, and writing
            // that would overwrite the record's own import and any local edit, and refresh its registry row so the
            // edit could no longer be seen. Its own listing entry decides whether it is written again.
            if ($this->isRegistered($related_graph, $context)) {
                continue;
            }

            $this->importGraph($related_graph, $context, $output);
        }

        return $this->content_upserter->upsert(
            $graph->content,
            $category_ids,
            $contributor_ids,
            $tag_ids,
            $location_ids,
            $context,
            $output,
        );
    }

    private function isRegistered(ImportGraphDto $graph, ImportConnectionContext $context): bool
    {
        return $this->reference_resolver->resolve(
            'contents',
            Content::class,
            $graph->content->externalId,
            $graph->content->sourceType,
            $context,
        ) !== null;
    }

    /**
     * The source repeats the same categories, contributors and tags on most articles,
     * and writing an unchanged one again costs a dozen queries. An entity already
     * written in this run with the same payload is left alone: its local id is in the
     * run's id map, and a rolled-back graph clears that map with {@see resetState()}.
     *
     * @param  Closure(): int  $upsert
     */
    private function upsertUnlessWritten(
        string $entity,
        int $external_id,
        string $source_type,
        object $dto,
        ImportConnectionContext $context,
        Closure $upsert,
    ): void {
        $fingerprint = ImportFingerprint::of($dto);

        if ($fingerprint === null) {
            $upsert();

            return;
        }

        if ($this->id_map->isUpserted($entity, $external_id, $context->connectionName(), $source_type, $fingerprint)) {
            return;
        }

        $upsert();
        $this->id_map->markUpserted($entity, $external_id, $context->connectionName(), $source_type, $fingerprint);
    }

    /**
     * @return list<class-string<Model>>
     */
    private function participantModelClasses(ImportGraphDto $graph): array
    {
        $classes = [
            ...$this->preset_provisioner->participantModelClasses(),
            ...$this->content_upserter->participantModelClasses(),
            ...$this->contributor_upserter->participantModelClasses(),
            ...($graph->categories === [] ? [] : $this->category_upserter->participantModelClasses()),
            ...($graph->contributors === [] ? [] : $this->contributor_upserter->participantModelClasses()),
            ...($graph->tags === [] ? [] : $this->tag_upserter->participantModelClasses()),
            ...($graph->locations === [] ? [] : $this->location_upserter->participantModelClasses()),
        ];

        foreach ($graph->relatedGraphs as $related_graph) {
            $classes = [...$classes, ...$this->participantModelClasses($related_graph)];
        }

        return array_values(array_unique($classes));
    }
}
