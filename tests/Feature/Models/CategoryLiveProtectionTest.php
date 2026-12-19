<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Laraplate\CMS\Models\Category;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Models\User;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $modifications
 */
function categoryRequiresApproval(array $modifications): bool
{
    $method = new ReflectionMethod(Category::class, 'requiresApprovalWhen');
    $method->setAccessible(true);

    return (bool) $method->invoke(new Category(), $modifications);
}

beforeEach(function (): void {
    $app = App::getFacadeRoot();
    $mock = Mockery::mock($app)->makePartial();
    $mock->shouldReceive('runningInConsole')->andReturn(false);
    App::swap($mock);

    Auth::login(User::factory()->create());
});

afterEach(function (): void {
    Mockery::close();
});

it('requires approval when a validity date is set', function (): void {
    expect(categoryRequiresApproval(['valid_to' => now()->subDay()]))->toBeTrue();
});

it('requires approval when the end date is cleared', function (): void {
    expect(categoryRequiresApproval(['valid_to' => null]))->toBeTrue();
});

it('requires approval when the start date is cleared', function (): void {
    expect(categoryRequiresApproval(['valid_from' => null]))->toBeTrue();
});

it('does not require approval for a change outside the validity dates', function (): void {
    expect(categoryRequiresApproval(['name' => 'Changed']))->toBeFalse();
});
