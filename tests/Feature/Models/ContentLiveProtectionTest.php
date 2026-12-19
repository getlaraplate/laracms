<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $modifications
 */
function contentRequiresApproval(Content $content, array $modifications): bool
{
    $method = new ReflectionMethod(Content::class, 'requiresApprovalWhen');
    $method->setAccessible(true);

    return (bool) $method->invoke($content, $modifications);
}

beforeEach(function (): void {
    $app = App::getFacadeRoot();
    $mock = Mockery::mock($app)->makePartial();
    $mock->shouldReceive('runningInConsole')->andReturn(false);
    App::swap($mock);
});

afterEach(function (): void {
    Mockery::close();
});

it('does not require approval for unpublished content edits', function (): void {
    $user = User::factory()->create();
    Auth::login($user);

    $content = new Content([
        'valid_from' => null,
        'valid_to' => null,
    ]);

    expect(contentRequiresApproval($content, ['title' => 'Changed']))->toBeFalse();
});

it('requires approval for live content edits without approve permission', function (): void {
    $user = User::factory()->create();
    Auth::login($user);

    $content = new Content([
        'valid_from' => now()->subDay(),
        'valid_to' => null,
    ]);

    expect(contentRequiresApproval($content, ['title' => 'Changed']))->toBeTrue();
});

it('requires approval for scheduled content edits without approve permission', function (): void {
    $user = User::factory()->create();
    Auth::login($user);

    $content = new Content([
        'valid_from' => now()->addDay(),
        'valid_to' => null,
    ]);

    expect(contentRequiresApproval($content, ['title' => 'Changed']))->toBeTrue();
});

it('does not require approval for expired content edits', function (): void {
    $user = User::factory()->create();
    Auth::login($user);

    $content = new Content([
        'valid_from' => now()->subDays(10),
        'valid_to' => now()->subDay(),
    ]);

    expect(contentRequiresApproval($content, ['title' => 'Changed']))->toBeFalse();
});

it('does not require approval for live edits when user can approve the table', function (): void {
    $user = User::factory()->create();
    $role = Role::findOrCreate('superadmin', 'web');
    $user->assignRole($role);
    Auth::login($user);

    $content = new Content([
        'valid_from' => now()->subDay(),
        'valid_to' => null,
    ]);

    expect(contentRequiresApproval($content, ['title' => 'Changed']))->toBeFalse();
});

it('requires approval to unpublish a live content, whose new dates no longer say it is live', function (): void {
    Auth::login(User::factory()->create());

    $content = new Content(['valid_from' => now()->subDay(), 'valid_to' => null]);
    $content->exists = true;
    $content->syncOriginal();
    $content->valid_to = now()->subMinute();

    expect(contentRequiresApproval($content, $content->getDirty()))->toBeTrue();
});

it('requires approval to withdraw the date of a scheduled content', function (): void {
    Auth::login(User::factory()->create());

    $content = new Content(['valid_from' => now()->addDay(), 'valid_to' => null]);
    $content->exists = true;
    $content->syncOriginal();
    $content->valid_from = null;

    expect(contentRequiresApproval($content, $content->getDirty()))->toBeTrue();
});

it('does not require approval to edit an expired content that stays expired', function (): void {
    Auth::login(User::factory()->create());

    $content = new Content(['valid_from' => now()->subDays(10), 'valid_to' => now()->subDay()]);
    $content->exists = true;
    $content->syncOriginal();
    $content->valid_to = now()->subHours(2);

    expect(contentRequiresApproval($content, $content->getDirty()))->toBeFalse();
});
