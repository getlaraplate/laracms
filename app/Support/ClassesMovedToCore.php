<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

namespace Laraplate\CMS\Support;

use Laraplate\Core\Contracts\Taggable as TaggableContract;
use Laraplate\Core\Helpers\HasTags;
use Laraplate\Core\Models\Pivot\Taggable;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\Translations\TagTranslation;
use Laraplate\Core\Services\TagTypeDefinition;
use Laraplate\Core\Services\TagTypeRegistry;

/**
 * Loads the tag classes by the names they had in the CMS, as aliases of the classes of Core, for one major version.
 *
 * The old names are kept here and not as classes under `app/Models`, where the model discovery would find a second Tag.
 * A name becomes an alias the first time something loads it. A type declaration and `instanceof` load nothing, so code
 * that names an old class only there does not recognize the one of Core.
 */
final class ClassesMovedToCore
{
    /**
     * @var array<string, class-string>
     */
    public const array MAP = [
        'Laraplate\CMS\Models\Tag' => Tag::class,
        'Laraplate\CMS\Models\Translations\TagTranslation' => TagTranslation::class,
        'Laraplate\CMS\Models\Pivot\Taggable' => Taggable::class,
        'Laraplate\CMS\Contracts\Taggable' => TaggableContract::class,
        'Laraplate\CMS\Helpers\HasTags' => HasTags::class,
        'Laraplate\CMS\Services\TagTypeRegistry' => TagTypeRegistry::class,
        'Laraplate\CMS\Services\TagTypeDefinition' => TagTypeDefinition::class,
    ];

    /**
     * Appends the loader to the autoload stack. PHP keeps one copy of it, however many applications boot.
     */
    public static function register(): void
    {
        spl_autoload_register([self::class, 'load']);
    }

    /**
     * Aliases an old class name to its new one; leaves every other name to the other loaders.
     */
    public static function load(string $class): void
    {
        if (isset(self::MAP[$class])) {
            class_alias(self::MAP[$class], $class);
        }
    }
}
