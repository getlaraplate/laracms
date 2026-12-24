<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laraplate\CMS\Models\Comment;
use Laraplate\CMS\Models\Translations\CommentTranslation;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Models\User;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    LocaleContext::set('en');
});

it('reads the body of 25 listed comments without querying the translations again', function (): void {
    $content = createMinimalTestContentForComments();
    $author = User::factory()->create();

    foreach (range(1, 25) as $number) {
        $comment = Comment::withoutEvents(static fn (): Comment => Comment::query()->create([
            'content_id' => $content->id,
            'user_id' => $author->id,
        ]));
        CommentTranslation::query()->create(['comment_id' => $comment->id, 'locale' => 'en', 'body' => 'Body ' . $number]);
    }

    $comments = Comment::query()->with('translation')->get();

    DB::enableQueryLog();
    $bodies = $comments->map(static fn (Comment $comment): mixed => $comment->body)->all();
    $translation_queries = collect(DB::getQueryLog())->filter(static fn (array $entry): bool => str_contains($entry['query'], 'comments_translations'));

    expect($comments)->toHaveCount(25)
        ->and($bodies)->toContain('Body 1', 'Body 25')
        ->and($translation_queries)->toHaveCount(0);
});

it('falls back to the loaded translations relation when the translation relation is not loaded', function (): void {
    $content = createMinimalTestContentForComments();
    $comment = Comment::withoutEvents(static fn (): Comment => Comment::query()->create([
        'content_id' => $content->id,
        'user_id' => User::factory()->create()->id,
    ]));
    CommentTranslation::query()->create(['comment_id' => $comment->id, 'locale' => 'en', 'body' => 'Hello']);

    $loaded = Comment::query()->with('translations')->findOrFail($comment->id);

    DB::enableQueryLog();
    $body = $loaded->body;

    expect($body)->toBe('Hello')
        ->and(DB::getQueryLog())->toHaveCount(0);
});
