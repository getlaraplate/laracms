<?php

declare(strict_types=1);

namespace Laraplate\CMS\Tests\Stubs\OldTagNames;

use Laraplate\CMS\Contracts\Taggable;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Models\Tag;
use Laraplate\CMS\Services\TagTypeRegistry;
use Laraplate\CMS\Support\ClassesMovedToCore;
use Laraplate\Core\Contracts\Taggable as TaggableOfCore;
use Laraplate\Core\Models\Tag as TagOfCore;
use Laraplate\Core\Services\TagTypeRegistry as TagTypeRegistryOfCore;

/**
 * The ways code written before the tags moved to Core names a class of the CMS, each true when it works. PHP loads no
 * class to check a type, so each runs in a process of its own, where only the boot can have loaded the old name.
 */
final class OldNameUses
{
    /**
     * @return list<string> the old names already declared, without loading any
     */
    public static function loaded(): array
    {
        return array_values(array_filter(
            array_keys(ClassesMovedToCore::MAP),
            static fn (string $name): bool => class_exists($name, false) || interface_exists($name, false) || trait_exists($name, false),
        ));
    }

    public static function constructorInjection(): bool
    {
        return app(NeedsOldRegistry::class)->registry === app(TagTypeRegistryOfCore::class);
    }

    public static function methodInjection(): bool
    {
        return app()->call(static fn (TagTypeRegistry $registry): bool => $registry === app(TagTypeRegistryOfCore::class));
    }

    public static function tagParameter(): bool
    {
        return (static fn (Tag $tag): bool => $tag::class === TagOfCore::class)(new TagOfCore);
    }

    public static function tagInstanceof(): bool
    {
        return new TagOfCore instanceof Tag;
    }

    public static function contractParameter(): bool
    {
        return (static fn (Taggable $record): bool => $record::class === Content::class)(new Content);
    }

    public static function traitAndContractOfModel(): bool
    {
        $record = new TaggedByOldNames;

        return $record instanceof TaggableOfCore && $record->tags()->getRelated()::class === TagOfCore::class;
    }
}
