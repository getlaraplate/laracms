<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Laraplate\CMS\Http\Controllers\InsightsController;
use Laraplate\CMS\Http\Controllers\LocationsController;
use Laraplate\Core\Http\Controllers\TagTypesController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::middleware('auth')->prefix('cms/locations')->group(function (): void {
    Route::get('/geocode', [LocationsController::class, 'geocode'])->name('locations.geocode');
});

Route::middleware('auth')->prefix('cms/insights')->group(function (): void {
    Route::get('/graph/tags', [InsightsController::class, 'tagGraph'])->name('insights.tag-graph');
});

// The old address of `core/tag-types`, answered by the same controller for one major version.
Route::middleware('auth')->prefix('cms/tag-types')->group(function (): void {
    Route::get('/', [TagTypesController::class, 'index'])->name('tag-types.index');
});
