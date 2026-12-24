<?php

declare(strict_types=1);

namespace Laraplate\CMS\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Collection;
use Laraplate\CMS\Models\Content;
use Laraplate\Core\Authorization\RetrievedSelectGuard;
use Laraplate\Core\Search\Jobs\CommonSearchJob;

/**
 * Re-sends to the search engine every content carrying a tag, because the tag names are part of the content's
 * search document (`tag_names`) and a change of a tag translation never touches the content row.
 *
 * Runs on the search indexing queue, one at a time per tag: renaming a tag in several locales queues one job, not
 * one per locale. It reads only the keys of the contents, one chunk at a time as bare rows, and fans them out into
 * {@see ReindexTaggedContentsRangeJob}s sized as Scout's own `searchable()` chunk, so a tag carried by many
 * contents is never loaded at once nor walked by a single job.
 */
final class ReindexTaggedContentsJob extends CommonSearchJob implements ShouldBeUniqueUntilProcessing
{
    /**
     * Seconds the uniqueness lock lasts, so a lost worker cannot block the tag's reindex forever.
     */
    public int $uniqueFor = 3600;

    public function __construct(public readonly int $tagId)
    {
        parent::__construct();
    }

    public function uniqueId(): string
    {
        return (string) $this->tagId;
    }

    /**
     * The keys are read as the range jobs read the contents, so the ranges cover exactly the tagged contents.
     */
    public function handle(): void
    {
        RetrievedSelectGuard::forSystemRead(function (): void {
            $content = new Content();
            $key = $content->qualifyColumn($content->getKeyName());

            ReindexTaggedContentsRangeJob::taggedContentsQuery($this->tagId)
                ->toBase()
                ->select($key)
                ->chunkById($this->chunkSize(), function (Collection $rows): void {
                    $keys = $rows->map(static fn (object $row): int => (int) $row->id);

                    $range = new ReindexTaggedContentsRangeJob($this->tagId, (int) $keys->first(), (int) $keys->last());

                    if ($this->connection !== null) {
                        $range->onConnection($this->connection);
                    }

                    dispatch($range);
                }, $key, 'id');
        });
    }

    /**
     * The chunk Scout's own `searchable()` reads a query with.
     */
    private function chunkSize(): int
    {
        $chunk = config('scout.chunk.searchable', 500);

        return is_numeric($chunk) && (int) $chunk > 0 ? (int) $chunk : 500;
    }
}
