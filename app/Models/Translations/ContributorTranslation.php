<?php

declare(strict_types=1);

namespace Laraplate\CMS\Models\Translations;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laraplate\CMS\Enums\CMSTables;
use Laraplate\CMS\Models\Contributor;
use Laraplate\Core\Contracts\IsPartOfParent;
use Laraplate\Core\Models\Concerns\HasSlug;
use Laraplate\Core\Models\Concerns\RecordsChangesOnOwner;
use Laraplate\Core\Models\Concerns\TouchesOwnerOnChange;
use Laraplate\Core\Overrides\Model;
use Laraplate\Core\Services\Translation\Definitions\ITranslated;
use Override;

/**
 * @property int $id
 * @property int $contributor_id
 * @property string $locale The locale of the translation
 * @property string|null $slug
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 * @property \Carbon\CarbonImmutable|null $deleted_at
 * @property bool|null $is_deleted Whether the entity is deleted
 * @property array<array-key, mixed> $components The translated contributor components
 */
final class ContributorTranslation extends Model implements IsPartOfParent, ITranslated
{
    use HasSlug;
    use RecordsChangesOnOwner;
    use TouchesOwnerOnChange;

    /**
     * @var string
     */
    #[Override]
    protected $table = CMSTables::ContributorsTranslations->value;

    /**
     * The attributes that are mass assignable.
     */
    #[Override]
    protected $fillable = [
        'contributor_id',
        'locale',
        'slug',
        'components',
    ];

    /**
     * The relation to the record this one only exists inside, whose visibility it inherits.
     */
    #[Override]
    public function parentRelation(): string
    {
        return 'contributor';
    }

    /**
     * The contributor that belongs to the translation.
     *
     * @return BelongsTo<Contributor, $this>
     */
    public function contributor(): BelongsTo
    {
        return $this->belongsTo(Contributor::class);
    }

    protected function casts(): array
    {
        return [
            'components' => 'json',
        ];
    }

    /**
     * The record this translation belongs to: its `updated_at` moves when the translation changes (D30).
     *
     * @return array{0: \Illuminate\Database\Eloquent\Model, 1: int|string}|null
     */
    protected function ownerToTouch(): ?array
    {
        return $this->ownerThrough($this->contributor());
    }
}
