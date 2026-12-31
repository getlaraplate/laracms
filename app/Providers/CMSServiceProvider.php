<?php

declare(strict_types=1);

namespace Laraplate\CMS\Providers;

use Exception;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\RateLimiter;
use Laraplate\CMS\ApplicationContent\CmsApplicationContentRetrievalProvider;
use Laraplate\CMS\Enums\CMSTables;
use Laraplate\CMS\Graph\CmsGraphProvider;
use Laraplate\CMS\Import\CategoryImporter;
use Laraplate\CMS\Import\ContentImporter;
use Laraplate\CMS\Import\ContributorImporter;
use Laraplate\CMS\Import\TagImporter;
use Laraplate\CMS\Models\Comment;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Models\ContentReference;
use Laraplate\CMS\Models\Contributor;
use Laraplate\CMS\Models\Translations\ContentTranslation;
use Laraplate\CMS\Observers\ContentExtensionObserver;
use Laraplate\CMS\Observers\ContentReferenceObserver;
use Laraplate\CMS\Observers\ContentTranslationObserver;
use Laraplate\CMS\Observers\PlaceObserver;
use Laraplate\CMS\Observers\TagTranslationObserver;
use Laraplate\CMS\Services\CommentModerationAdapter;
use Laraplate\CMS\Services\ContentOwnerAuthorizer;
use Laraplate\CMS\Support\ClassesMovedToCore;
use Laraplate\Core\ApplicationContent\Contracts\ApplicationContentRetrievalProviderRegistryInterface;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Graph\Contracts\GraphProviderRegistryInterface;
use Laraplate\Core\Import\Support\EntityImporterRegistry;
use Laraplate\Core\Models\Place;
use Laraplate\Core\Models\Translations\TagTranslation;
use Laraplate\Core\Models\User;
use Laraplate\Core\Observers\HierarchyOwnerObserver;
use Laraplate\Core\Overrides\ModuleServiceProvider;
use Laraplate\Core\Privacy\PersonalDataMap;
use Laraplate\Core\Privacy\PersonalDataRegistry;
use Laraplate\Core\Privacy\PersonalDataStrategy;
use Laraplate\Core\Search\OwnerAuthorizerRegistry;
use Laraplate\Core\Services\ModerationAdapterRegistry;
use Laraplate\Core\Services\TagTypeDefinition;
use Laraplate\Core\Services\TagTypeRegistry;
use Laraplate\Core\Support\Hierarchy\ClosureTableMaintainer;
use Laraplate\Core\Support\Hierarchy\DynamicEntityCascade;
use Laraplate\Core\Support\Hierarchy\OwnerCascade;
use Laraplate\Core\Support\Hierarchy\OwnerCascadeRegistry;
use Override;

/**
 * @property \Illuminate\Foundation\Application $app
 */
final class CMSServiceProvider extends ModuleServiceProvider
{
    #[Override]
    protected string $name = 'CMS';

    #[Override]
    protected string $nameLower = 'cms';

    /**
     * Register the service provider.
     *
     * @throws Exception
     */
    #[Override]
    public function register(): void
    {
        parent::register();

        ClassesMovedToCore::register();

        // The container knows a class by the name it is asked for: without this, the old name of the registry would get a
        // registry of its own.
        foreach (ClassesMovedToCore::MAP as $old_name => $class) {
            $this->app->alias($class, $old_name);
        }

        $this->app->register(ImportServiceProvider::class);
    }

