<?php

declare(strict_types=1);

namespace Laraplate\CMS\Import\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Import\Support\RecordOriginRegistry;
use Laraplate\Core\Import\ValueObjects\ExternalRecordIdentity;
use Laraplate\Core\Models\RecordOrigin;
use LogicException;
use Throwable;

/**
 * Resolves and registers import identity/provenance through the generic
 * {@see RecordOrigin} registry (core_record_origins).
 */
final class ExternalReferenceLocator
{
    public function __construct(
        private readonly RecordOriginRegistry $registry,
    ) {}

    public function findImportedRecordId(
        Model|string $referable,
        int $external_id,
        string $source_type,
        ?Model $target_model = null,
        ?ImportConnectionContext $context = null,
    ): ?int {
        if ($referable instanceof Model) {
            if ($target_model instanceof Model && $referable::class !== $target_model::class) {
                throw new LogicException(sprintf(
                    'Declared import model [%s] does not match target model [%s].',
                    $referable::class,
                    $target_model::class,
                ));
            }

            $target_model = $referable;
        } else {
            if ($target_model instanceof Model && ! $target_model instanceof $referable) {
                throw new LogicException(sprintf(
                    'Declared import model [%s] does not match target model [%s].',
                    $referable,
                    $target_model::class,
                ));
            }

            $target_model ??= $context?->model($referable) ?? new $referable;
        }

        if ($context instanceof ImportConnectionContext) {
            $context->assertModel($target_model);
        }

        return $this->findByOrigin($target_model, $external_id, $source_type);
    }

    public function hasImportedRecord(
        Model|string $referable,
        int $external_id,
        string $source_type,
        ?Model $target_model = null,
        ?ImportConnectionContext $context = null,
    ): bool {
        return $this->findImportedRecordId(
            $referable,
            $external_id,
            $source_type,
            $target_model,
            $context,
        ) !== null;
    }

    /**
     * Whether a source other than `$source_key` brought this record too: a record shared by several sources is
     * not renamed or deleted by any one of them.
     */
    public function hasOriginFromAnotherSource(Model $referable, string $source_key): bool
    {
        return $referable->getConnection()->table((new RecordOrigin)->getTable())
            ->where('referable_type', $referable->getMorphClass())
            ->where('referable_id', $referable->getKey())
            ->where('source_key', '!=', $source_key)
            ->exists();
    }

    /**
     * Persist (or refresh) the origin of a record in the registry. Keyed by the
     * external identity so repeated imports remain idempotent.
     */
    public function register(
        Model $referable,
        string $source_key,
        ?int $external_id,
        ?string $source_label = null,
        ?string $url = null,
        ?string $fingerprint = null,
        ?string $source_updated_at = null,
    ): void {
        $external = $external_id !== null ? (string) $external_id : null;

        $this->registry->register(
            $referable,
            new ExternalRecordIdentity(
                $source_key,
                $external,
                $fingerprint,
                $this->parseSourceTimestamp($source_updated_at),
            ),
            $source_label,
            $url,
        );
    }

    /**
     * Source timestamps arrive as whatever string the source system prints. One that
     * cannot be read leaves the column empty instead of failing the row.
     */
    private function parseSourceTimestamp(?string $value): ?CarbonImmutable
    {
        if ($value === null || mb_trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function findByOrigin(Model $referable, int $external_id, string $source_type): ?int
    {
        return $this->registry->referableId($referable, $source_type, (string) $external_id);
    }
}
