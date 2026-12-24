<?php

declare(strict_types=1);

namespace Laraplate\CMS\Models\Translations;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laraplate\CMS\Enums\CMSTables;
use Laraplate\CMS\Models\Comment;
use Laraplate\Core\Contracts\IsPartOfParent;
use Laraplate\Core\Models\Concerns\RecordsChangesOnOwner;
use Laraplate\Core\Models\Concerns\TouchesOwnerOnChange;
use Laraplate\Core\Overrides\Model;
use Laraplate\Core\Services\Translation\Definitions\ITranslated;
use Override;

/**
 * @property int $id
 * @property int $comment_id
 * @property string $locale
 * @property string $body
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 * @property \Carbon\CarbonImmutable|null $deleted_at
 * @property bool|null $is_deleted Whether the entity is deleted
 */
final class CommentTranslation extends Model implements IsPartOfParent, ITranslated
{
    use RecordsChangesOnOwner;
    use TouchesOwnerOnChange;

    /**
     * @var string
     */
    #[Override]
    protected $table = CMSTables::CommentsTranslations->value;

    /**
     * @var list<string>
     */
    #[Override]
    protected $fillable = [
        'comment_id',
        'locale',
        'body',
    ];

    /**
     * The relation to the record this one only exists inside, whose visibility it inherits.
     */
    #[Override]
    public function parentRelation(): string
    {
        return 'comment';
    }

    /**
     * @return BelongsTo<Comment, $this>
     */
    public function comment(): BelongsTo
    {
        return $this->belongsTo(Comment::class);
    }

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * The record this translation belongs to: its `updated_at` moves when the translation changes (D30).
     *
     * @return array{0: \Illuminate\Database\Eloquent\Model, 1: int|string}|null
     */
    protected function ownerToTouch(): ?array
    {
        return $this->ownerThrough($this->comment());
    }
}
