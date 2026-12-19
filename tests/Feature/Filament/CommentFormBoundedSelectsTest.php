<?php

declare(strict_types=1);

use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Laraplate\CMS\Filament\Resources\Comments\Schemas\CommentForm;
use Laraplate\CMS\Filament\Resources\Contributors\Schemas\ContributorForm;
use Laraplate\Core\Tests\Stubs\Filament\SchemaHarnessComponent;

/**
 * @return array<int, Component>
 */
function cmsBoundedSelectsFlatten(Schema $schema): array
{
    $found = [];

    foreach ($schema->getComponents(withHidden: true) as $component) {
        $found[] = $component;

        foreach ($component->getChildSchemas(withHidden: true) as $child) {
            array_push($found, ...cmsBoundedSelectsFlatten($child));
        }
    }

    return $found;
}

dataset('cms bounded selects', [
    'comment content' => [CommentForm::class, 'content_id'],
    'comment user' => [CommentForm::class, 'user_id'],
    'contributor user' => [ContributorForm::class, 'user_id'],
]);

it('searches the relationship select instead of preloading it', function (string $form, string $name): void {
    $schema = $form::configure(Schema::make(new SchemaHarnessComponent));

    $select = collect(cmsBoundedSelectsFlatten($schema))
        ->first(static fn (Component $component): bool => $component instanceof Select && $name === $component->getName());

    expect($select)->toBeInstanceOf(Select::class)
        ->and($select->isSearchable())->toBeTrue()
        ->and($select->isPreloaded())->toBeFalse();
})->with('cms bounded selects');
