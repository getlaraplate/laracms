<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Laraplate\CMS\Models\Comment;
use Laraplate\CMS\Models\Translations\CommentTranslation;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Helpers\LocaleContext;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Config::set('app.locale', 'en');
    LocaleContext::set('en');
});

it('returns current locale body when translation exists', function (): void {
    // A bare comment: these tests add its translations by hand.
    $comment = new Comment([
        'content_id' => createMinimalTestContentForComments()->id,
        'user_id' => Laraplate\Core\Models\User::factory()->create()->id,
    ]);
    $comment->setSkipValidation(true);
    $comment->save();

    CommentTranslation::query()->create([
        'comment_id' => $comment->id,
        'locale' => 'en',
        'body' => 'English body',
    ]);

    LocaleContext::set('en');

    expect($comment->fresh()->body)->toBe('English body');
});

it('falls back to oldest created translation when current locale missing', function (): void {
    // A bare comment: these tests add its translations by hand.
    $comment = new Comment([
        'content_id' => createMinimalTestContentForComments()->id,
        'user_id' => Laraplate\Core\Models\User::factory()->create()->id,
    ]);
    $comment->setSkipValidation(true);
    $comment->save();

    $italian = new CommentTranslation([
        'comment_id' => $comment->id,
        'locale' => 'it',
        'body' => 'Corpo italiano',
    ]);
    $italian->created_at = now()->subDay();
    $italian->updated_at = now()->subDay();
    $italian->save();

    LocaleContext::set('en');

    expect($comment->fresh()->body)->toBe('Corpo italiano');
});

it('does not fall back to config app locale when older original is another locale', function (): void {
    Config::set('app.locale', 'en');

    // A bare comment: these tests add its translations by hand.
    $comment = new Comment([
        'content_id' => createMinimalTestContentForComments()->id,
        'user_id' => Laraplate\Core\Models\User::factory()->create()->id,
    ]);
    $comment->setSkipValidation(true);
    $comment->save();

    $french = new CommentTranslation([
        'comment_id' => $comment->id,
        'locale' => 'fr',
        'body' => 'Texte français',
    ]);
    $french->created_at = now()->subDays(2);
    $french->updated_at = now()->subDays(2);
    $french->save();

    $english = new CommentTranslation([
        'comment_id' => $comment->id,
        'locale' => 'en',
        'body' => 'Later English',
    ]);
    $english->created_at = now()->subDay();
    $english->updated_at = now()->subDay();
    $english->save();

    LocaleContext::set('de');

    expect($comment->fresh()->body)->toBe('Texte français');
});
