<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Laraplate\CMS\Casts\EntityType;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Support\PermissionName;
use Symfony\Component\HttpFoundation\Response;

uses(TestCase::class, RefreshDatabase::class);

/**
 * The translations of a content are part of the aggregate the CRUD writes: sent with an update they are stored, and
 * on a live content they wait for approval like any other change, since nothing on the root itself is dirty.
 */
beforeEach(function (): void {
    setupCMSEntities([EntityType::Contents, EntityType::Categories]);
});

function translationsWriteAsHttpRequest(): void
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
 * @param  list<string>  $operations
 */
function translationsWriteEditor(array $operations = ['select', 'update']): User
{
    $role = Role::factory()->create(['name' => 'translations_write_' . uniqid(), 'guard_name' => 'web']);

    foreach ($operations as $operation) {
        $role->givePermissionTo(Permission::query()->firstOrCreate(['name' => PermissionName::forClass(Content::class, $operation), 'guard_name' => 'web']));
    }

    $user = User::factory()->create();
    $user->assignRole($role);

    return $user->fresh();
}

function translationsWriteUrl(): string
{
    return route('core.crud.replace', ['module' => 'cms', 'entity' => 'contents']);
}

function translationsWriteTitle(Content $content): string
{
    return (string) $content->translations()->where('locale', LocaleContext::getDefault())->value('title');
}

/**
 * @return array<string, mixed>
 */
function translationsWritePayload(Content $content, string $title): array
{
    return [
        'id' => $content->id,
        'translations' => [['locale' => LocaleContext::getDefault(), 'title' => $title, 'slug' => 'a-new-slug']],
    ];
}

it('stores the translations sent with an update of a draft content', function (): void {
    $content = Content::factory()->create(['valid_from' => null, 'valid_to' => null]);

    translationsWriteAsHttpRequest();

    $response = $this->actingAs(translationsWriteEditor())->patchJson(translationsWriteUrl(), translationsWritePayload($content, 'A new title'));

    $response->assertOk();
    expect(translationsWriteTitle($content))->toBe('A new title')
        ->and((string) $response->json('error'))->not->toContain('translations');
});

it('captures a translation-only update of a live content from a writer who cannot approve', function (): void {
    $content = Content::factory()->create(['valid_from' => now()->subDay(), 'valid_to' => null]);
    $before = translationsWriteTitle($content);

    translationsWriteAsHttpRequest();

    $this->actingAs(translationsWriteEditor())
        ->patchJson(translationsWriteUrl(), translationsWritePayload($content, 'Taken live without approval'))
        ->assertStatus(Response::HTTP_ACCEPTED);

    $modification = Modification::query()->where('modifiable_id', $content->id)->latest('id')->first();

    expect(translationsWriteTitle($content))->toBe($before)
        ->and($modification)->not->toBeNull()
        ->and($modification->modifications)->toHaveKey('translations');
});

it('writes the translations of a live content when the writer can approve', function (): void {
    $content = Content::factory()->create(['valid_from' => now()->subDay(), 'valid_to' => null]);
    $actor = translationsWriteEditor(['select', 'update', 'approve']);

    translationsWriteAsHttpRequest();

    $this->actingAs($actor)->patchJson(translationsWriteUrl(), translationsWritePayload($content, 'Approved by the writer'))->assertOk();

    expect(translationsWriteTitle($content))->toBe('Approved by the writer');
});

it('captures the translations of a mixed edit together with its columns, and applies both when approved', function (): void {
    $content = Content::factory()->create(['valid_from' => now()->subDay(), 'valid_to' => null]);
    $actor = translationsWriteEditor(['select', 'update', 'publish']);
    $payload = translationsWritePayload($content, 'Mixed edit') + ['valid_to' => now()->addDay()->toIso8601String()];

    translationsWriteAsHttpRequest();

    $this->actingAs($actor)->patchJson(translationsWriteUrl(), $payload)->assertStatus(Response::HTTP_ACCEPTED);

    $modification = Modification::query()->where('modifiable_id', $content->id)->latest('id')->firstOrFail();

    expect($modification->modifications)->toHaveKeys(['valid_to', 'translations']);

    $content->fresh()->applyModificationChanges($modification, true);

    expect(translationsWriteTitle($content))->toBe('Mixed edit')
        ->and($content->fresh()->valid_to)->not->toBeNull();
});

it('raises the lock version of a content whose translations alone changed, with versioning off', function (): void {
    $content = Content::factory()->create(['valid_from' => null, 'valid_to' => null]);
    $before = (int) $content->fresh()->lock_version;

    translationsWriteAsHttpRequest();

    $this->actingAs(translationsWriteEditor())->patchJson(translationsWriteUrl(), translationsWritePayload($content, 'Second editor'))->assertOk();

    expect((int) $content->fresh()->lock_version)->toBe($before + 1);
});

it('refuses a translation in a locale the application does not have', function (): void {
    $content = Content::factory()->create(['valid_from' => null, 'valid_to' => null]);
    $payload = ['id' => $content->id, 'translations' => [['locale' => 'xx', 'title' => 'Nowhere', 'slug' => 'nowhere']]];

    translationsWriteAsHttpRequest();

    $this->actingAs(translationsWriteEditor())->patchJson(translationsWriteUrl(), $payload)->assertStatus(Response::HTTP_BAD_REQUEST);

    expect($content->translations()->where('locale', 'xx')->exists())->toBeFalse();
});

it('stores the translations and the relations sent with the creation of a content', function (): void {
    $source = Content::factory()->create();
    $category = Laraplate\CMS\Models\Category::factory()->create();

    $role = Role::factory()->create(['name' => 'translations_write_insert', 'guard_name' => 'web']);

    foreach ([[Content::class, 'select'], [Content::class, 'insert'], [Laraplate\CMS\Models\Category::class, 'select']] as [$class, $operation]) {
        $role->givePermissionTo(Permission::query()->firstOrCreate(['name' => PermissionName::forClass($class, $operation), 'guard_name' => 'web']));
    }

    $writer = User::factory()->create();
    $writer->assignRole($role);

    $response = $this->actingAs($writer->fresh())->postJson(route('core.crud.insert', ['module' => 'cms', 'entity' => 'contents']), [
        'entity_id' => $source->entity_id,
        'presettable_id' => $source->presettable_id,
        'translations' => [['locale' => LocaleContext::getDefault(), 'title' => 'Created with its text', 'slug' => 'created-with-its-text']],
        'relations' => ['categories' => [$category->id]],
    ]);

    $response->assertCreated();

    $created = Content::query()->withoutGlobalScopes()->whereKeyNot($source->id)->latest('id')->firstOrFail();

    expect(translationsWriteTitle($created))->toBe('Created with its text')
        ->and($created->categories()->withoutGlobalScopes()->pluck('id')->all())->toBe([$category->id]);
});
