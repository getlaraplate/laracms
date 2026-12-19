<?php

declare(strict_types=1);

use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laraplate\CMS\Casts\EntityType;
use Laraplate\CMS\Filament\Resources\Contents\ContentResource;
use Laraplate\CMS\Filament\Resources\Contents\Pages\ListContents;
use Laraplate\CMS\Models\Content;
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

    /** @var App\Models\User $admin */
    $admin = App\Models\User::query()->create(User::factory()->raw([
        'email' => 'cms-contents-eager-' . uniqid() . '@example.com',
        'password' => 'Aa1!FilamentAdminPass',
    ]));
    $admin->roles()->attach(Role::factory()->create(['name' => 'cms-contents-eager-' . uniqid()]));

    $this->actingAs($admin);
});

it('lists contents without loading categories or contributors, which no column renders', function (): void {
    Content::factory()->count(3)->create();

    DB::enableQueryLog();
    Livewire::test(ListContents::class)->assertSuccessful();

    $sql = collect(DB::getQueryLog())->pluck('query')->implode("\n");

    expect($sql)->not->toContain('cms_contributors')
        ->and($sql)->not->toContain('categorizables')
        ->and($sql)->not->toContain('core_taxonomies');
});

it('declares no eager load of categories or contributors on the resource table query', function (): void {
    $table = Table::make($this->createStub(HasTable::class));
    $table->query(static fn () => Content::query());

    $query = ContentResource::table($table)->getQuery();

    expect(array_keys($query->getEagerLoads()))->not->toContain('categories')
        ->and(array_keys($query->getEagerLoads()))->not->toContain('contributors')
        ->and(array_keys($query->getEagerLoads()))->toContain('media', 'translation', 'translations');
});
