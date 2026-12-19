<?php

declare(strict_types=1);

namespace Laraplate\CMS\Jobs;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Scopes\HidesExtendedContent;
use Laraplate\Core\Authorization\RetrievedSelectGuard;
use Laraplate\Core\Overrides\LocaleScope;
use Laraplate\Core\Search\Jobs\CommonSearchJob;

/**
 * Re-sends to the search engine the contents carrying a tag whose key lies in a closed range.
 * {@see ReindexTaggedContentsJob} fans the contents of a tag out into these, so no single job walks a tag carried
 * by thousands of contents under the queue timeout. Mirrors Core's `ReindexSearchRangeJob`, with the tag constraint
 * kept as data (the tag id) because a closure does not survive serialization in a queued job.
 */
final class ReindexTaggedContentsRangeJob extends CommonSearchJob
{
    public function __construct(
        public readonly int $tagId,
        public readonly int $fromKey,
        public readonly int $toKey,
    ) {
        parent::__construct();
    }

    /**
     * The contents carrying the tag, read past the locale and the extended-content scopes: the document of a
     * content with no translation in the worker's locale, or of an extended content, carries the tag names as well.
     * Trashed contents are not indexed and stay out.
     *
     * @return Builder<Content>
     */
    public static function taggedContentsQuery(int $tagId): Builder
    {
        return Content::query()
            ->withoutGlobalScope(LocaleScope::class)
            ->withoutGlobalScope(HidesExtendedContent::class)
            ->whereHas('tagsAcrossLocales', static function (Builder $query) use ($tagId): void {
                $query->whereKey($tagId);
            });
    }

    /**
     * The read is a system read: the document is built from the content and its relations, none of which reaches
     * a caller, and search results are filtered again when served.
     */
    public function handle(): void
    {
        RetrievedSelectGuard::forSystemRead(function (): void {
            $content = new Content();

            $contents = self::taggedContentsQuery($this->tagId)
                ->whereBetween($content->qualifyColumn($content->getKeyName()), [$this->fromKey, $this->toKey])
                ->get();

            if ($contents instanceof Collection && $contents->isNotEmpty()) {
                $content->queueMakeSearchable($contents);
            }
        });
    }
}
