<?php

declare(strict_types=1);

use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laraplate\CMS\Casts\EntityType;
use Laraplate\CMS\Filament\Resources\Presets\Pages\ListPresets;
use Laraplate\CMS\Jobs\MigratePresetContentsJob;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Models\Pivot\Presettable;
use Laraplate\CMS\Models\Preset;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Livewire\Livewire;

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

/**
 * Copies the first content row until the contents table holds `$total` rows.
 */
function replicate_contents(int $total): void
{
    $table = (new Content())->getTable();
    $template = (array) DB::table($table)->first();
    $rows = [];

    foreach (range(2, $total) as $ignored) {
        $copy = $template;
        unset($copy['id'], $copy['is_deleted']);
        $rows[] = $copy;
    }

    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table($table)->insert($chunk);
    }
}

function count_statements(string $prefix, string $contains = ''): int
{
    return collect(DB::getQueryLog())->filter(static fn (array $query): bool => str_starts_with($query['query'], $prefix) && str_contains($query['query'], $contains))->count();
}

function sign_in_preset_admin(): void
{
    /** @var App\Models\User $admin */
    $admin = App\Models\User::query()->create(User::factory()->raw([
        'email' => 'cms-presets-migrate-' . uniqid() . '@example.com',
        'password' => 'Aa1!FilamentAdminPass',
    ]));
    $admin->roles()->attach(Role::factory()->create(['name' => 'cms-presets-migrate-' . uniqid()]));
    test()->actingAs($admin);
}

it('migrates 2,500 contents to the active version with 3 update statements', function (): void {
    Content::factory()->create();
    replicate_contents(2500);
    [$preset, $old, $new] = bump_contents_preset_version();

    DB::enableQueryLog();
    (new MigratePresetContentsJob((int) $preset->id))->handle();
    $updates = count_statements('update');

    expect($updates)->toBe(3)
        ->and(Content::query()->withoutGlobalScopes()->where('presettable_id', $new)->count())->toBe(2500)
        ->and(Content::query()->withoutGlobalScopes()->where('presettable_id', $old)->count())->toBe(0);

    DB::flushQueryLog();
    (new MigratePresetContentsJob((int) $preset->id))->handle();

    expect(count_statements('update'))->toBe(0);
    DB::disableQueryLog();
});

it('completes a preset larger than its chunk budget across several dispatches', function (): void {
    Content::factory()->create();
    replicate_contents(2500);
    [$preset, , $new] = bump_contents_preset_version();
    Queue::fake();

    $job = new MigratePresetContentsJob((int) $preset->id, maxChunks: 1);
    $runs = 0;

    while ($job !== null) {
        Cache::lock(UniqueLock::getKey($job))->forceRelease();
        $job->handle();
        $runs++;
        $pushed = Queue::pushed(MigratePresetContentsJob::class);
        $job = $runs <= $pushed->count() ? $pushed->last() : null;
    }

    expect($runs)->toBe(3)
        ->and(Content::query()->withoutGlobalScopes()->where('presettable_id', $new)->count())->toBe(2500);
});

it('leaves a trashed content on its old version', function (): void {
    $kept = Content::factory()->create();
    $trashed = Content::factory()->create();
    [$preset, $old, $new] = bump_contents_preset_version();
    DB::table((new Content())->getTable())->where('id', $trashed->id)->update(['deleted_at' => now()]);

    $moved = $preset->migrateRelatedModelsToLastVersion();

    expect($moved)->toBe(1)
        ->and($preset->countRelatedModelsToMigrate())->toBe(0)
        ->and((int) DB::table((new Content())->getTable())->where('id', $kept->id)->value('presettable_id'))->toBe($new)
        ->and((int) DB::table((new Content())->getTable())->where('id', $trashed->id)->value('presettable_id'))->toBe($old);
});

it('chains its runs through the unique-until-processing and overlap guards, under the supervisor timeout', function (): void {
    $job = new MigratePresetContentsJob(5);

    expect($job)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and($job->uniqueId())->toBe('5')
        ->and($job->middleware()[0])->toBeInstanceOf(WithoutOverlapping::class)
        ->and($job->timeout)->toBeLessThan(90)
        ->and(MigratePresetContentsJob::TIME_BUDGET_SECONDS)->toBeLessThan(90)
        ->and($job->retryUntil()->getTimestamp())->toBeGreaterThan(now()->getTimestamp());
});

it('reports a preset as active while its unique or its overlap lock is held', function (): void {
    $job = new MigratePresetContentsJob(9);

    expect(MigratePresetContentsJob::isActiveFor(9))->toBeFalse();

    $unique = Cache::lock(UniqueLock::getKey($job), 60);
    $unique->get();
    expect(MigratePresetContentsJob::isActiveFor(9))->toBeTrue();
    $unique->release();

    $overlap = Cache::lock((new WithoutOverlapping('9'))->getLockKey($job), 60);
    $overlap->get();
    expect(MigratePresetContentsJob::isActiveFor(9))->toBeTrue()
        ->and(MigratePresetContentsJob::isActiveFor(10))->toBeFalse();
    $overlap->release();
});

it('the table action pushes one job, runs no update and notifies', function (): void {
    sign_in_preset_admin();
    Content::factory()->create();
    [$preset] = bump_contents_preset_version();
    Queue::fake();

    DB::enableQueryLog();
    $component = Livewire::test(ListPresets::class)->callTableAction('migrate', $preset);
    $updates = count_statements('update');
    DB::disableQueryLog();

    expect($updates)->toBe(0);
    Queue::assertPushed(MigratePresetContentsJob::class, 1);
    Queue::assertPushed(MigratePresetContentsJob::class, static fn (MigratePresetContentsJob $job): bool => $job->presetId === (int) $preset->id);
    $component->assertNotified(__('cms.messages.migrateContentsQueued'));
});

it('the table action says a migration is already running instead of queueing another', function (): void {
    sign_in_preset_admin();
    Content::factory()->create();
    [$preset] = bump_contents_preset_version();
    Queue::fake();
    Cache::lock(UniqueLock::getKey(new MigratePresetContentsJob((int) $preset->id)), 60)->get();

    $component = Livewire::test(ListPresets::class)->callTableAction('migrate', $preset);

    Queue::assertNothingPushed();
    $component->assertNotified(__('cms.messages.migrateContentsAlreadyRunning'));
});

it('hides the action of a preset whose only old-version contents are trashed', function (): void {
    sign_in_preset_admin();
    $trashed = Content::factory()->create();
    [$preset] = bump_contents_preset_version();
    DB::table((new Content())->getTable())->where('id', $trashed->id)->update(['deleted_at' => now()]);

    Livewire::test(ListPresets::class)->assertTableActionHidden('migrate', $preset);
});

it('computes the action visibility of a page of 20 presets with one query during the render', function (): void {
    sign_in_preset_admin();
    Content::factory()->create();
    [$preset] = bump_contents_preset_version();

    foreach (range(1, 19) as $i) {
        Preset::query()->create(['entity_id' => $preset->entity_id, 'name' => 'extra-' . $i]);
    }

    DB::enableQueryLog();
    $component = Livewire::test(ListPresets::class)->loadTable()->assertSuccessful();
    $visibility = count_statements('select', 'max(active.version)');
    DB::disableQueryLog();

    $component->assertTableActionVisible('migrate', $preset);

    expect($visibility)->toBe(1);
});
