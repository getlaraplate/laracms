<?php

declare(strict_types=1);

namespace Modules\CMS\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\CMS\Casts\EntityType;
use Modules\CMS\Casts\ReadingStatistics;
use Modules\CMS\Contracts\Taggable;
use Modules\CMS\Database\Factories\ContentFactory;
use Modules\CMS\Enums\CMSTables;
use Modules\CMS\Helpers\HasMultimedia;
use Modules\CMS\Helpers\HasTags;
use Modules\CMS\Models\Pivot\Categorizable;
use Modules\CMS\Models\Pivot\Contributable;
use Modules\CMS\Models\Pivot\Locatable;
use Modules\CMS\Models\Pivot\Relatable;
use Modules\CMS\Models\Pivot\Taggable as TaggablePivot;
use Modules\CMS\Models\Translations\ContentTranslation;
use Modules\CMS\Models\Translations\TagTranslation;
use Modules\CMS\Observers\ContentObserver;
use Modules\Core\Approvals\Operation;
use Modules\Core\Contracts\IDynamicContentModel;
use Modules\Core\Contracts\IDynamicEntityTypable;
use Modules\Core\Contracts\IEmbeddableModel;
use Modules\Core\Contracts\IExtendableModel;
use Modules\Core\Contracts\ILockableModel;
use Modules\Core\Contracts\IOptimisticLockableModel;
use Modules\Core\Contracts\IPreloadsAppendedRelations;
use Modules\Core\Contracts\ISearchableModel;
use Modules\Core\Contracts\ITranslatableModel;
use Modules\Core\Contracts\IValidatableModel;
use Modules\Core\Contracts\ProvidesFacetLabelSources;
use Modules\Core\Contracts\ProvidesSyncableRelations;
use Modules\Core\Enums\CoreTables;
use Modules\Core\Enums\RelationCoverage;
use Modules\Core\Enums\RelationOwnership;
use Modules\Core\Helpers\LocaleContext;
use Modules\Core\Locking\Traits\HasLocks;
use Modules\Core\Locking\Traits\HasOptimisticLocking;
use Modules\Core\Models\Concerns\HasApprovals;
use Modules\Core\Models\Concerns\HasExtensions;
use Modules\Core\Models\Concerns\HasTranslatedDynamicContents;
use Modules\Core\Models\Concerns\HasValidity;
use Modules\Core\Models\Concerns\HasVersionedRelations;
use Modules\Core\Models\Concerns\SortableTrait;
use Modules\Core\Models\RecordOrigin;
use Modules\Core\Overrides\LocaleScope;
use Modules\Core\Overrides\Model;
use Modules\Core\Search\Contracts\IProvidesRerankerText;
use Modules\Core\Search\DTOs\VectorProfile;
use Modules\Core\Search\Schema\FieldDefinition;
use Modules\Core\Search\Schema\FieldType;
use Modules\Core\Search\Schema\IndexedRelation;
use Modules\Core\Search\Schema\IndexType;
use Modules\Core\Search\Support\VectorProfileContext;
use Modules\Core\Search\Traits\Searchable;
use Modules\Core\Services\Crud\DTOs\FacetLabelSource;
use Modules\Core\Support\EditorPlainText;
use Modules\Core\Versioning\Data\RelationDescriptor;
use Override;
use Spatie\EloquentSortable\Sortable;
use Spatie\MediaLibrary\HasMedia;

