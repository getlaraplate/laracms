<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Laraplate\CMS\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

use Illuminate\Support\Facades\Event;
use Laraplate\CMS\Models\Comment;
use Laraplate\CMS\Models\ContentRating;
use Laraplate\Core\Events\ModificationApproved;
use Laraplate\Core\Events\ModificationRequiresModeration;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\CrudApiExposure;
use Laraplate\Core\Tests\Support\Unattended;

beforeEach(function (): void {
    CrudApiExposure::enable();
    Config::set('app.locale', 'en');
    Laraplate\Core\Helpers\LocaleContext::set('en');
    $this->content = createMinimalTestContentForComments();
    $this->author = User::factory()->create();
    $this->moderator = User::factory()->create();
    $this->moderator->assignRole(Role::findOrCreate('superadmin', 'web'));
    $this->actingAs($this->author);
});

it('does not list pending comments until approved', function (): void {
    $comment = new Comment([
        'content_id' => $this->content->id,
        'user_id' => $this->author->id,
    ]);
    $comment->body = 'Awaiting approval';
    $comment->save();

    expect(Comment::query()->count())->toBe(0)
        ->and(Modification::query()->where('modifiable_type', Comment::class)->where('active', true)->exists())->toBeTrue()
        ->and($comment->pendingModification()?->modifications['body']['modified'] ?? null)->toBe('Awaiting approval');
});

it('dispatches ModificationRequiresModeration when modification is created', function (): void {
    Event::fake([ModificationRequiresModeration::class]);

    $comment = new Comment([
        'content_id' => $this->content->id,
        'user_id' => $this->author->id,
    ]);
    $comment->body = 'Trigger event';
    $comment->save();

    Event::assertDispatched(ModificationRequiresModeration::class);
});

it('publishes comment after human approval', function (): void {
    $comment = new Comment([
        'content_id' => $this->content->id,
        'user_id' => $this->author->id,
    ]);
    $comment->body = 'Human approved';
    $comment->save();

    $modification = Modification::query()
        ->where('modifiable_type', Comment::class)
        ->where('active', true)
        ->firstOrFail();

    $this->actingAs($this->moderator);
    $this->moderator->approve($modification, 'Looks good');

    expect(Comment::query()->count())->toBe(1)
        ->and(Comment::query()->first()?->body)->toBe('Human approved');

    expect($modification->fresh()?->active)->toBeFalsy();
});

it('never publishes comment after disapproval', function (): void {
    $comment = new Comment([
        'content_id' => $this->content->id,
        'user_id' => $this->author->id,
    ]);
    $comment->body = 'Rejected comment';
    $comment->save();

    $modification = Modification::query()
        ->where('modifiable_type', Comment::class)
        ->where('active', true)
        ->firstOrFail();

    $this->actingAs($this->moderator);
    $this->moderator->disapprove($modification);

    expect(Comment::query()->count())->toBe(0);
});

it('creates content rating when comment is approved with rating_score', function (): void {
    $comment = new Comment([
        'content_id' => $this->content->id,
        'user_id' => $this->author->id,
    ]);
    $comment->body = 'Great article';
    $comment->rating_score = 5;
    $comment->save();

    $modification = Modification::query()
        ->where('modifiable_type', Comment::class)
        ->where('active', true)
        ->firstOrFail();

    expect($modification->modifications)->toHaveKey('rating_score')
        ->and($modification->modifications['rating_score']['modified'])->toBe(5);

    $this->actingAs($this->moderator);
    $this->moderator->approve($modification);

    $rating = ContentRating::query()->first();

    expect($rating)->not->toBeNull()
        ->and($rating->content_id)->toBe($this->content->id)
        ->and($rating->user_id)->toBe($this->author->id)
        ->and($rating->score)->toBe(5)
        ->and($rating->comment_id)->toBe(Comment::query()->first()?->id);
});

