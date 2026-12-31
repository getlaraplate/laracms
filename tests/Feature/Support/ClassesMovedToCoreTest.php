<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Support\ClassesMovedToCore;
use Laraplate\CMS\Tests\Stubs\OldTagNames\OldNameUses;
use Laraplate\CMS\Tests\Stubs\OldTagNames\TaggedByOldNames;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Contracts\Taggable as TaggableContract;
use Laraplate\Core\Helpers\HasTags;
use Laraplate\Core\Helpers\HelpersCache;
use Laraplate\Core\Models\DynamicEntity;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Pivot\Taggable;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\Translations\TagTranslation;
use Laraplate\Core\Services\TagTypeDefinition;
use Laraplate\Core\Services\TagTypeRegistry;
use Symfony\Component\Process\Process;

uses(TestCase::class, RefreshDatabase::class);

/*
 * The tag classes left the CMS for Core. Their old names load for one major version, each as the class of Core and
 * never as a second one. The old names are data here: `::class` on a name does not load it.
 */

const CLASSES_MOVED_TO_CORE = [
    'Laraplate\CMS\Models\Tag' => Tag::class,
    'Laraplate\CMS\Models\Translations\TagTranslation' => TagTranslation::class,
    'Laraplate\CMS\Models\Pivot\Taggable' => Taggable::class,
    'Laraplate\CMS\Contracts\Taggable' => TaggableContract::class,
    'Laraplate\CMS\Helpers\HasTags' => HasTags::class,
    'Laraplate\CMS\Services\TagTypeRegistry' => TagTypeRegistry::class,
    'Laraplate\CMS\Services\TagTypeDefinition' => TagTypeDefinition::class,
];

afterEach(function (): void {
    HelpersCache::clearModels();
});

it('maps every moved class', function (): void {
    expect(ClassesMovedToCore::MAP)->toBe(CLASSES_MOVED_TO_CORE);
});

it('loads each moved class by its old name', function (string $old, string $new): void {
    expect(class_exists($old) || interface_exists($old) || trait_exists($old))->toBeTrue()
        ->and((new ReflectionClass($old))->getName())->toBe($new);
})->with(array_map(null, array_keys(CLASSES_MOVED_TO_CORE), array_values(CLASSES_MOVED_TO_CORE)));

it('accepts the class of Core where code still names the old one, with nothing but the boot to load it', function (string $use): void {
    $script = <<<'PHP'
        require $argv[1] . '/vendor/autoload.php';
        $before = Laraplate\CMS\Tests\Stubs\OldTagNames\OldNameUses::loaded();
        $app = require $argv[1] . '/bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        echo json_encode(['before' => $before, 'works' => [Laraplate\CMS\Tests\Stubs\OldTagNames\OldNameUses::class, $argv[2]]()]);
        PHP;
    $process = new Process([PHP_BINARY, '-r', $script, base_path(), $use]);

    $process->run();

    expect($process->getOutput())->toBe('{"before":[],"works":true}', $process->getErrorOutput());
})->with([
    'constructorInjection',
    'methodInjection',
    'tagParameter',
    'tagInstanceof',
    'contractParameter',
    'traitAndContractOfModel',
]);

it('loads a moved class by the name it had before the modules were renamed', function (): void {
    expect((new ReflectionClass('Modules\CMS\Models\Tag'))->getName())->toBe(Tag::class);
});

it('leaves the other names of the CMS to the other loaders', function (): void {
    expect(class_exists('Laraplate\CMS\Models\TagThatNeverWas'))->toBeFalse();
});

it('registers one loader however many applications booted', function (): void {
    ClassesMovedToCore::register();
    ClassesMovedToCore::register();

    $loaders = array_filter(
        spl_autoload_functions(),
        static fn (callable $loader): bool => is_array($loader) && $loader[0] === ClassesMovedToCore::class,
    );

    expect($loaders)->toHaveCount(1);
});

it('reads a tag serialized under its old name', function (): void {
    $serialized = serialize(new Tag(['type' => 'genre']));
    $old = 'Laraplate\CMS\Models\Tag';
    $stored = str_replace(sprintf('O:%d:"%s"', mb_strlen(Tag::class), Tag::class), sprintf('O:%d:"%s"', mb_strlen($old), $old), $serialized);

    expect($stored)->not->toBe($serialized)
        ->and(unserialize($stored))->toBeInstanceOf(Tag::class)
        ->and(unserialize($stored)->type)->toBe('genre');
});

it('gives the registry of Core to who asks the container for the old name', function (): void {
    $old = app('Laraplate\CMS\Services\TagTypeRegistry');
    $old->register(new TagTypeDefinition('brands', 'app.brands', 'heroicon-o-star', 'Star'));

    expect($old)->toBe(app(TagTypeRegistry::class))
        ->and(app(TagTypeRegistry::class)->find('brands'))->not->toBeNull();
});

it('discovers one Tag model', function (): void {
    expect(OldNameUses::loaded())->toBe(array_keys(CLASSES_MOVED_TO_CORE));

    HelpersCache::clearModels();

    $named = static fn (string $basename): array => array_values(array_filter(
        models(),
        static fn (string $class): bool => $basename === class_basename($class),
    ));

    expect($named('Tag'))->toBe([Tag::class])
        ->and($named('TagTranslation'))->toBe([TagTranslation::class])
        ->and($named('Taggable'))->toBe([Taggable::class])
        ->and(array_intersect(models(), array_keys(CLASSES_MOVED_TO_CORE)))->toBe([])
        ->and(DynamicEntity::tryResolveModel('tags'))->toBe(Tag::class);
});

it('stores the name of Core for a tag made by its old name', function (): void {
    /** @var class-string<Model> $old */
    $old = 'Laraplate\CMS\Models\Tag';

    expect(OldNameUses::loaded())->toBe(array_keys(CLASSES_MOVED_TO_CORE))
        ->and((new $old)->getMorphClass())->toBe(Tag::class)
        ->and((new $old)->getTable())->toBe('core_tags')
        ->and($old::query()->create(['type' => 'genre'])::class)->toBe(Tag::class);
});

it('registers the permissions of one Tag', function (): void {
    expect(OldNameUses::loaded())->toBe(array_keys(CLASSES_MOVED_TO_CORE));

    Artisan::call('permission:refresh', ['--quiet' => true]);

    $names = Permission::query()->where('guard_name', 'web')->pluck('name')
        ->filter(static fn (string $name): bool => preg_match('/^default\.(core|cms)_tag\w*\.select$/', $name) === 1);

    expect($names->values()->all())->toBe(['default.core_tags.select']);
});

it('counts a model that names the old trait and contract among the tagged ones, with the trait of Core once', function (): void {
    HelpersCache::setModels('active', [...models(), TaggedByOldNames::class]);

    $tag_traits = array_filter(
        class_uses_recursive(TaggedByOldNames::class),
        static fn (string $trait): bool => class_basename($trait) === 'HasTags',
    );

    expect($tag_traits)->toBe([HasTags::class => HasTags::class])
        ->and(new TaggedByOldNames)->toBeInstanceOf(TaggableContract::class)
        ->and((new TaggedByOldNames)->tags()->getRelated()::class)->toBe(Tag::class)
        ->and(Tag::taggableClassesOf('cms'))->toContain(TaggedByOldNames::class, Content::class);
});
