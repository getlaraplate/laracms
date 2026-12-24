<?php

declare(strict_types=1);

namespace Laraplate\CMS\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Services\ContentExtensionCascade;
use Laraplate\Core\Search\Extensions\HidesExtendedRows;
use Override;

/**
 * Wires a domain model as a content extender for the content-extension seam.
 *
 * The using class must implement {@see \Laraplate\CMS\Contracts\ExtendsContent} and own a
 * `content_id` foreign key (unique — one extender per content, C15). The trait provides the
 * back-relation with the hide scope removed (C8), always-loads the content, and stamps
 * `extended_type` on the content when the extender is saved (C2). It is base-class agnostic:
 * a real extender extends `Laraplate\Core\Overrides\Model`, this test-friendly wiring works on any
 * Eloquent model.
 *
 * @property int|string|null $content_id
 *
 * @phpstan-require-extends \Illuminate\Database\Eloquent\Model
 *
 * @phpstan-require-implements \Laraplate\CMS\Contracts\ExtendsContent
 */
trait ExtendsContentTrait
{
    private ?Content $tempContent = null;

    /**
     * Whether the content was already saved (and so indexed) by the extender save in progress. Set through
     * {@see self::markContentIndexedInThisSave()}, consumed by the `saved` hook and always cleared when `save()`
     * ends, so an aborted save never leaves it behind.
     */
    private bool $contentIndexedInThisSave = false;

    /**
     * Whether the save in progress inserted the extender row. Set by the `created` hook, consumed by the `saved`
     * hook and always cleared when `save()` ends.
     */
    private bool $createdInThisSave = false;

    /**
     * Cascade the extender's own lifecycle to its content (C9): soft/force delete and restore travel
     * to the content, guarded so the reverse handler does not re-fire (C10).
     *
     * The content's search document carries the extender's `searchableExtension()` fields, but the content is
     * saved (and indexed) before its extender in `save()`, and an extender edit alone never touches the content.
     * The `saved` hook therefore re-sends the content after every extender save, once and after commit, so its
     * document never lags behind the extension. It is skipped only when this very save already indexed the content
     * and left the extender's own columns untouched. A create always re-indexes (a per-save marker set by the
     * `created` hook, as `wasChanged()` is false on an insert), and so does a save that changes both the content
     * and the extender's columns (accepted double index: the first one runs before the extender
     * row is written).
     */
    public static function bootExtendsContentTrait(): void
    {
        static::created(static function (Model $model): void {
            $model->createdInThisSave = true;
        });

        static::saved(static function (Model $model): void {
            $content = $model->getRelationValue('content');
            $alreadyIndexed = $model->contentIndexedInThisSave;
            $created = $model->createdInThisSave;
            $model->contentIndexedInThisSave = false;
            $model->createdInThisSave = false;

            if ($alreadyIndexed && ! $created && ! $model->wasChanged()) {
                return;
            }

            if ($content instanceof Content && ! $content->trashed()) {
                $model->getConnection()->afterCommit(static function () use ($content): void {
                    $content->searchable();
                });
            }
        });

        static::deleting(static function (Model $model): void {
            ContentExtensionCascade::guard(static function () use ($model): void {
                $content = $model->getRelationValue('content');

                if (! $content instanceof Content) {
                    return;
                }

                if (method_exists($model, 'isForceDeleting') && $model->isForceDeleting()) {
                    $content->forceDelete();

                    return;
                }

                $content->delete();
            });
        });

        static::restoring(static function (Model $model): void {
            ContentExtensionCascade::guard(static function () use ($model): void {
                $contentId = $model->getAttribute('content_id');

                if ($contentId === null) {
                    return;
                }

                $content = Content::withExtended()->withTrashed()->find($contentId);

                if (! $content instanceof Content) {
                    return;
                }

                // reviveInMemory() + save() is Core's restore path for optimistic-locked models;
                // a bare restore() trips the "cannot update a softdeleted model" guard.
                $content->reviveInMemory();
                $content->save();
            });
        });
    }

    /**
     * Always eager-load the extended content alongside the extender.
     */
    public function initializeExtendsContentTrait(): void
    {
        if (! in_array('content', $this->with, true)) {
            $this->with[] = 'content';
        }
    }

    /**
     * Whether this extender cannot exist without its content (C9). Extenders whose content is
     * optional override this to `false`.
     */
    public function contentIsMandatory(): bool
    {
        return true;
    }

    /**
     * The extended content, with the hide scope removed so the owner can always resolve it (C8).
     *
     * @return BelongsTo<Content, $this>
     */
    public function content(): BelongsTo
    {
        return $this->belongsTo(Content::class, 'content_id')
            ->withoutGlobalScope(HidesExtendedRows::class);
    }

    /**
     * The host of the Core extension contracts this model extends.
     *
     * @return class-string<Content>
     */
    public function extendedModel(): string
    {
        return Content::class;
    }

    /**
     * The alias stored in `contents.extended_type`: the content alias of the extender.
     */
    public function extensionAlias(): string
    {
        return $this->contentAlias();
    }

    public function extensionHostKey(): string
    {
        return 'content_id';
    }

    public function extensionHostRelation(): string
    {
        return 'content';
    }

    /**
     * The entity whose presets shape the extender's contents, so a dynamic field named like one of its own columns
     * is refused there (XS17). Null by default: an extender with its own content entity returns its type.
     */
    public function extensionEntityType(): ?string
    {
        return null;
    }

    /**
     * The columns of the extender's own table. An extender that keeps an explicit list of its columns (the keys
     * its merge routes to itself) returns that list instead.
     *
     * @return list<string>
     */
    public function extensionOwnColumns(): array
    {
        return array_values($this->getConnection()->getSchemaBuilder()->getColumnListing($this->getTable()));
    }

    /**
     * Stage a content to be persisted and linked when this extender is saved.
     */
    public function setTempContent(?Content $content): void
    {
        $this->tempContent = $content;
    }

    /**
     * Persist the staged content (stamping `extended_type`), link it, then save the extender —
     * all in one transaction. Mirrors CMS `Contributor`'s `save()` bridge to its `User`.
     *
     * @param  array<string, mixed>  $options
     */
    #[Override]
    public function save(array $options = []): bool
    {
        try {
            return $this->saveWithStagedContent($options);
        } finally {
            $this->contentIndexedInThisSave = false;
            $this->createdInThisSave = false;
        }
    }

    /**
     * Record that the save in progress already saved, and so indexed, the content. For an extender that saves its
     * content itself before its own row is written.
     */
    protected function markContentIndexedInThisSave(): void
    {
        $this->contentIndexedInThisSave = true;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function saveWithStagedContent(array $options): bool
    {
        if (! $this->tempContent instanceof Content) {
            return parent::save($options);
        }

        $content = $this->tempContent;

        return $this->getConnection()->transaction(function () use ($options, $content): bool {
            // extended_type is guarded; set it directly so it is written only through this path (C17).
            $content->extended_type = $this->contentAlias();
            $content->save();
            $this->markContentIndexedInThisSave();

            $this->content_id = $content->id;
            $this->tempContent = null;

            // Linked before the row is written so the `saved` hook indexes this very content.
            $this->setRelation('content', $content);

            return parent::save($options);
        });
    }
}
