<?php

declare(strict_types=1);

use Filament\Actions\DeleteAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\CMS\Filament\Resources\Contents\Pages\EditContent;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Approvals\Operation;
use Laraplate\Core\Tests\Support\HttpContext;
use Livewire\Livewire;

uses(TestCase::class, RefreshDatabase::class);

it('labels and reports a deletion that needs approval', function (): void {
    $content = createMinimalTestContentForComments();
    HttpContext::panelActorWithoutApproval(new Content, ['select', 'update', 'delete', 'forceDelete', 'restore']);

    Livewire::test(EditContent::class, ['record' => $content->getKey()])
        ->assertActionHasLabel(DeleteAction::class, 'Request deletion')
        ->callAction(DeleteAction::class)
        ->assertNotified('Deletion sent for approval');

    expect($content->fresh()->trashed())->toBeFalse()
        ->and($content->modifications()->activeOnly()->sole()->operation)->toBe(Operation::Delete);
});