    /**
     * Boot the service provider.
     */
    #[Override]
    public function boot(): void
    {
        parent::boot();

        $this->registerPersonalData();

        $graphs = $this->app->make(GraphProviderRegistryInterface::class);
        $graphs->register($this->app->make(CmsGraphProvider::class), 'cms');
        // The node of a tag is `core:tags` wherever the graph starts: without this it would lose what the CMS says of it.
        $graphs->register($this->app->make(CmsGraphProvider::class), 'core', 'tags');

        $this->app
            ->make(ApplicationContentRetrievalProviderRegistryInterface::class)
            ->register($this->app->make(CmsApplicationContentRetrievalProvider::class));

        $this->app
            ->make(OwnerAuthorizerRegistry::class)
            ->register($this->app->make(ContentOwnerAuthorizer::class));

        // Nominatim's usage policy allows one request per second, across every geocoding worker.
        RateLimiter::for('nominatim', static fn (): Limit => Limit::perSecond(1));

        // Observe Place model to dispatch geocoding jobs when address fields change.
        // Address fields (address, city, province, country) are stored on Place via HasPlace,
        // so we must watch Place saves rather than Location saves.
        Place::observe(PlaceObserver::class);

        // Observe ContentTranslation to incrementally re-embed the changed locale only
        // (or drop and reindex it on delete), instead of regenerating every locale.
        ContentTranslation::observe(ContentTranslationObserver::class);

        // A reference is part of its content's search document: re-send the content when one changes.
        ContentReference::observe(ContentReferenceObserver::class);

        // Tag names are part of the search document of the contents carrying the tag: re-send them when one changes.
        TagTranslation::observe(TagTranslationObserver::class);

        // Content-extension seam: apply a direct content deletion to its extender (C9, C10).
        Content::observe(ContentExtensionObserver::class);

        $tagTypes = $this->app->make(TagTypeRegistry::class);

        foreach ([
            'search' => ['heroicon-o-magnifying-glass', 'Search'],
            'people' => ['heroicon-o-users', 'Users'],
            'locations' => ['heroicon-o-map-pin', 'MapPin'],
            'organizations' => ['heroicon-o-building-office', 'Building2'],
            'topics' => ['heroicon-o-hashtag', 'Hash'],
            'events' => ['heroicon-o-calendar', 'Calendar'],
        ] as $type => [$heroicon, $lucide]) {
            $tagTypes->register(new TagTypeDefinition($type, 'cms.tag_types.' . $type, $heroicon, $lucide));
        }

        // A content's hard delete removes its comments by cascade, with no event on them: Core's observer keeps
        // their closure in step through the cascades registered below.
        Content::observe(HierarchyOwnerObserver::class);
        $this->registerCommentOwnerCascades();

        $this->app->make(ModerationAdapterRegistry::class)
            ->register($this->app->make(CommentModerationAdapter::class));

        $importers = $this->app->make(EntityImporterRegistry::class);
        $importers->register($this->app->make(TagImporter::class));
        $importers->register($this->app->make(ContributorImporter::class));
        $importers->register($this->app->make(CategoryImporter::class));
        $importers->register($this->app->make(ContentImporter::class));
    }

    /**
     * What is personal data in the CMS, for the export of a subject: the name of a contributor, the person credited
     * for a content. A contributor is reached from the contents that credit them; it is not a subject of its own.
     */
    private function registerPersonalData(): void
    {
        $this->app->make(PersonalDataRegistry::class)->registerModel(Contributor::class, new PersonalDataMap(
            columns: ['name' => ['strategy' => PersonalDataStrategy::Replace]],
        ));
    }

    /**
     * The hard deletes that remove comments by cascading foreign keys: a user's and a content's directly, an
     * entity's, preset's, presettable's or template's through the contents they take along.
     */
    private function registerCommentOwnerCascades(): void
    {
        $cascades = $this->app->make(OwnerCascadeRegistry::class);
        $comments = CMSTables::Comments->value;
        $maintainer = static fn (Model $deleted): ClosureTableMaintainer => ClosureTableMaintainer::forModel(
            (new Comment)->setConnection($deleted->getConnectionName()),
        );

        $cascades->register(new OwnerCascade(
            User::class,
            CoreTables::Users->value,
            $comments,
            $maintainer,
            static fn (Builder $doomed, Model $user): Builder => $doomed->where('user_id', $user->getKey()),
        ));
        $cascades->register(new OwnerCascade(
            Content::class,
            CMSTables::Contents->value,
            $comments,
            $maintainer,
            static fn (Builder $doomed, Model $content): Builder => $doomed->where('content_id', $content->getKey()),
        ));

        foreach (DynamicEntityCascade::OWNERS as $owner => $owner_table) {
            $cascades->register(new OwnerCascade(
                $owner,
                $owner_table,
                $comments,
                $maintainer,
                static fn (Builder $doomed, Model $deleted): Builder => $doomed->whereIn(
                    'content_id',
                    DynamicEntityCascade::rowsTakenBy($deleted->getConnection()->table(CMSTables::Contents->value)->select('id'), $deleted),
                ),
            ));
        }
    }
}
