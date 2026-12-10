<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Modules\CMS\Casts\EntityType;
use Modules\CMS\Filament\Resources\Presets\Pages\ListPresets;
use Modules\CMS\Jobs\MigratePresetContentsJob;
use Modules\CMS\Models\Content;
use Modules\CMS\Models\Pivot\Presettable;
use Modules\CMS\Models\Preset;
use Modules\CMS\Tests\TestCase;
use Modules\Core\Models\Role;
use Modules\Core\Models\User;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    if (! class_exists(App\Models\User::class)) {
        class_alias(User::class, App\Models\User::class);
    }

    setupCMSEntities([EntityType::Contents]);
});

/**
 * Bumps the contents preset to a new version and returns [preset, old presettable id, new presettable id].
 *
 * @return array{0: Preset, 1: int, 2: int}
 */
function bump_contents_preset_version(): array
{
    $preset = Preset::query()->where('name', 'default')->firstOrFail();
    $old = (int) Presettable::query()->where('preset_id', $preset->id)->latest('version')->firstOrFail()->id;
    $new = (int) $preset->createFieldsVersion()->id;

    return [$preset, $old, $new];
}

it('migrates 2,500 contents to the active version with 3 update statements', function (): void {
    Content::factory()->create();
    $template = (array) DB::table((new Content())->getTable())->first();
    $rows = [];

    foreach (range(1, 2499) as $i) {
        $copy = $template;
        unset($copy['id'], $copy['is_deleted']);
        $rows[] = $copy;
    }

    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table((new Content())->getTable())->insert($chunk);
    }

    [$preset, $old, $new] = bump_contents_preset_version();

    DB::enableQueryLog();
    (new MigratePresetContentsJob((int) $preset->id))->handle();
    $updates = collect(DB::getQueryLog())->filter(static fn (array $query): bool => str_starts_with($query['query'], 'update'))->count();
    DB::disableQueryLog();

    expect($updates)->toBe(3)
        ->and(Content::query()->withoutGlobalScopes()->where('presettable_id', $new)->count())->toBe(2500)
        ->and(Content::query()->withoutGlobalScopes()->where('presettable_id', $old)->count())->toBe(0);

    DB::flushQueryLog();
    (new MigratePresetContentsJob((int) $preset->id))->handle();
    $again = collect(DB::getQueryLog())->filter(static fn (array $query): bool => str_starts_with($query['query'], 'update'))->count();
    DB::disableQueryLog();

    expect($again)->toBe(0);
});

it('is unique per preset and stays below the supervisor timeout', function (): void {
    $job = new MigratePresetContentsJob(5);

    expect($job)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($job->uniqueId())->toBe('5')
        ->and($job->timeout)->toBeLessThan(90)
        ->and($job->uniqueFor)->toBeGreaterThanOrEqual(3600);
});

it('the table action pushes one job, runs no update and notifies, and the visibility costs one query for the page', function (): void {
    /** @var App\Models\User $admin */
    $admin = App\Models\User::query()->create(User::factory()->raw([
        'email' => 'cms-presets-migrate-' . uniqid() . '@example.com',
        'password' => 'Aa1!FilamentAdminPass',
    ]));
    $admin->roles()->attach(Role::factory()->create(['name' => 'cms-presets-migrate-' . uniqid()]));
    $this->actingAs($admin);

    Content::factory()->create();
    [$preset] = bump_contents_preset_version();

    foreach (range(1, 5) as $i) {
        Preset::query()->create(['entity_id' => $preset->entity_id, 'name' => 'extra-' . $i]);
    }

    Queue::fake();
    DB::enableQueryLog();
    $component = Livewire::test(ListPresets::class)->assertSuccessful();
    $visibility = collect(DB::getQueryLog())->filter(static fn (array $query): bool => str_contains($query['query'], 'max(active.version)'))->count();
    DB::flushQueryLog();
    $component->assertTableActionVisible('migrate', $preset);
    $visibility = collect(DB::getQueryLog())->filter(static fn (array $query): bool => str_contains($query['query'], 'max(active.version)'))->count();
    DB::flushQueryLog();

    $component->callTableAction('migrate', $preset);
    $updates = collect(DB::getQueryLog())->filter(static fn (array $query): bool => str_starts_with($query['query'], 'update'))->count();
    DB::disableQueryLog();

    expect($visibility)->toBe(1)
        ->and($updates)->toBe(0);
    Queue::assertPushed(MigratePresetContentsJob::class, static fn (MigratePresetContentsJob $job): bool => $job->presetId === (int) $preset->id);
    Queue::assertPushed(MigratePresetContentsJob::class, 1);
    $component->assertNotified();
});
