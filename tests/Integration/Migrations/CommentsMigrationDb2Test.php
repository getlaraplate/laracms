<?php

declare(strict_types=1);

use Laraplate\CMS\Tests\TestCase;
use Laraplate\Core\Tests\Stubs\Database\Db2PretendConnection;

uses(TestCase::class);

it('sets a deleted comment parent to null on both Db2 variants', function (string $driver): void {
    $sql = Db2PretendConnection::capture(static function (): void {
        $migration = require base_path('Modules/CMS/database/migrations/2026_05_15_100000_create_cms_comments_table.php');
        $migration->up();
    }, $driver);
    $foreign_key = array_values(array_filter($sql, static fn (string $statement): bool => str_contains($statement, 'cms_comments_parent_id_FK')));

    expect($foreign_key)->toHaveCount(1)
        ->and($foreign_key[0])->toEndWith('references cms_comments ("ID") on delete set null');
})->with([
    'Db2 for i' => ['db2_ibmi_odbc'],
    'Db2 LUW' => ['db2_expressc_odbc'],
]);