it('updates existing content rating for same user and content on comment approval', function (): void {
    ContentRating::factory()->create([
        'content_id' => $this->content->id,
        'user_id' => $this->author->id,
        'score' => 2,
        'comment_id' => null,
    ]);

    $comment = new Comment([
        'content_id' => $this->content->id,
        'user_id' => $this->author->id,
    ]);
    $comment->body = 'Updated opinion';
    $comment->rating_score = 4;
    $comment->save();

    $modification = Modification::query()
        ->where('modifiable_type', Comment::class)
        ->where('active', true)
        ->firstOrFail();

    $this->actingAs($this->moderator);
    $this->moderator->approve($modification);

    expect(ContentRating::query()->count())->toBe(1)
        ->and(ContentRating::query()->first()?->score)->toBe(4)
        ->and(ContentRating::query()->first()?->comment_id)->not->toBeNull();
});

it('dispatches ModificationApproved after human approval', function (): void {
    Event::fake([ModificationApproved::class]);

    $comment = new Comment([
        'content_id' => $this->content->id,
        'user_id' => $this->author->id,
    ]);
    $comment->body = 'Approved body';
    $comment->save();

    $modification = Modification::query()
        ->where('modifiable_type', Comment::class)
        ->where('active', true)
        ->firstOrFail();

    $this->actingAs($this->moderator);
    $this->moderator->approve($modification);

    Event::assertDispatched(ModificationApproved::class, function (ModificationApproved $event): bool {
        return $event->modifiable instanceof Comment
            && $event->modifiable->body === 'Approved body';
    });
});

it('lets the author delete a comment without approval', function (): void {
    $comment = Comment::factory()->approved()->create([
        'content_id' => $this->content->id,
        'user_id' => $this->author->id,
    ]);
    Laraplate\Core\Tests\Support\HttpContext::pretendHttpRequest();

    expect($comment->delete())->toBeTrue()
        ->and($comment->pendingModification())->toBeNull()
        ->and(Comment::query()->whereKey($comment->id)->exists())->toBeFalse()
        ->and(Modification::query()->where('modifiable_type', Comment::class)->where('modifiable_id', $comment->id)->exists())->toBeFalse();
});

/**
 * The application posts and moderates comments through the CRUD API: an author inserts one and
 * gets a pending request back, a moderator approves the request, and only then is it published.
 */
it('moderates a comment end to end through the CRUD API', function (): void {
    foreach (['select', 'insert'] as $action) {
        $permission = Laraplate\Core\Support\PermissionName::forModel(new Comment, $action);
        Laraplate\Core\Models\Permission::findOrCreate($permission, 'web');
        Unattended::run(fn () => $this->author->givePermissionTo($permission));
    }

    $pending = $this->postJson(route('core.crud.insert', ['module' => 'cms', 'entity' => 'comments']), [
        'content_id' => $this->content->id,
        'body' => 'Posted through the API',
    ])->assertStatus(202)->assertJsonPath('data.operation', 'create');

    $modification = Modification::query()->findOrFail($pending->json('data.modification'));

    expect(Comment::query()->count())->toBe(0)
        ->and($modification->modifications['body']['modified'])->toBe('Posted through the API')
        ->and($modification->modifications['user_id']['modified'])->toBe($this->author->id);

    $this->flushSession();
    $this->actingAs($this->moderator)
        ->patchJson(route('core.crud.approve', ['module' => 'cms', 'entity' => 'comments']), ['modification' => $modification->id])
        ->assertOk();

    $comment = Comment::query()->sole();

    expect($comment->body)->toBe('Posted through the API')
        ->and($comment->user_id)->toBe($this->author->id)
        ->and($modification->fresh()->active)->toBeFalse();
});

it('refuses a comment the rules reject before it reaches moderation', function (array $override): void {
    $permission = Laraplate\Core\Support\PermissionName::forModel(new Comment, 'insert');
    Laraplate\Core\Models\Permission::findOrCreate($permission, 'web');
    Unattended::run(fn () => $this->author->givePermissionTo($permission));

    $payload = array_filter(
        [...['content_id' => $this->content->id, 'body' => 'Hello'], ...$override],
        static fn (mixed $value): bool => $value !== null,
    );

    $this->postJson(route('core.crud.insert', ['module' => 'cms', 'entity' => 'comments']), $payload)
        ->assertUnprocessable();

    expect(Modification::query()->where('modifiable_type', Comment::class)->exists())->toBeFalse();
})->with([
    'no text' => [['body' => null]],
    'unknown content' => [['content_id' => 999999]],
    'rating out of range' => [['rating_score' => 9]],
]);
