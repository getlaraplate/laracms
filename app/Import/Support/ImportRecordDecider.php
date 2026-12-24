<?php

declare(strict_types=1);

namespace Laraplate\CMS\Import\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laraplate\CMS\Enums\ImportRecordDecision;
use Laraplate\CMS\Enums\ImportUpdateMode;
use Laraplate\CMS\Import\Dto\ImportRecordCheck;
use Laraplate\Core\Import\Support\ImportFingerprint;
use Laraplate\Core\Import\Support\RecordOriginRegistry;
use Laraplate\Core\Import\ValueObjects\RecordOriginSnapshot;
use Throwable;

/**
 * Decides what a re-run does with each record of a source listing, so no importer
 * holds the rule: imported records follow the source, unless they were edited in
 * Laraplate after their last import.
 *
 * A record is edited locally when its own `updated_at`, or the `updated_at` of one
 * of its translations, is later than the registry row its last import wrote. A
 * change that touches only a relation, such as its tags, moves neither and is not
 * seen.
 *
 * The whole list costs one registry query, plus, for the registered records, one
 * query on the records and one on their translations, each per 500 ids.
 */
final readonly class ImportRecordDecider
{
    /**
     * Record ids per lookup query: below every driver's limit on bound values in one IN list.
     */
    private const int LOOKUP_CHUNK = 500;

    public function __construct(
        private RecordOriginRegistry $registry,
    ) {}

    /**
     * @param  class-string<Model>  $model_class
     * @param  array<int, string|null>  $source_dates  external id => the date the source last changed it, or null
     * @return array<int, ImportRecordCheck> external id => decision, in the order of $source_dates
     */
    public function decide(
        string $model_class,
        string $source_type,
        array $source_dates,
        ImportUpdateMode $mode,
        ?ImportConnectionContext $context = null,
    ): array {
        if ($source_dates === []) {
            return [];
        }

        $model = $context?->model($model_class) ?? new $model_class;
        $origins = $this->registry->origins(
            $model,
            $source_type,
            array_map(strval(...), array_keys($source_dates)),
        );
        $edited = $mode === ImportUpdateMode::Changed ? $this->editedLocally($model, $origins) : [];

        $checks = [];

        foreach ($source_dates as $external_id => $source_date) {
            $origin = $origins[(string) $external_id] ?? null;

            $checks[$external_id] = $origin === null
                ? new ImportRecordCheck(ImportRecordDecision::Create)
                : $this->check($origin, $source_date, $mode, $edited[$origin->referableId] ?? false);
        }

        return $checks;
    }

    /**
     * The final decision for a record once its payload is mapped. Only `Verify` is
     * open: a payload whose fingerprint matches the last import is unchanged,
     * another one is written, unless the record was edited locally.
     */
    public function afterMapping(ImportRecordCheck $check, object $dto): ImportRecordDecision
    {
        if ($check->decision !== ImportRecordDecision::Verify) {
            return $check->decision;
        }

        $fingerprint = ImportFingerprint::of($dto);

        if ($fingerprint !== null && $check->storedFingerprint !== null && hash_equals($check->storedFingerprint, $fingerprint)) {
            return ImportRecordDecision::Unchanged;
        }

        return $check->editedLocally ? ImportRecordDecision::KeptLocally : ImportRecordDecision::Update;
    }

    private function check(RecordOriginSnapshot $origin, ?string $source_date, ImportUpdateMode $mode, bool $edited_locally): ImportRecordCheck
    {
        $decision = match ($mode) {
            ImportUpdateMode::Skip => ImportRecordDecision::Skip,
            ImportUpdateMode::All => ImportRecordDecision::Update,
            ImportUpdateMode::Changed => $this->changedDecision($origin, $this->parseSourceDate($source_date), $edited_locally),
        };

        return new ImportRecordCheck($decision, $origin->fingerprint, $edited_locally);
    }

    private function changedDecision(RecordOriginSnapshot $origin, ?CarbonImmutable $source_date, bool $edited_locally): ImportRecordDecision
    {
        if ($source_date === null || $origin->sourceUpdatedAt === null) {
            return ImportRecordDecision::Verify;
        }

        if (! $source_date->greaterThan($origin->sourceUpdatedAt)) {
            return ImportRecordDecision::Unchanged;
        }

        return $edited_locally ? ImportRecordDecision::KeptLocally : ImportRecordDecision::Update;
    }

    /**
     * Read like the registry reads it when the import registers the record: a date
     * that cannot be read counts as missing.
     */
    private function parseSourceDate(?string $value): ?CarbonImmutable
    {
        if ($value === null || mb_trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, RecordOriginSnapshot>  $origins
     * @return array<int, bool> local id => edited after its last import
     */
    private function editedLocally(Model $model, array $origins): array
    {
        $registered_at = [];

        foreach ($origins as $origin) {
            if ($origin->registeredAt !== null) {
                $registered_at[$origin->referableId] = $origin->registeredAt;
            }
        }

        if ($registered_at === [] || ! $model->usesTimestamps()) {
            return [];
        }

        $timezone = (string) config('app.timezone');
        $updated_at_column = $model->getUpdatedAtColumn();
        $last_changes = [];

        $chunks = array_chunk(array_keys($registered_at), self::LOOKUP_CHUNK);

        foreach ($chunks as $chunk) {
            $rows = $model->getConnection()->table($model->getTable())
                ->whereIn($model->getKeyName(), $chunk)
                ->get([$model->getKeyName() . ' as id', $updated_at_column . ' as changed_at']);

            foreach ($rows as $row) {
                $last_changes[(int) $row->id] = is_string($row->changed_at) ? CarbonImmutable::parse($row->changed_at, $timezone) : null;
            }
        }

        if (method_exists($model, 'translations')) {
            /** @var HasMany<Model, Model> $translations */
            $translations = $model->translations();
            $translation = $translations->getRelated();

            foreach ($chunks as $chunk) {
                $rows = $model->getConnection()->table($translation->getTable())
                    ->whereIn($translations->getForeignKeyName(), $chunk)
                    ->groupBy($translations->getForeignKeyName())
                    ->select([$translations->getForeignKeyName() . ' as id'])
                    ->selectRaw('max(' . $model->getConnection()->getQueryGrammar()->wrap($translation->getUpdatedAtColumn()) . ') as changed_at')
                    ->get();

                foreach ($rows as $row) {
                    $changed_at = is_string($row->changed_at) ? CarbonImmutable::parse($row->changed_at, $timezone) : null;
                    $current = $last_changes[(int) $row->id] ?? null;

                    if ($changed_at !== null && ($current === null || $changed_at->greaterThan($current))) {
                        $last_changes[(int) $row->id] = $changed_at;
                    }
                }
            }
        }

        $edited = [];

        foreach ($registered_at as $id => $registered) {
            $changed_at = $last_changes[$id] ?? null;
            $edited[$id] = $changed_at !== null && $changed_at->greaterThan($registered);
        }

        return $edited;
    }
}
