<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\CMS\Casts\EntityType;
use Laraplate\CMS\Filament\Resources\Categories\Pages\ListCategories;
use Laraplate\CMS\Filament\Resources\Contents\ContentResource;
use Laraplate\CMS\Filament\Resources\Contents\Pages\ListContents;
use Laraplate\CMS\Filament\Resources\Entities\Pages\ListEntities;
use Laraplate\CMS\Filament\Resources\Presets\Pages\ListPresets;
use Laraplate\CMS\Filament\Resources\Presets\PresetResource;
use Laraplate\CMS\Filament\Widgets\CMSStatsWidget;
use Laraplate\CMS\Models\Category;
use Laraplate\CMS\Models\Comment;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Models\Entity;
use Laraplate\CMS\Models\Preset;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Filament\Support\UndeclaredComponents;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Services\DynamicContentsService;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Support\BackofficeBrowser;
use Laraplate\Core\Tests\Support\Unattended;
use Livewire\Livewire;

uses(TestCase::class, RefreshDatabase::class);

/**
 * What the backoffice asks before it opens a page of the module or offers a button, for a person whose permissions are
 * on `web`, as `permission:refresh` creates them.
 */
it('has every resource, page and widget of the module say who may open it', function (): void {
    $panel = Filament::getPanel('admin');
    $components = array_filter(
        [...$panel->getResources(), ...$panel->getPages(), ...$panel->getWidgets()],
        static fn (string $class): bool => str_starts_with($class, 'Laraplate\\CMS\\'),
    );

    expect($components)->not->toBeEmpty()
        ->and(array_values(array_filter($components, UndeclaredComponents::contains(...))))->toBe([]);
});

it('opens the list of the contents to who may read them', function (): void {
    setupCMSEntities([EntityType::Contents]);
    $user = BackofficeBrowser::signIn(new Content);

    BackofficeBrowser::open(ContentResource::getUrl())->assertForbidden();
    BackofficeBrowser::grant($user, PermissionName::forClass(Content::class, 'select'));
    BackofficeBrowser::open(ContentResource::getUrl())->assertOk();
});

it('shows the editorial figures to who may read the contents and the comments', function (): void {
    $user = BackofficeBrowser::signIn(new Preset, 'select');

    foreach ([Content::class, Comment::class] as $model) {
        expect(CMSStatsWidget::canView())->toBeFalse();
        BackofficeBrowser::grant($user, PermissionName::forClass($model, 'select'));
    }

    expect(CMSStatsWidget::canView())->toBeTrue();
});

it('offers the migration of the contents of a preset to who may update the preset and its contents', function (): void {
    setupCMSEntities([EntityType::Contents]);
    Content::factory()->create();
    $preset = Preset::query()->where('name', 'default')->firstOrFail();
    $preset->createFieldsVersion();
    $user = BackofficeBrowser::signIn($preset, 'select');

    foreach ([Preset::class, Content::class] as $model) {
        Livewire::test(ListPresets::class)->loadTable()->assertTableActionHidden('migrate', $preset);
        BackofficeBrowser::grant($user, PermissionName::forClass($model, 'update'));
    }

    Livewire::test(ListPresets::class)->loadTable()->assertTableActionVisible('migrate', $preset);
});

it('shows in the list of the categories the rows an ACL leaves', function (): void {
    setupCMSEntities([EntityType::Categories]);
    [$seen, $other] = [Category::factory()->create(), Category::factory()->create()];
    $select = PermissionName::forClass(Category::class, 'select');
    $user = BackofficeBrowser::signIn($seen, 'select');
    BackofficeBrowser::leaveOnly(BackofficeBrowser::grant($user, $select), $select, 'id', $seen->getKey());

    Livewire::test(ListCategories::class)->loadTable()
        ->assertCanSeeTableRecords([$seen])
        ->assertCanNotSeeTableRecords([$other]);
});

it('counts in the tabs the rows the list shows', function (bool $superadmin_first): void {
    setupCMSEntities([EntityType::Contents]);
    $primary = Entity::query()->where('name', 'contents')->firstOrFail();
    $other = Entity::query()->create(['name' => 'contents_other', 'type' => EntityType::Contents, 'slug' => 'contents-other']);
    $contents = Content::factory()->count(3)->create();
    Content::query()->withoutGlobalScopes()->whereKey($contents->last()->getKey())->update(['entity_id' => $other->getKey()]);
    DynamicContentsService::reset();
    $select = PermissionName::forClass(Content::class, 'select');
    $badges = static fn (): array => array_map(static fn (Tab $tab): int => (int) $tab->getBadge(), new ListContents()->getTabs());
    $readers = [
        static function () use ($badges, $other, $primary): void {
            $user = BackofficeBrowser::signIn(new Content);
            Unattended::run(static fn () => $user->assignRole(Role::findOrCreate((string) config('permission.roles.superadmin'), 'web')));
            expect($badges())->toBe(['all' => 3, $primary->name => 2, $other->name => 1]);
        },
        static function () use ($badges, $primary, $select): void {
            $user = BackofficeBrowser::signIn(new Content, 'select');
            BackofficeBrowser::leaveOnly(BackofficeBrowser::grant($user, $select), $select, 'entity_id', $primary->getKey());
            expect($badges())->toBe(['all' => 2, $primary->name => 2]);
        },
    ];

    foreach ($superadmin_first ? $readers : array_reverse($readers) as $read) {
        $read();
    }
})->with(['the superadmin first' => [true], 'the superadmin after' => [false]]);

it('counts the entities and the presets the lists show', function (): void {
    setupCMSEntities([EntityType::Contents, EntityType::Categories]);
    $entity = Entity::query()->where('name', 'contents')->firstOrFail();
    $total = static fn (ListRecords $list): int => (int) $list->getTabs()['all']->getBadge();

    foreach ([[new ListEntities, Entity::class, 'id'], [new ListPresets, Preset::class, 'entity_id']] as [$list, $model, $column]) {
        $select = PermissionName::forClass($model, 'select');
        $user = BackofficeBrowser::signIn(new $model, 'select');
        BackofficeBrowser::grant($user, PermissionName::forClass(Entity::class, 'select'));
        expect($total($list))->toBe($model::query()->count())->toBeGreaterThan(1);

        BackofficeBrowser::leaveOnly(BackofficeBrowser::grant($user, $select), $select, $column, $entity->getKey());
        $user->unsetRelation('roles');
        expect($total($list))->toBe($model::query()->where($column, $entity->getKey())->count());
    }
});

it('opens the list of the presets to who may read them and the entities it names', function (): void {
    setupCMSEntities([EntityType::Contents]);
    BackofficeBrowser::signIn(new Entity);
    $user = BackofficeBrowser::signIn(new Preset, 'select');

    BackofficeBrowser::open(PresetResource::getUrl())->assertForbidden();
    BackofficeBrowser::grant($user, PermissionName::forClass(Entity::class, 'select'));
    BackofficeBrowser::open(PresetResource::getUrl())->assertOk();
});
