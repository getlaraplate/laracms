<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\CMS\Models\Comment;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\CrudApiExposure;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    CrudApiExposure::enable();
    setupCMSEntities();
});

it('expands cms content tags when the relation is requested', function (): void {
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate('superadmin', 'web'));

    $content = Content::factory()->create(['title' => 'Graph Content', 'valid_from' => now()->subDay(), 'valid_to' => null]);
    $tag = Tag::factory()->create();
    $content->tags()->attach($tag->getKey());

    $this->actingAs($user)
        ->getJson('/api/v1/crud/graph/expand/CMS/contents/' . $content->getKey() . '?relations[]=tags&node_detail=summary')
        ->assertOk()
        ->assertJsonPath('data.center', 'cms:contents:' . $content->getKey())
        ->assertJsonPath('data.graphMeta.requestedRelations.0', 'tags')
        ->assertJsonFragment([
            'id' => 'core:tags:' . $tag->getKey(),
            'module' => 'core',
            'entity' => 'tags',
        ]);
});

it('uses provider defaults when relations are absent', function (): void {
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate('superadmin', 'web'));

    $content = Content::factory()->create(['title' => 'Default Graph Content', 'valid_from' => now()->subDay(), 'valid_to' => null]);
    $tag = Tag::factory()->create();
    $content->tags()->attach($tag->getKey());

    $this->actingAs($user)
        ->getJson('/api/v1/crud/graph/expand/CMS/contents/' . $content->getKey())
        ->assertOk()
        ->assertJsonPath('data.graphMeta.requestedRelations.0', 'tags')
        ->assertJsonFragment([
            'id' => 'core:tags:' . $tag->getKey(),
        ]);
});

it('describes a tag with its own summary fields and keeps its translations out, as when tags were of the CMS', function (): void {
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate('superadmin', 'web'));

    $content = Content::factory()->create(['title' => 'Summary Content', 'valid_from' => now()->subDay(), 'valid_to' => null]);
    $tag = Tag::factory()->create(['type' => 'genre']);
    $content->tags()->attach($tag->getKey());
    $url = '/api/v1/crud/graph/expand/CMS/contents/' . $content->getKey();

    $nodes = $this->actingAs($user)->getJson($url . '?relations[]=tags&node_detail=summary')->assertOk()->json('data.nodes');

    expect(collect($nodes)->firstWhere('id', 'core:tags:' . $tag->getKey())['attributes'])->toBe(['type' => 'genre']);

    $this->actingAs($user)->getJson($url . '?relations[]=tags.translations&depth=2')->assertUnprocessable();
});

it('expands cross module relations using the target module identity', function (): void {
    $viewer = User::factory()->create();
    $viewer->assignRole(Role::findOrCreate('superadmin', 'web'));
    $commentAuthor = User::factory()->create(['name' => 'Comment Author']);

    $content = Content::factory()->create(['title' => 'Commented Content', 'valid_from' => now()->subDay(), 'valid_to' => null]);
    $comment = Comment::factory()->approved()->create([
        'content_id' => $content->getKey(),
        'user_id' => $commentAuthor->getKey(),
    ]);

    $this->actingAs($viewer)
        ->getJson('/api/v1/crud/graph/expand/CMS/comments/' . $comment->getKey() . '?relations[]=user')
        ->assertOk()
        ->assertJsonPath('data.center', 'cms:comments:' . $comment->getKey())
        ->assertJsonFragment([
            'id' => 'core:users:' . $commentAuthor->getKey(),
            'module' => 'core',
            'entity' => 'users',
        ]);
});
