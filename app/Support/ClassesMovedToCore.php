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
 * They are all loaded when the module registers: a type declaration and `instanceof` load nothing, so with an alias made
 * on first use, a constructor asking for the old registry would refuse the one of Core.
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
     * Appends the loader to the autoload stack, where PHP keeps one copy of it however many applications boot, and
     * loads every old name.
     */
    public static function register(): void
    {
        spl_autoload_register([self::class, 'load']);

        foreach (array_keys(self::MAP) as $old_name) {
            self::load($old_name);
        }
    }

    /**
     * Aliases an old class name to its new one, once; leaves every other name to the other loaders.
     */
    public static function load(string $class): void
    {
        if (isset(self::MAP[$class]) && ! self::isLoaded($class)) {
            class_alias(self::MAP[$class], $class);
        }
    }

    private static function isLoaded(string $name): bool
    {
        return class_exists($name, false) || interface_exists($name, false) || trait_exists($name, false);
    }
}
