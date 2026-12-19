<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\CMS\Casts\EntityType;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Support\PermissionName;
use Symfony\Component\HttpFoundation\Response;

uses(TestCase::class, RefreshDatabase::class);

/**
 * `publish` is the right to change when a record is live. The approval decides whether a change takes effect; this
 * permission decides who may ask for it, so it is checked wherever a write carries a validity date.
 */
beforeEach(function (): void {
    setupCMSEntities([EntityType::Contents]);
});

/**
 * @param  list<string>  $operations
 */
function publishPermissionEditor(array $operations): User
{
    $role = Role::factory()->create(['name' => 'publish_permission_' . uniqid(), 'guard_name' => 'web']);

    foreach ($operations as $operation) {
        $role->givePermissionTo(Permission::query()->firstOrCreate(['name' => PermissionName::forClass(Content::class, $operation), 'guard_name' => 'web']));
    }

    $user = User::factory()->create();
    $user->assignRole($role);

    return $user->fresh();
}

function publishPermissionUrl(): string
{
    return route('core.crud.replace', ['module' => 'cms', 'entity' => 'contents']);
}

it('refuses a change of the validity dates to a writer without the publish permission', function (): void {
    $content = Content::factory()->create(['valid_from' => null, 'valid_to' => null]);

    $this->actingAs(publishPermissionEditor(['select', 'update']))
        ->patchJson(publishPermissionUrl(), ['id' => $content->id, 'valid_from' => now()->subDay()->toIso8601String()])
        ->assertStatus(Response::HTTP_FORBIDDEN);

    expect($content->fresh()->valid_from)->toBeNull();
});

it('lets the holder of the publish permission set the validity dates', function (): void {
    $content = Content::factory()->create(['valid_from' => null, 'valid_to' => null]);

    $this->actingAs(publishPermissionEditor(['select', 'update', 'publish']))
        ->patchJson(publishPermissionUrl(), ['id' => $content->id, 'valid_from' => now()->subDay()->toIso8601String()])
        ->assertSuccessful();

    expect($content->fresh()->valid_from)->not->toBeNull();
});

it('does not ask for the publish permission when the request leaves the dates as they are', function (): void {
    $content = Content::factory()->create(['valid_from' => now()->subDay(), 'valid_to' => null]);

    $this->actingAs(publishPermissionEditor(['select', 'update']))
        ->patchJson(publishPermissionUrl(), ['id' => $content->id, 'valid_from' => $content->valid_from->toIso8601String(), 'valid_to' => null])
        ->assertSuccessful();
});

it('rejects a validity date that is not a date', function (): void {
    $content = Content::factory()->create();

    $this->actingAs(publishPermissionEditor(['select', 'update', 'publish']))
        ->patchJson(publishPermissionUrl(), ['id' => $content->id, 'valid_to' => 'not a date'])
        ->assertUnprocessable();
});

/**
 * @return array<string, mixed>
 */
function publishPermissionNewContent(bool $withDate): array
{
    $model = Content::factory()->create();
    $payload = [
        'entity_id' => $model->entity_id,
        'presettable_id' => $model->presettable_id,
        'translations' => [['locale' => Laraplate\Core\Helpers\LocaleContext::getDefault(), 'title' => 'Jazz', 'slug' => 'jazz']],
    ];

    return $withDate ? $payload + ['valid_from' => now()->subDay()->toIso8601String()] : $payload;
}

it('asks for the publish permission when a new content is created with a validity date', function (): void {
    $this->actingAs(publishPermissionEditor(['select', 'insert']))
        ->postJson(route('core.crud.insert', ['module' => 'cms', 'entity' => 'contents']), publishPermissionNewContent(true))
        ->assertStatus(Response::HTTP_FORBIDDEN);
});

it('does not ask for it when a new content is created as a draft', function (): void {
    $this->actingAs(publishPermissionEditor(['select', 'insert']))
        ->postJson(route('core.crud.insert', ['module' => 'cms', 'entity' => 'contents']), publishPermissionNewContent(false))
        ->assertSuccessful();
});
