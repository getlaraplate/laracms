<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Pivot\Taggable;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\PermissionName;
use Spatie\Permission\PermissionRegistrar;

uses(TestCase::class, RefreshDatabase::class);

/*
 * The tags belong to Core: `core/tags` is the full list and the place where tags are written, `cms/tags` lists the
 * tags of the CMS records and writes nothing. Both ask for the permissions of `core_tags`.
 */

beforeEach(function (): void {
    config(['scout.driver' => 'null']);
    setupCMSEntities();
    $this->locale = LocaleContext::getDefault();

    $this->content = Content::factory()->create(['valid_from' => now()->subDay(), 'valid_to' => null]);
    $this->used = Tag::factory()->create();
    $this->unused = Tag::factory()->create();
    $this->content->tags()->sync([$this->used->id]);
});

/**
 * Logs in a user whose role holds the given operations on the tags, by the name the permissions have in the database.
 *
 * @param  list<string>  $operations
 */
function actAsTagsUser(array $operations): void
{
    test()->flushSession();
    auth()->forgetGuards();
    $role = Role::factory()->create(['name' => 'tags_user_' . uniqid(), 'guard_name' => 'web']);

    foreach ($operations as $operation) {
        $role->givePermissionTo(Permission::findOrCreate('default.core_tags.' . $operation, 'web'));
    }

    $user = User::factory()->create();
    $user->assignRole($role);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    test()->actingAs($user->fresh());
}

/**
 * @return array<string, mixed>
 */
function jazzTag(string $locale): array
{
    return ['translations' => [['locale' => $locale, 'name' => 'Jazz', 'slug' => 'jazz']]];
}

function listTags(string $module): TestResponse
{
    return test()->getJson(route('core.crud.list', ['module' => $module, 'entity' => 'tags']));
}

it('creates a tag through core/tags, whose model rules carry a rule object', function (): void {
    actAsTagsUser(['select', 'insert']);

    $this->postJson(route('core.crud.insert', ['module' => 'core', 'entity' => 'tags']), jazzTag($this->locale))->assertSuccessful();

    expect(Tag::findByIdentity('Jazz'))->not->toBeNull();
});

it('refuses an insert on cms/tags, whatever the permissions', function (): void {
    actAsTagsUser(['select', 'insert']);
    $tags = Tag::query()->withoutGlobalScopes()->count();

    $this->postJson(route('core.crud.insert', ['module' => 'cms', 'entity' => 'tags']), jazzTag($this->locale))->assertForbidden();

    expect(Tag::query()->withoutGlobalScopes()->count())->toBe($tags);
});

it('lists on cms/tags the tags of a content and not a tag of nothing', function (): void {
    actAsTagsUser(['select']);

    expect(listTags('cms')->assertOk()->json('data.*.id'))->toBe([$this->used->id])
        ->and(listTags('core')->assertOk()->json('data.*.id'))->toEqualCanonicalizing([$this->used->id, $this->unused->id]);
});

it('does not list on cms/tags a tag only another module uses', function (): void {
    Taggable::query()->insert(['tag_id' => $this->unused->id, 'taggable_type' => User::class, 'taggable_id' => User::factory()->create()->id]);
    actAsTagsUser(['select']);

    expect(listTags('cms')->assertOk()->json('data.*.id'))->toBe([$this->used->id]);
    $this->getJson(route('core.crud.detail', ['module' => 'cms', 'entity' => 'tags', 'id' => $this->used->id]))->assertOk();
    $this->getJson(route('core.crud.detail', ['module' => 'cms', 'entity' => 'tags', 'id' => $this->unused->id]))->assertNotFound();
});

it('refuses a role without the grant on tags after a permission refresh', function (): void {
    Artisan::call('permission:refresh', ['--quiet' => true]);

    expect(PermissionName::forClass(Tag::class, 'select'))->toBe('default.core_tags.select')
        ->and(Permission::query()->where('name', 'default.core_tags.select')->where('guard_name', 'web')->exists())->toBeTrue()
        ->and(Permission::query()->where('name', 'like', '%cms\_tag%')->exists())->toBeFalse();

    actAsTagsUser([]);
    listTags('cms')->assertForbidden();
    listTags('core')->assertForbidden();

    actAsTagsUser(['select']);
    listTags('cms')->assertOk();
    listTags('core')->assertOk();
});
