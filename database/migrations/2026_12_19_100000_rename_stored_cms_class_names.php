<?php

declare(strict_types=1);

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Laraplate\Core\Database\StoredClassNameRewriter;
use Laraplate\Core\Enums\CoreTables;

/**
 * Rewrites the Laraplate class names stored in the morph type of the tagged records, once the modules have left their
 * old root. Before that, and on a fresh database, it changes nothing.
 */
return new class() extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        /** @var ConnectionInterface $connection */
        $connection = app('db')->connection();

        app(StoredClassNameRewriter::class)->forward($connection, CoreTables::Taggables->value, 'taggable_type');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        /** @var ConnectionInterface $connection */
        $connection = app('db')->connection();

        app(StoredClassNameRewriter::class)->backward($connection, CoreTables::Taggables->value, 'taggable_type');
    }
};