/**
 * @phpstan-use HasMultimedia<Content>
 * @phpstan-use HasTranslatedDynamicContents<Content>
 * @phpstan-use HasValidity<Content>
 * @phpstan-use Searchable<Content>
 *
 * @property int $id
 * @property int $entity_id
 * @property int $presettable_id
 * @property string|null $extended_type Morph alias of the module extending this content (ContentExtenderRegistry); null means a normal content
 * @property int $order_column The order of the content
 * @property int $lock_version The optimistic lock version of the content
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 * @property \Carbon\CarbonImmutable|null $deleted_at
 * @property bool|null $is_deleted Whether the entity is deleted
 * @property \Carbon\CarbonImmutable|null $locked_at The date and time when the entity was locked
 * @property int|null $locked_user_id The user who locked the entity
 * @property \Carbon\CarbonImmutable|null $locked_until The moment the lock expires; null means it never does
 * @property \Carbon\CarbonImmutable|null $valid_from
 * @property \Carbon\CarbonImmutable|null $valid_to
 * @property array<array-key, mixed>|null $shared_components The shared dynamic components of the content
 * @property string|null $title
 * @property string|null $slug
 * @property array<array-key, mixed>|null $components
 * @property \Modules\CMS\Enums\AiAssistance|null $ai_assistance
 */
#[ObservedBy(ContentObserver::class)]
final class Content extends Model implements HasMedia, IDynamicContentModel, IEmbeddableModel, IExtendableModel, ILockableModel, IOptimisticLockableModel, IPreloadsAppendedRelations, IProvidesRerankerText, ISearchableModel, ITranslatableModel, IValidatableModel, ProvidesFacetLabelSources, ProvidesSyncableRelations, Sortable, Taggable
{
    // region Traits
    use HasApprovals {
        HasApprovals::toArray as private approvalsToArray;
        HasApprovals::requiresApprovalWhen as private requiresApprovalWhenTrait;
        HasApprovals::requiresApprovalForOperation as private requiresApprovalForOperationTrait;
    }
    use HasExtensions;
    use HasLocks;
    use HasMultimedia;
    use HasOptimisticLocking;
    use HasTags;
    use HasTranslatedDynamicContents {
        HasTranslatedDynamicContents::getRules as private getRulesTranslatedDynamicContents;
        HasTranslatedDynamicContents::toArray as private translatedDynamicContentsToArray;
        HasTranslatedDynamicContents::casts as private translatedDynamicContentsCasts;
    }
    use HasValidity;
    use HasVersionedRelations;
    use Searchable {
        Searchable::toSearchableArray as private toSearchableArrayTrait;
        Searchable::getSearchMapping as private getSearchMappingTrait;
    }
    use SortableTrait {
        SortableTrait::scopeOrdered as private scopePriorityOrdered;
    }

    /**
     * Characters of a content's text handed to a reranker: its model reads a few hundred tokens at most.
     */
    private const int RERANKER_TEXT_LIMIT = 2000;

    /**
     * Characters of the context line every embedded chunk of a content starts with.
     */
    private const int EMBED_HEADER_LIMIT = 300;

    /**
     * @var string
     */
    #[Override]
    protected $table = CMSTables::Contents->value;

    #[Override]
    protected $hidden = [
        'withCaching',
        'withoutObjectCaching',
    ];

