<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Resources\Presets\Tables;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Laraplate\CMS\Filament\Utils\HasTable as HasTableUtils;
use Laraplate\CMS\Jobs\MigratePresetContentsJob;
use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Models\Pivot\Presettable;
use Laraplate\CMS\Models\Preset;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Filament\Support\PanelAbilities;

final class PresetsTable
{
    use HasTableUtils;

    public static function configure(Table $table): Table
    {
        return self::configureTable(
            table: $table,
            columns: static function (Collection $columns): void {
                $columns->unshift(...[
                    TextColumn::make('entity.name')
                        ->searchable(),
                    TextColumn::make('name')
                        ->searchable(),
                    TextColumn::make('template.name')
                        ->searchable(),
                ]);
            },
            actions: static function (Collection $actions): void {
                /** @var Collection<int|string, true>|null $outdated_preset_ids */
                $outdated_preset_ids = null;

                $actions->push(
                    Action::make('migrate')
                        ->label(__('cms.actions.migrateContents'))
                        ->modal(true)
                        ->modalDescription(static function (Preset $record): string {
                            return (string) __('cms.messages.confirmMigrateContents', ['count' => $record->countRelatedModelsToMigrate()]);
                        })
                        ->modalSubmitActionLabel(__('cms.actions.confirmMigrate'))
                        ->modalCancelActionLabel(__('cms.actions.noCancel'))
                        ->action(static function (Preset $record): void {
                            $preset_id = (int) $record->getKey();

                            if (MigratePresetContentsJob::isActiveFor($preset_id)) {
                                Notification::make()->title(__('cms.messages.migrateContentsAlreadyRunning'))->warning()->send();

                                return;
                            }

                            MigratePresetContentsJob::dispatch($preset_id);

                            Notification::make()->title(__('cms.messages.migrateContentsQueued'))->success()->send();
                        })
                        ->icon(Heroicon::ArrowPath)
                        ->authorize(static fn (Preset $record): bool => PanelAbilities::may(ActionEnum::Update, $record)
                            && PanelAbilities::may(ActionEnum::Update, Content::class))
                        ->visible(static function (Preset $record, HasTable $livewire) use (&$outdated_preset_ids): bool {
                            $outdated_preset_ids ??= self::outdatedPresetIds($livewire->getTableRecords());

                            return $outdated_preset_ids->has($record->getKey());
                        }),
                );
            },
        );
    }

    /**
     * The presets of the page that still have contents on a presettable version older than their active one,
     * found with one query for the whole page, keyed by preset id.
     *
     * @param  Collection<int, mixed>|Paginator<int, mixed>|CursorPaginator<int, mixed>  $presets
     * @return Collection<int|string, true>
     */
    private static function outdatedPresetIds(Collection|Paginator|CursorPaginator $presets): Collection
    {
        $preset_ids = collect($presets instanceof Collection ? $presets->all() : $presets->items())->filter(static fn (mixed $preset): bool => $preset instanceof Preset)->map(static fn (Preset $preset): int|string => $preset->getKey())->values()->all();

        if ($preset_ids === []) {
            return collect();
        }

        $presettable = new Presettable();
        $table = $presettable->getTable();
        $contents = new Content();

        return $presettable->newQuery()
            ->withTrashed()
            ->whereIn($table . '.preset_id', $preset_ids)
            ->whereExists(static function (QueryBuilder $query) use ($contents, $table): void {
                $query->selectRaw('1')
                    ->from($contents->getTable())
                    ->whereColumn($contents->qualifyColumn('presettable_id'), $table . '.id')
                    ->whereNull($contents->getQualifiedDeletedAtColumn());
            })
            ->where($table . '.version', '<', static function (QueryBuilder $query) use ($table): void {
                $query->from($table, 'active')
                    ->selectRaw('max(active.version)')
                    ->whereColumn('active.preset_id', $table . '.preset_id')
                    ->whereColumn('active.entity_id', $table . '.entity_id')
                    ->whereNull('active.deleted_at');
            })
            ->distinct()
            ->pluck($table . '.preset_id')
            ->mapWithKeys(static fn (int|string $preset_id): array => [$preset_id => true]);
    }
}
