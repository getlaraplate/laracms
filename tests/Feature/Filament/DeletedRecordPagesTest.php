<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laraplate\CMS\Filament\Resources\Categories\Pages\EditCategory;
use Laraplate\CMS\Filament\Resources\Contents\ContentResource;
use Laraplate\CMS\Filament\Resources\Contents\Pages\EditContent;
use Laraplate\CMS\Filament\Resources\Contributors\Pages\EditContributor;
use Laraplate\CMS\Filament\Resources\Locations\Pages\EditLocation;
use Laraplate\CMS\Filament\Resources\Presets\Pages\EditPreset;
use Laraplate\CMS\Models\Category;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Models\Contributor;
use Laraplate\CMS\Models\Location;
use Laraplate\CMS\Models\Preset;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Approvals\Operation;
use Laraplate\Core\Filament\RelationManagers\MediaRelationManager;
use Laraplate\Core\Models\Media;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\User;
use Laraplate\Core\Tests\Support\BackofficeBrowser;
use Laraplate\Core\Tests\Support\DeletedRecordPagesAudit;
use Laraplate\Core\Tests\Support\HttpContext;
use Livewire\Livewire;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    setupCMSEntities();
    Filament::setCurrentPanel('admin');
});

function rowOf(Model $record): ?stdClass
{
    return DB::table($record->getTable())->where($record->getKeyName(), $record->getKey())->first();
}

function trashedRecord(Model $record): Model
{
    $record->delete();

    expect(rowOf($record)?->deleted_at)->not->toBeNull();

    return $record;
}

dataset('deleted cms records', [
    'a content' => [EditContent::class, fn (): Model => trashedRecord(Content::factory()->create())],
    'a category' => [EditCategory::class, fn (): Model => trashedRecord(Category::factory()->create())],
    'a contributor' => [EditContributor::class, fn (): Model => trashedRecord(Contributor::factory()->create())],
    'a location' => [EditLocation::class, fn (): Model => trashedRecord(Location::factory()->create())],
    'a preset' => [EditPreset::class, fn (): Model => trashedRecord(Preset::query()->create(['entity_id' => Preset::query()->firstOrFail()->entity_id, 'name' => 'deleted']))],
]);

it('restores a deleted record from its page', function (string $page, Model $record): void {
    BackofficeBrowser::signIn($record, 'select', 'restore');

    Livewire::test($page, ['record' => $record->getKey()])
        ->assertSuccessful()
        ->assertActionVisible('restore')
        ->assertActionHidden('forceDelete')
        ->assertActionHidden('delete')
        ->callAction('restore');

    expect(rowOf($record)?->deleted_at)->toBeNull();
})->with('deleted cms records');

it('deletes a deleted record for good from its page', function (string $page, Model $record): void {
    BackofficeBrowser::signIn($record, 'select', 'forceDelete');

    Livewire::test($page, ['record' => $record->getKey()])
        ->assertSuccessful()
        ->assertActionVisible('forceDelete')
        ->assertActionHidden('restore')
        ->callAction('forceDelete');

    expect(rowOf($record))->toBeNull();
})->with('deleted cms records');

it('does not find a deleted record for who may neither restore nor delete it for good', function (string $page, Model $record): void {
    BackofficeBrowser::signIn($record, 'select', 'insert', 'update', 'delete');

    Livewire::test($page, ['record' => $record->getKey()])->assertNotFound();
})->with('deleted cms records');

it('refuses the save of a deleted record from its page and shows its form disabled', function (string $page, Model $record): void {
    BackofficeBrowser::signIn($record, 'select', 'update', 'restore', 'forceDelete');
    $before = (array) rowOf($record);

    $component = Livewire::test($page, ['record' => $record->getKey()])->assertSuccessful();

    expect($component->instance()->getSchema('form')->isDisabled())->toBeTrue();
    $component->assertActionDoesNotExist(TestAction::make('save')->schemaComponent('form-actions', schema: 'content'))
        ->call('save')
        ->assertForbidden();

    // Opening the page takes no lease either.
    expect((array) rowOf($record))->toBe($before);
})->with('deleted cms records');

it('writes a deleted content only once it is restored from its page, through the panel', function (): void {
    $content = trashedRecord(Content::factory()->create());
    BackofficeBrowser::signIn($content, 'select', 'update', 'restore');
    $before = (array) rowOf($content);
    // The form does not fill `presettable_id`: choosing the preset again sets it.
    $updates = ['data.order_column' => 77, 'data.presettable_id' => $content->presettable_id];

    $opened = BackofficeBrowser::open(ContentResource::getUrl('edit', ['record' => $content->getKey()], panel: 'admin'))->assertOk();
    BackofficeBrowser::call(BackofficeBrowser::snapshot($opened), 'save', [...$updates, 'record_is_read_only' => false])->assertForbidden();

    expect((array) rowOf($content))->toBe($before);

    $restored = BackofficeBrowser::press(BackofficeBrowser::snapshot($opened), 'restore')->assertOk();

    // The restore moves the lock version on: the form must carry the new one, or its save would be a conflict.
    expect(rowOf($content)?->deleted_at)->toBeNull()
        ->and(rowOf($content)->lock_version)->toBeGreaterThan($before['lock_version'])
        ->and(rowOf($content)->locked_user_id)->not->toBeNull();

    $saved = BackofficeBrowser::call(BackofficeBrowser::snapshot($restored), 'save', $updates)->assertOk();

    expect(json_decode(BackofficeBrowser::snapshot($saved), true)['memo']['errors'])->toBe([])
        ->and(rowOf($content)->order_column)->toBe(77);
});