    /**
     * @var list<string>
     */
    #[Override]
    protected $appends = [
        'statistics',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var list<string>
     */
    protected array $embed = ['title', 'textual_only'];

    /**
     * The date a content is found by when a search names a period: the start of its validity.
     */
    protected ?string $searchDateField = 'valid_from';

    /**
     * @var array<string, mixed>
     */
    protected array $sortable = [
        'order_column_name' => 'order_column',
        'sort_when_creating' => true,
    ];

    public static function getEntityModelClass(): string
    {
        return Entity::class;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function makeWithDefaults(array $attributes = []): static
    {
        $model = new self($attributes);
        $model->setDefaultEntityAndPreset();

        return $model;
    }

    /**
     * Public because five callers outside this class ask for it, and because
     * HasDynamicContents declares it abstract public: protected here was a
     * narrowing PHP tolerates from a trait and refuses from an interface.
     */
    public static function getEntityType(): IDynamicEntityTypable
    {
        return EntityType::Contents;
    }

    /**
     * The title and the text components of the translation in the language asked: all a reranker has to read,
     * since a search hit carries the content's own columns and the text lives in its translations. A content
     * with no translation in that language is left out, and the text is cut to a length a reranker can use.
     *
     * @param  list<int|string>  $keys
     * @return array<int|string, string>
     */
    #[Override]
    public static function rerankerTexts(array $keys, string $locale): array
    {
        $texts = [];

        $contents = self::query()
            ->withoutGlobalScope(LocaleScope::class)
            ->whereKey($keys)
            ->with('translations')
            ->get();

        foreach ($contents as $content) {
            $translation = $content->findContentTranslation($locale);

            if (! $translation instanceof ContentTranslation) {
                continue;
            }

            $parts = [$translation->title];

            foreach (($translation->components ?? []) as $value) {
                $parts[] = EditorPlainText::fromValue($value);
            }

            $text = mb_trim(implode(' ', array_filter($parts, static fn (mixed $part): bool => is_string($part) && $part !== '')));

            if ($text !== '') {
                $texts[$content->id] = mb_substr($text, 0, self::RERANKER_TEXT_LIMIT);
            }
        }

        return $texts;
    }

    /**
     * The column holding the alias of the module extending a content (e.g. `shop.product`), null for a normal
     * content. Content is a host of the Core extension contracts ({@see HasExtensions}): extended contents are hidden
     * from every default read and kept out of the generic search by the host contract, and an opt-in surface reads
     * them with `withExtended()` (spec 2026-11-17-extended-entity-search-design.md, XS11, XS13).
     */
    #[Override]
    public function extensionTypeColumn(): string
    {
        return 'extended_type';
    }

    /**
     * Facet label sources for foreign keys exposed through accessors rather than a
     * BelongsTo: the content type (`entity_id`) labels from the entity name.
     *
     * @return array<string, FacetLabelSource>
     */
    #[Override]
    public function facetLabelSources(): array
    {
        return [
            'entity' => new FacetLabelSource(relatedClass: Entity::class, foreignKey: 'entity_id'),
        ];
    }

    /**
     * Relations the generic CRUD update may sync from lists of ids (authoring the
     * content's tags, categories, locations and contributors from the SPA).
     *
     * @return list<string>
     */
    #[Override]
    public function syncableRelations(): array
    {
        return ['tags', 'categories', 'locations', 'contributors'];
    }

    /**
     * The folders that belong to the content.
     *
     * @return BelongsToMany<Category, $this, Categorizable, 'pivot'>
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, CMSTables::Categorizables->value, 'content_id', 'taxonomy_id')
            ->using(Categorizable::class)
            ->withTimestamps();
    }

    /**
     * The tags of the content in every language: `tags()` is narrowed by the Tag
     * LocaleScope to the tags translated in the active language, this is not.
     * Used to index the tag names of all languages.
     *
     * @return MorphToMany<Tag, $this, TaggablePivot, 'pivot'>
     */
    public function tagsAcrossLocales(): MorphToMany
    {
        return $this
            ->morphToMany(Tag::class, 'taggable', CMSTables::Taggables->value)
            ->using(TaggablePivot::class)
            ->withTimestamps()
            ->withoutGlobalScope(LocaleScope::class)
            ->ordered();
    }

    /**
     * The locations that belong to the content.
     *
     * @return BelongsToMany<Location, $this, Locatable, 'pivot'>
     */
    public function locations(): BelongsToMany
    {
        $relation = $this->belongsToMany(Location::class, CMSTables::Locatables->value)->using(Locatable::class)->withTimestamps();
        $relation->withTrashed();

        return $relation;
    }

    /**
     * The contributors that belong to the content.
     *
     * @return BelongsToMany<Contributor, $this, Contributable, 'pivot'>
     */
    public function contributors(): BelongsToMany
    {
        return $this->belongsToMany(Contributor::class, CMSTables::Contributables->value)->using(Contributable::class)->withTimestamps();
    }

    /**
     * Comments on this content (approved/persisted rows only).
     *
     * @return HasMany<Comment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    /**
     * @return HasMany<ContentRating, $this>
     */
    public function ratings(): HasMany
    {
        return $this->hasMany(ContentRating::class);
    }

    /**
     * The external references (bibliography) cited by this content.
     *
     * @return HasMany<ContentReference, $this>
     */
    public function references(): HasMany
    {
        return $this->hasMany(ContentReference::class);
    }

    /**
     * The provenance of this content (external origin source or manual attribution).
     *
     * @return MorphOne<RecordOrigin, $this>
     */
    public function origin(): MorphOne
    {
        return $this->morphOne(RecordOrigin::class, 'referable');
    }

    /**
     * The related contents that belong to the content.
     *
     * @return BelongsToMany<Content, $this, Relatable, 'pivot'>
     */
    public function related(?bool $withInverse = false): BelongsToMany
    {
        $relation = $this->belongsToMany(
            self::class,
            CMSTables::Relatables->value,
            'content_id',
            'related_content_id',
        )->using(Relatable::class)->withTimestamps();

        if ($withInverse === true) {
            $relation->orWhere(
                fn (Builder $query) => $query->where(
                    DB::raw(CMSTables::Relatables->value . '.related_content_id'),
                    $this->id,
                ),
            );
        }

        return $relation;
    }

    /**
     * The context line every embedded chunk of a content starts with: its type, its title in the locale
     * being embedded and the date it is valid from, joined by " | " on one line of at most
     * {@see self::EMBED_HEADER_LIMIT} characters. It reads the presettable eager-loaded with every content and
     * the translations (eager-loaded by the bulk and switch paths, loaded once per content otherwise), so it
     * fires no query per chunk or per locale and gives the same header, hence the same content hash, on every
     * path. Categories, tags and contributors
     * are left out: they are loaded on the bulk indexing path only, and a header that depended on them
     * would change, and re-embed the content, each time the other path ran.
     */
    public function embedHeader(?string $locale = null): ?string
    {
        $translation = $this->findContentTranslation($locale ?? LocaleContext::getDefault());
        $valid_from = $this->getAttribute(self::$valid_from_column);

        $parts = array_filter([
            $this->type,
            $translation?->title,
            $valid_from instanceof DateTimeInterface ? $valid_from->format('Y-m-d') : null,
        ], static fn (mixed $part): bool => is_string($part) && mb_trim($part) !== '');

        if ($parts === []) {
            return null;
        }

        $header = (string) preg_replace('/\s+/u', ' ', implode(' | ', $parts));

        return mb_trim(mb_substr(mb_trim($header), 0, self::EMBED_HEADER_LIMIT));
    }

    /**
     * Get the relations to eager load when indexing the model.
     *
     * @return list<string>
     */
    public function toSearchableWith(): array
    {
        return [
            'contributors',
            'categories',
            'categories.translations',
            'tags',
            'tagsAcrossLocales.translations',
            'locations',
            'references',
            'translations',
            'presettable.entity',
            'presettable.preset',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        // TODO: transform splitted values into objects? (contributors, categories, tags, locations)
        $document = $this->toSearchableArrayTrait();
        // $document['entity'] = $this->entity->name;
        // $document['entity_id'] = $this->entity->id;
        $preset = $this->preset;
        $document['preset'] = $preset !== null ? $preset->name : '';
        // $document['preset_id'] = $this->preset->id;

        foreach (self::indexedRelations() as $relation) {
            $related = $this->getAttribute($relation->relation);
            $document[$relation->field()->name] = $relation->document($related instanceof EloquentCollection ? $related->values()->all() : []);
        }

        $document['type'] = $this->type;
        $document['references'] = $this->referencesSearchText();

        // Load all translations for indexing: title/slug/components become
        // locale-keyed objects instead of flat title_<locale>/slug_<locale> keys,
        // and `locales` records which translations actually exist.
        $available = LocaleContext::getAvailable();
        $title = [];
        $slug = [];
        $components = [];
        $locales = [];

        foreach ($available as $locale) {
            $translation = $this->findContentTranslation($locale);

            if (! $translation instanceof ContentTranslation) {
                continue;
            }

            $locales[] = $locale;
            $title[$locale] = $translation->title;
            $slug[$locale] = $translation->slug;

            foreach (($translation->components ?? []) as $field => $value) {
                $components[$field][$locale] = EditorPlainText::fromValue($value);
            }
        }

        $document['title'] = $title;
        $document['slug'] = $slug;
        $document['locales'] = $locales;
        $document['tag_names'] = $this->tagNamesByLocale(array_values($available));

        foreach ($components as $field => $byLocale) {
            $document[$field] = $byLocale;
        }

        // Content-extension seam (C11): a filterable extended_type plus a nested, typed extension
        // section the extender contributes. null for a normal content, so generic search can filter
        // extended_type = null without result holes.
        $document['extended_type'] = $this->extended_type;

        $extension = $this->extensionSearchDocument();

        if ($extension !== null) {
            $document[self::EXTENSION_FIELD] = $extension;
        }

        return $document;
    }

    /**
     * @return array<string, mixed>
     */
    public function getSearchMapping(): array
    {
        $schema = $this->getSchemaDefinition();
        $schema->addField(new FieldDefinition('entity', FieldType::Keyword, [IndexType::Searchable, IndexType::Filterable, IndexType::Facetable]));
        $schema->addField(new FieldDefinition('preset', FieldType::Keyword, [IndexType::Searchable, IndexType::Filterable, IndexType::Facetable]));

        foreach (self::indexedRelations() as $relation) {
            $schema->addField($relation->field());
        }

        $schema->addField(new FieldDefinition('type', FieldType::Keyword, [IndexType::Searchable, IndexType::Filterable]));
        $schema->addField(new FieldDefinition('references', FieldType::Text, [IndexType::Searchable]));
        $schema->addField(new FieldDefinition('valid_from', FieldType::Date, [IndexType::Searchable, IndexType::Filterable, IndexType::Sortable]));
        $schema->addField(new FieldDefinition('valid_to', FieldType::Date, [IndexType::Searchable, IndexType::Filterable, IndexType::Sortable]));
        $schema->addField(new FieldDefinition('is_deleted', FieldType::Boolean, [IndexType::Searchable, IndexType::Filterable, IndexType::Facetable]));

        // Add fields for each locale
        $available_locales = LocaleContext::getAvailable();
        $default_translation = $this->findContentTranslation(
            LocaleContext::getDefault(),
        );

        // Get component fields from default translation
        $component_fields = [];

        if ($default_translation instanceof ContentTranslation) {
            $component_fields = array_keys($default_translation->components);
        }

        $analyzerMap = is_array(config('search.analyzers')) ? config('search.analyzers') : [];
        $analyzers = fn (string $locale): string => (string) ($analyzerMap[$locale] ?? 'standard');
        $localeText = [];
        $localeKeyword = [];

        foreach ($available_locales as $locale) {
            $localeText[$locale] = ['analyzer' => $analyzers($locale)];
            $localeKeyword[$locale] = ['analyzer' => 'keyword'];
        }

        $schema->addField(new FieldDefinition('title', FieldType::Object, [IndexType::Searchable, IndexType::Fuzzy], ['locale_properties' => $localeText]));
        $schema->addField(new FieldDefinition('slug', FieldType::Object, [IndexType::Searchable], ['locale_properties' => $localeKeyword]));
        $schema->addField(new FieldDefinition('tag_names', FieldType::Object, [IndexType::Searchable, IndexType::FullText], ['locale_properties' => $localeText]));
        $schema->addField(new FieldDefinition('locales', FieldType::Keyword, [IndexType::Searchable, IndexType::Filterable, IndexType::Facetable]));
        $profile = VectorProfileContext::get();
        $schema->addField(new FieldDefinition('embeddings', FieldType::Array, [IndexType::Searchable, IndexType::Vector], $profile instanceof VectorProfile
            ? ['vector' => ['dimensions' => $profile->dimensions, 'similarity' => $profile->similarity]]
            : []));

        // Add base component fields, locale-keyed like title
        foreach ($component_fields as $field) {
            $schema->addField(new FieldDefinition($field, FieldType::Object, [IndexType::Searchable, IndexType::FullText], ['locale_properties' => $localeText]));
        }

        // Content-extension seam (C11, C14): a filterable extended_type, and a nested extension object
        // whose mapping is composed from every registered extender. Absent when no extender is
        // registered, so a plain CMS install maps neither.
        $schema->addField(new FieldDefinition('extended_type', FieldType::Keyword, [IndexType::Filterable]));

        $extension_properties = $this->extensionSearchMapping();

        if ($extension_properties !== []) {
            $schema->addField(new FieldDefinition(self::EXTENSION_FIELD, FieldType::Object, [IndexType::Searchable, IndexType::Filterable], ['properties' => $extension_properties]));
        }

        return $this->getSearchMappingTrait($schema);
    }

    /**
     * @return array<string, mixed>
     */
    public function getRules(): array
    {
        $rules = parent::getRules();
        $fields = $this->getRulesTranslatedDynamicContents();
        $rules[Model::DEFAULT_RULE] = array_merge($rules[Model::DEFAULT_RULE], $fields);
        $rules['create'] = array_merge($rules['create'], self::validityRules(), [
            // 'title' => 'required|string|max:255', // Validated in translation
            // 'slug' => 'sometimes|nullable|string|max:255', // Validated in translation
            'entity_id' => 'required|exists:' . CoreTables::Entities->value . ',id',
            'presettable_id' => 'required|exists:' . CoreTables::Presettables->value . ',id',
            'translations' => 'sometimes|array',
            'translations.*.locale' => 'required|string|max:10',
            'translations.*.title' => 'required|string|max:255',
            'translations.*.slug' => 'sometimes|nullable|string|max:255',
            'translations.*.components' => 'sometimes|array',
            'translations.*.ai_assistance' => 'sometimes|string|in:none,generated,translated,edited,summarized',
        ]);
        $rules['update'] = array_merge($rules['update'], self::validityRules(), [
            // 'title' => 'sometimes|required|string|max:255', // Validated in translation
            // 'slug' => 'sometimes|nullable|string|max:255', // Validated in translation
            'entity_id' => 'sometimes|required|exists:' . CoreTables::Entities->value . ',id',
            'presettable_id' => 'sometimes|required|exists:' . CoreTables::Presettables->value . ',id',
            'translations' => 'sometimes|array',
            'translations.*.locale' => 'required|string|max:10',
            'translations.*.title' => 'sometimes|required|string|max:255',
            'translations.*.slug' => 'sometimes|nullable|string|max:255',
            'translations.*.components' => 'sometimes|array',
            'translations.*.ai_assistance' => 'sometimes|string|in:none,generated,translated,edited,summarized',
        ]);

        return $rules;
    }

    public function toArray(): array
    {
        $parsed = parent::toArray();

        return array_merge($parsed, $this->translatedDynamicContentsToArray(), $this->approvalsToArray($parsed));
    }

    /**
     * Set default entity and preset based on class name.
     */
    public function setDefaultEntityAndPreset(): void
    {
        $class_name = class_basename(self::class);
        $entity_name = Str::lower($class_name);

        // Find entity by name
        $entity = self::fetchAvailableEntities(EntityType::Contents)->firstWhere('name', $entity_name);

        if (! $entity) {
            return;
        }

        // Only set if not already set
        $this->entity_id = is_int($entity->id) ? $entity->id : (int) $entity->id;
        $this->setRelation('entity', $entity);

        // Find first available preset for this entity
        $presettable = self::fetchAvailablePresettables(EntityType::Contents)
            ->firstWhere('entity_id', $entity->id);

        if (! $presettable) {
            return;
        }

        $this->presettable_id = $presettable->id;
        $this->setRelation('presettable', $presettable);
    }

    protected static function booted(): void
    {
        // Validity (valid_from/valid_to) is no longer a global scope: publication
        // filtering is a row-level authorization concern, enforced by a role-scoped
        // ACL on `contents.select` seeded for the guest role (see CMSDatabaseSeeder).
        // The anonymous/public reader is thus limited to published contents through
        // the CRUD/ACL layer, while staff roles read every content.
        self::addGlobalScope('global_ordered', static function (Builder $query): void {
            /** @var Builder<Content> $query */
            $query->ordered();
        });
    }

    protected static function newFactory(): ContentFactory
    {
        return ContentFactory::new();
    }

    /**
     * The taxonomy links are membership rows of the content's history (D31): no pivot column is authoritative. Every link
     * made through the relations writes a row; a raw query on a pivot table writes none, and that limit is documented in
     * the module README and pinned by ContentMembershipRecordingTest. The relations are complete for writes through the
     * model (D57).
     *
     * @return list<RelationDescriptor>
     */
    protected function versionedRelations(): array
    {
        return [
            new RelationDescriptor('categories', RelationOwnership::Reference, RelationCoverage::Complete),
            new RelationDescriptor('tags', RelationOwnership::Reference, RelationCoverage::Complete),
            new RelationDescriptor('locations', RelationOwnership::Reference, RelationCoverage::Complete),
            new RelationDescriptor('contributors', RelationOwnership::Reference, RelationCoverage::Complete),
        ];
    }

    /**
     * Override components accessor to coordinate HasTranslations and HasDynamicContents.
     * When components is translatable, get it from translation and merge with defaults.
     *
     * @return Attribute<array<string, mixed>, array<string, mixed>>
     */
    protected function components(): Attribute
    {
        return Attribute::make(
            get: function (): array {
                // components is a translatable field, get it from HasTranslations
                $raw_components = $this->translationsGet('components');

                // If we got components from translation, merge with defaults using HasDynamicContents
                if ($raw_components !== null) {
                    return $this->mergeComponentsValues(is_array($raw_components) ? $raw_components : []);
                }

                // Fallback: if no translation, merge empty array with defaults
                return $this->mergeComponentsValues([]);
            },
            set: function (array $components): void {
                // components is a translatable field, save it through HasTranslations
                $this->translationsSet('components', $components);
            },
        );
    }

    /**
     * @return list<string>
     */
    protected function slugPlaceholders(): array
    {
        // Use title from translation
        return array_values([...array_map(fn (string $field): string => '{' . $field . '}', $this->dynamicSlugFields()), '{title}']);
    }

    /**
     * Unpublished (draft) and expired contents are written directly, so they are deleted and
     * restored directly too; live and scheduled ones go through the shared rule.
     */
    protected function requiresApprovalForOperation(Operation $operation): bool
    {
        if (! $this->isPublished() && ! $this->isScheduled()) {
            return false;
        }

        return $this->requiresApprovalForOperationTrait($operation);
    }

    /**
     * The relations of a live or scheduled content are part of what readers see, and a reassignment changes no
     * column to put in front of an approver: a writer who cannot approve is refused. A draft or expired content
     * is written directly, as for its columns.
     */
    protected function requiresApprovalForRelationSync(): bool
    {
        return $this->isPublished() || $this->isScheduled();
    }

    /**
     * @param  array<string, mixed>  $modifications
     */
    protected function requiresApprovalWhen(array $modifications): bool
    {
        if ($modifications === []) {
            return false;
        }

        // Unpublished (draft) and expired: write-through. Live + scheduled: protect. The state is the stored one as
        // well as the new one: a writer who moves the dates of a live content into the past would otherwise leave
        // the content looking expired to this very check, and take it down without anyone approving.
        if (! $this->isPublished() && ! $this->isScheduled() && ! $this->wasPublishedOrScheduled()) {
            return false;
        }

        return $this->requiresApprovalWhenTrait($modifications);
    }

    /**
     * @return Attribute<ReadingStatistics, never>
     */
    protected function statistics(): Attribute
    {
        return Attribute::make(
            get: function (): ReadingStatistics {
                // `content` is merged into the array form only later by the dynamic-content
                // trait, so during `toArray()` appends it may not be a loaded attribute yet.
                // Guard the read so strict attribute access does not throw — an absent
                // content simply yields empty reading statistics.
                $raw = array_key_exists('content', $this->attributes) ? $this->getAttribute('content') : null;
                $blocks = match (true) {
                    is_array($raw) => $raw['blocks'] ?? [],
                    is_object($raw) => $raw->blocks ?? [],
                    default => [],
                };

                if (! is_iterable($blocks)) {
                    $blocks = [];
                }

                return ReadingStatistics::fromBlocks($blocks);
            },
        );
    }

    /**
     * The relations indexed in the search document, declared once for the document and the mapping (Core
     * {@see IndexedRelation}, spec 2026-11-17-extended-entity-search-design.md, XS14). `tags` names are keywords;
     * `locations` add the address fields and are not facets. No relation carries a hierarchy `path`: Laraplate
     * computes none.
     *
     * @return list<IndexedRelation>
     */
    private static function indexedRelations(): array
    {
        $keyword_filter = ['type' => FieldType::Keyword, 'filterable' => true];

        return [
            new IndexedRelation('contributors'),
            new IndexedRelation('categories'),
            new IndexedRelation('tags', properties: ['name' => FieldType::Keyword]),
            new IndexedRelation('locations', properties: [
                'address' => FieldType::Text,
                'city' => $keyword_filter,
                'province' => $keyword_filter,
                'country' => $keyword_filter,
                'postcode' => $keyword_filter,
                'zone' => $keyword_filter,
            ], indexTypes: [IndexType::Searchable, IndexType::Filterable]),
        ];
    }

    /**
     * Whether the content, as stored before the pending changes, is live or scheduled: it has a start and has not
     * ended. A record that does not exist yet has no stored state.
     */
    private function wasPublishedOrScheduled(): bool
    {
        if (! $this->exists) {
            return false;
        }

        $from = $this->getOriginal(self::validFromKey());
        $to = $this->getOriginal(self::validToKey());

        if ($from === null) {
            return false;
        }

        return $to === null || $this->asDateTime($to)->isFuture();
    }

    /**
     * Names of the tags per language, from explicit translations only: a tag
     * without a translation in a language adds nothing there, so a search in a
     * language never matches a name written in another one. The `tags` relation
     * is narrowed by LocaleScope to the tags translated in the active language,
     * so this reads the `tagsAcrossLocales` relation and its translations, preloaded by `toSearchableWith()`.
     *
     * @param  list<string>  $locales
     * @return array<string, list<string>>
     */
    private function tagNamesByLocale(array $locales): array
    {
        $tags = $this->tagsAcrossLocales;
        $byLocale = [];

        foreach ($locales as $locale) {
            $names = [];

            foreach ($tags as $tag) {
                $translation = $tag->translations->firstWhere('locale', $locale);
                $name = $translation instanceof TagTranslation ? $translation->name : null;

                if (is_string($name) && mb_trim($name) !== '') {
                    $names[] = $name;
                }
            }

            if ($names !== []) {
                $byLocale[$locale] = $names;
            }
        }

        return $byLocale;
    }

    /**
     * The cited sources as one text: each reference's label and URL host (the leading `www.` stripped, no
     * path or query), so a search for a source finds the contents that cite it.
     */
    private function referencesSearchText(): string
    {
        $terms = [];

        foreach ($this->references as $reference) {
            $terms[] = $reference->label;
            $host = is_string($reference->url) ? parse_url($reference->url, PHP_URL_HOST) : null;

            if (is_string($host) && $host !== '') {
                $terms[] = (string) preg_replace('/^www\./', '', mb_strtolower($host));
            }
        }

        return mb_trim(implode(' ', array_unique(array_filter($terms, static fn (string $term): bool => $term !== ''))));
    }

    private function findContentTranslation(string $locale): ?ContentTranslation
    {
        $translation = $this->translations->firstWhere('locale', $locale);

        return $translation instanceof ContentTranslation ? $translation : null;
    }
}
