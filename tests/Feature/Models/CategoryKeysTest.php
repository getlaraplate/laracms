<?php

declare(strict_types=1);

use Laraplate\CMS\Models\Category;
use Laraplate\CMS\Tests\TestCase;

uses(TestCase::class);

// A driver that returns every column as a string (pdo_odbc on Db2, oci8) must still give integer keys and positions.

it('reads its parent and its position as integers when the driver returns them as strings', function (): void {
    $category = (new Category)->setRawAttributes(['parent_id' => '1', 'order_column' => '3']);

    expect($category->parent_id)->toBe(1)
        ->and($category->order_column)->toBe(3);
});
