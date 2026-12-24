<?php

declare(strict_types=1);

namespace Laraplate\CMS\Providers;

use Laraplate\CMS\Import\Support\CategoryHierarchySorter;
use Laraplate\CMS\Import\Support\ContributorDefaults;
use Laraplate\CMS\Import\Support\ContributorMatcher;
use Laraplate\CMS\Import\Support\DefaultContributorProvisioner;
use Laraplate\CMS\Import\Support\EntityPresetResolver;
use Laraplate\CMS\Import\Support\ExternalReferenceLocator;
use Laraplate\CMS\Import\Support\ImportIdMap;
use Laraplate\CMS\Import\Support\ImportPostProcessor;
use Laraplate\CMS\Import\Support\ImportPresetProvisioner;
use Laraplate\CMS\Import\Support\ImportReferenceResolver;
use Laraplate\CMS\Import\Support\RelatedContentResolver;
use Laraplate\CMS\Import\Upserters\CategoryUpserter;
use Laraplate\CMS\Import\Upserters\ContentUpserter;
use Laraplate\CMS\Import\Upserters\ContributorUpserter;
use Laraplate\CMS\Import\Upserters\LocationUpserter;
use Laraplate\CMS\Import\Upserters\TagUpserter;
use Laraplate\Core\Helpers\LocaleContext;
use Override;

final class ImportServiceProvider extends \Illuminate\Support\ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $locale = static fn (): string => (string) config('cms.import.locale', LocaleContext::getDefault());

        $this->app->singleton(ImportIdMap::class);
        $this->app->singleton(ImportReferenceResolver::class);

        $this->app->when([
            CategoryUpserter::class,
            ContributorUpserter::class,
            ContributorMatcher::class,
            DefaultContributorProvisioner::class,
            TagUpserter::class,
            ContentUpserter::class,
        ])->needs('$locale')->give($locale);

        $this->app->singleton(ExternalReferenceLocator::class);
        $this->app->singleton(CategoryHierarchySorter::class);
        $this->app->singleton(EntityPresetResolver::class);
        $this->app->singleton(ContributorMatcher::class);
        $this->app->singleton(DefaultContributorProvisioner::class);
        $this->app->singleton(ImportPresetProvisioner::class);
        $this->app->singleton(ImportPostProcessor::class);
        $this->app->singleton(RelatedContentResolver::class);
        $this->app->singleton(CategoryUpserter::class);
        $this->app->singleton(ContributorUpserter::class);
        $this->app->singleton(TagUpserter::class);
        $this->app->singleton(LocationUpserter::class);
        $this->app->singleton(ContentUpserter::class);
        $this->app->singleton(ContributorDefaults::class);
    }
}
