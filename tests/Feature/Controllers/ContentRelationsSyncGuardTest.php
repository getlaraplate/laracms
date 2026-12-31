<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Laraplate\CMS\Casts\EntityType;
use Laraplate\CMS\Models\Category;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Locking\Locked;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Support\PermissionName;
use Symfony\Component\HttpFoundation\Response;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Reassigning the relations of a content is a write to it, even though no column of the content changes. The write
 * guards of the model (approval of a live content, locks, a deletion that waits) hang on a dirty attribute, so a
 * request carrying only relations used to walk past all of them.
 */
beforeEach(function (): void {
    setupCMSEntities([EntityType::Contents, EntityType::Categories, EntityType::Contributors]);
});

/**
 * Approval capture is off for a console run, and the suite is one. Called once the fixtures exist: creating a
 * content outside the console takes a different path through the preset versioning.
 */
function relationsGuardAsHttpRequest(): void
{
    $app = App::getFacadeRoot();
    $mock = Mockery::mock($app)->makePartial();
    $mock->shouldReceive('runningInConsole')->andReturn(false);
    App::swap($mock);
}

afterEach(function (): void {
    Mockery::close();
});

/**
 * @param  list<string>  $contentPermissions
 */
function relationsGuardEditor(array $contentPermissions = ['select', 'update']): User
{
    $role = Role::factory()->create(['name' => 'relations_guard_' . uniqid(), 'guard_name' => 'web']);

    foreach ($contentPermissions as $operation) {
        $role->givePermissionTo(Permission::query()->firstOrCreate(['name' => PermissionName::forClass(Content::class, $operation), 'guard_name' => 'web']));
    }

    foreach ([Category::class, Tag::class] as $related) {
        $role->givePermissionTo(Permission::query()->firstOrCreate(['name' => PermissionName::forClass($related, 'select'), 'guard_name' => 'web']));
    }

    $user = User::factory()->create();
    $user->assignRole($role);

    return $user->fresh();
}

function relationsGuardUrl(): string
{
    return route('core.crud.replace', ['module' => 'cms', 'entity' => 'contents']);
}

/**
 * @return list<int>
 */
function relationsGuardCategoryIds(Content $content): array
{
    return $content->categories()->withoutGlobalScopes()->pluck('id')->sort()->values()->all();
}

it('captures a relations-only update of a live content from a writer who cannot approve, and changes nothing', function (): void {
    $content = Content::factory()->create(['valid_from' => now()->subDay(), 'valid_to' => null]);
    $category = Category::factory()->create();

    relationsGuardAsHttpRequest();

    $response = $this->actingAs(relationsGuardEditor())->patchJson(relationsGuardUrl(), [
        'id' => $content->id,
        'relations' => ['categories' => [$category->id]],
    ]);

    $response->assertStatus(Response::HTTP_ACCEPTED);
    expect(relationsGuardCategoryIds($content))->toBe([]);

    $modification = Modification::query()->where('modifiable_id', $content->id)->latest('id')->firstOrFail();

    expect($modification->modifications)->toHaveKey('relations')
        ->and($modification->modifications['relations']['original'])->toBe(['categories' => []])
        ->and($modification->modifications['relations']['modified'])->toBe(['categories' => [$category->id]]);
});

it('attaches the relations of a captured update when the modification is approved', function (): void {
    $content = Content::factory()->create(['valid_from' => now()->subDay(), 'valid_to' => null]);
    $category = Category::factory()->create();

    relationsGuardAsHttpRequest();

    $this->actingAs(relationsGuardEditor())->patchJson(relationsGuardUrl(), [
        'id' => $content->id,
        'relations' => ['categories' => [$category->id]],
    ])->assertStatus(Response::HTTP_ACCEPTED);

    $modification = Modification::query()->where('modifiable_id', $content->id)->latest('id')->firstOrFail();
    $content->fresh()->applyModificationChanges($modification, true);

    expect(relationsGuardCategoryIds($content))->toBe([$category->id]);
});

it('lets a writer who cannot approve reassign the relations of a draft', function (): void {
    $content = Content::factory()->create(['valid_from' => null, 'valid_to' => null]);
    $category = Category::factory()->create();

    relationsGuardAsHttpRequest();

    $this->actingAs(relationsGuardEditor())->patchJson(relationsGuardUrl(), [
        'id' => $content->id,
        'relations' => ['categories' => [$category->id]],
    ])->assertOk();

    expect(relationsGuardCategoryIds($content))->toBe([$category->id]);
});

it('lets a writer who can approve reassign the relations of a live content', function (): void {
    $content = Content::factory()->create(['valid_from' => now()->subDay(), 'valid_to' => null]);
    $category = Category::factory()->create();

    $actor = relationsGuardEditor(['select', 'update', 'approve']);
    relationsGuardAsHttpRequest();

    $this->actingAs($actor)->patchJson(relationsGuardUrl(), [
        'id' => $content->id,
        'relations' => ['categories' => [$category->id]],
    ])->assertOk();

    expect(relationsGuardCategoryIds($content))->toBe([$category->id]);
});

it('refuses a relations-only update of a content another user has locked', function (): void {
    $content = Content::factory()->create(['valid_from' => null, 'valid_to' => null]);
    $category = Category::factory()->create();

    // Written straight to the row: a login and logout here would end the session the request below acts as.
    $locked = new Locked();
    Content::query()->whereKey($content->id)->toBase()->update([
        $locked->lockedAtColumn() => now(),
        $locked->lockedByColumn() => User::factory()->create()->id,
    ]);

    relationsGuardAsHttpRequest();

    $response = $this->actingAs(relationsGuardEditor())->patchJson(relationsGuardUrl(), [
        'id' => $content->id,
        'relations' => ['categories' => [$category->id]],
    ]);

    $response->assertStatus(Response::HTTP_LOCKED);
    expect(relationsGuardCategoryIds($content))->toBe([]);
});

it('refuses a relations-only update of a content whose deletion waits for approval', function (): void {
    $content = Content::factory()->create(['valid_from' => now()->subDay(), 'valid_to' => null]);
    $category = Category::factory()->create();
    $editor = relationsGuardEditor(['select', 'update', 'delete', 'forceDelete']);

    relationsGuardAsHttpRequest();

    // The deletion of a live content by a writer who cannot approve is captured and waits.
    $this->actingAs($editor)->deleteJson(route('core.crud.delete', ['module' => 'cms', 'entity' => 'contents']), ['id' => $content->id]);

    $response = $this->actingAs($editor)->patchJson(relationsGuardUrl(), [
        'id' => $content->id,
        'relations' => ['categories' => [$category->id]],
    ]);

    $response->assertStatus(Response::HTTP_CONFLICT);
    expect(relationsGuardCategoryIds($content))->toBe([]);
});