it('lets a colleague restore a record deleted from its page, and says when a lock refuses it', function (string $page, Model $record): void {
    $row = static fn (): ?stdClass => rowOf($record);
    DB::table($record->getTable())->where('id', $record->getKey())->update(['deleted_at' => null]);
    BackofficeBrowser::signIn($record, 'select', 'update', 'delete');
    $live = Livewire::test($page, ['record' => $record->getKey()]);
    expect($row()?->locked_user_id)->not->toBeNull();
    $live->callAction('delete');

    expect($row()?->deleted_at)->not->toBeNull()
        ->and($row()?->locked_user_id)->toBeNull();

    $holder = BackofficeBrowser::signIn($record);
    BackofficeBrowser::signIn($record, 'select', 'restore', 'forceDelete');
    DB::table($record->getTable())->where('id', $record->getKey())->update(['locked_at' => now(), 'locked_user_id' => $holder->getKey(), 'locked_until' => now()->addHour()]);

    foreach (['restore', 'forceDelete'] as $action) {
        Livewire::test($page, ['record' => $record->getKey()])
            ->callAction($action)
            ->assertSuccessful()
            ->assertNotified(__('app.locking.held.heading'));
        expect($row()?->deleted_at)->not->toBeNull();
    }

    DB::table($record->getTable())->where('id', $record->getKey())->update(['locked_at' => null, 'locked_user_id' => null, 'locked_until' => null]);
    Livewire::test($page, ['record' => $record->getKey()])->callAction('restore');

    expect($row()?->deleted_at)->toBeNull();
})->with([
    'a content' => [EditContent::class, fn (): Model => trashedRecord(Content::factory()->create())],
    'a category' => [EditCategory::class, fn (): Model => trashedRecord(Category::factory()->create())],
]);

it('still sends for approval the deletion of a content that somebody else holds', function (): void {
    // A draft, without a start of validity, needs no approval.
    $content = Content::factory()->create(['valid_from' => now()->subDay(), 'valid_to' => null]);
    // Not the user of the shipped panel: `*` on its guard also counts as the permission to approve.
    HttpContext::panelActorWithoutApproval($content);
    DB::table($content->getTable())->where('id', $content->getKey())->update(['locked_at' => now(), 'locked_user_id' => User::factory()->create()->getKey(), 'locked_until' => now()->addHour()]);
    $before = (array) rowOf($content);
    $requests = static fn (): int => Modification::query()->where('modifiable_id', $content->getKey())->where('operation', Operation::Delete->value)->count();

    Livewire::test(EditContent::class, ['record' => $content->getKey()])->call('unmountAction')->callAction('delete');

    expect($requests())->toBe(1)
        ->and((array) rowOf($content))->toBe($before);
});

it('leaves the media of a deleted content as they are, until it is restored', function (): void {
    $content = Content::factory()->create();
    $media = new Media();
    $media->forceFill([
        'collection_name' => 'default', 'name' => 'attached', 'file_name' => 'attached.pdf', 'mime_type' => 'application/pdf', 'disk' => 'public', 'conversions_disk' => 'public', 'size' => 1,
        'model_type' => $content->getMorphClass(), 'model_id' => $content->getKey(), 'custom_properties' => [], 'manipulations' => [], 'generated_conversions' => [], 'responsive_images' => [],
    ])->saveQuietly();
    DB::table($content->getTable())->where('id', $content->getKey())->update(['deleted_at' => now()]);
    BackofficeBrowser::signIn($content, 'select', 'update', 'restore');
    $description = static fn (): ?string => json_decode((string) DB::table($media->getTable())->where('id', $media->getKey())->value('custom_properties'), true)['description'] ?? null;

    $manager = Livewire::test(MediaRelationManager::class, ['ownerRecord' => Content::query()->withoutGlobalScopes()->findOrFail($content->getKey()), 'pageClass' => EditContent::class])
        ->loadTable()
        ->assertCanSeeTableRecords([$media])
        ->assertActionHidden(TestAction::make('edit')->table($media))
        ->call('mountAction', 'edit', [], ['table' => true, 'recordKey' => (string) $media->getKey()])
        ->set('mountedActions.0.data.description', 'written from the bin')
        ->call('callMountedAction');

    expect($description())->toBeNull();

    DB::table($content->getTable())->where('id', $content->getKey())->update(['deleted_at' => null]);
    $manager->dispatch('deleted-record-restored')
        ->callAction(TestAction::make('edit')->table($media), ['description' => 'written after the restore']);

    expect($description())->toBe('written after the restore');
});

it('opens deleted records read-only on each of these resources', function (string $page): void {
    expect(DeletedRecordPagesAudit::missingOn($page::getResource()))->toBe([]);
})->with([EditContent::class, EditCategory::class, EditContributor::class, EditLocation::class, EditPreset::class]);
