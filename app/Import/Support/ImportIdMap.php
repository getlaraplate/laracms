<?php

declare(strict_types=1);

namespace Laraplate\CMS\Import\Support;

use LogicException;

final class ImportIdMap
{
    /**
     * @var array<string, int>
     */
    private array $map = [];

    /**
     * @var array<string, string>
     */
    private array $upserted = [];

    /**
     * Values the open graph replaced, so a rollback restores them: key => value before, or null when unset.
     *
     * @var array{map: array<string, int|null>, upserted: array<string, string|null>}|null
     */
    private ?array $journal = null;

    private int $graph_depth = 0;

    public function remember(
        string $entity,
        int $externalId,
        int $localId,
        ?string $connectionName = null,
        ?string $sourceType = null,
    ): void {
        $key = $this->key($entity, $externalId, $connectionName, $sourceType);

        if ($this->journal !== null && ! array_key_exists($key, $this->journal['map'])) {
            $this->journal['map'][$key] = $this->map[$key] ?? null;
        }

        $this->map[$key] = $localId;
    }

    public function resolve(
        string $entity,
        int $externalId,
        ?string $connectionName = null,
        ?string $sourceType = null,
    ): ?int {
        $value = $this->map[$this->key($entity, $externalId, $connectionName, $sourceType)] ?? null;

        if ($value !== null || $connectionName !== null || $sourceType !== null) {
            return $value;
        }

        $suffix = "\0{$entity}\0{$externalId}";
        $matches = array_values(array_unique(array_filter(
            $this->map,
            static fn (int $local_id, string $key): bool => str_ends_with($key, $suffix),
            ARRAY_FILTER_USE_BOTH,
        )));

        if (count($matches) > 1) {
            throw new LogicException("Import id [{$entity}:{$externalId}] is ambiguous without connection and source context.");
        }

        return $matches[0] ?? null;
    }

    /**
     * @param  list<int>  $externalIds
     * @return list<int>
     */
    public function resolveMany(
        string $entity,
        array $externalIds,
        ?string $connectionName = null,
        ?string $sourceType = null,
    ): array {
        $resolved = [];

        foreach ($externalIds as $external_id) {
            $local_id = $this->resolve($entity, $external_id, $connectionName, $sourceType);

            if ($local_id !== null) {
                $resolved[] = $local_id;
            }
        }

        return array_values(array_unique($resolved));
    }

    /**
     * Records the payload fingerprint an entity was last written with in this run.
     */
    public function markUpserted(
        string $entity,
        int $externalId,
        ?string $connectionName,
        ?string $sourceType,
        string $fingerprint,
    ): void {
        $key = $this->key($entity, $externalId, $connectionName, $sourceType);

        if ($this->journal !== null && ! array_key_exists($key, $this->journal['upserted'])) {
            $this->journal['upserted'][$key] = $this->upserted[$key] ?? null;
        }

        $this->upserted[$key] = $fingerprint;
    }

    /**
     * Whether the entity was already written in this run with exactly this payload,
     * so writing it again would change nothing. It also needs a remembered local
     * id, because that is what the caller resolves instead of upserting.
     */
    public function isUpserted(
        string $entity,
        int $externalId,
        ?string $connectionName,
        ?string $sourceType,
        string $fingerprint,
    ): bool {
        $key = $this->key($entity, $externalId, $connectionName, $sourceType);

        return ($this->upserted[$key] ?? null) === $fingerprint && isset($this->map[$key]);
    }

    /**
     * Starts recording what a graph writes, so {@see self::rollbackGraph()} can forget only that. A nested call
     * joins the open graph.
     */
    public function beginGraph(): void
    {
        if ($this->graph_depth++ === 0) {
            $this->journal = ['map' => [], 'upserted' => []];
        }
    }

    /**
     * Keeps what the open graph wrote.
     */
    public function commitGraph(): void
    {
        if ($this->graph_depth > 0 && --$this->graph_depth === 0) {
            $this->journal = null;
        }
    }

    /**
     * Forgets what the open graph wrote, whose rows its rollback removed, and keeps what earlier graphs wrote.
     */
    public function rollbackGraph(): void
    {
        if ($this->graph_depth === 0 || --$this->graph_depth > 0 || $this->journal === null) {
            return;
        }

        foreach ($this->journal['map'] as $key => $value) {
            if ($value === null) {
                unset($this->map[$key]);
            } else {
                $this->map[$key] = $value;
            }
        }

        foreach ($this->journal['upserted'] as $key => $value) {
            if ($value === null) {
                unset($this->upserted[$key]);
            } else {
                $this->upserted[$key] = $value;
            }
        }

        $this->journal = null;
    }

    public function reset(): void
    {
        $this->map = [];
        $this->upserted = [];
        $this->journal = null;
        $this->graph_depth = 0;
    }

    private function key(string $entity, int $externalId, ?string $connectionName, ?string $sourceType): string
    {
        return implode("\0", [
            $connectionName ?? '',
            $sourceType ?? '',
            $entity,
            (string) $externalId,
        ]);
    }
}
