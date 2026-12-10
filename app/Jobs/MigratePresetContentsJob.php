<?php

declare(strict_types=1);

namespace Modules\CMS\Jobs;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\CMS\Models\Preset;

/**
 * Moves every content of a preset to the preset's active presettable version, one `chunkById(1000)` page per
 * update statement, so the request that asks for it never rewrites the contents.
 *
 * One at a time per preset: a second click while it runs queues nothing. A retry resumes where the last one
 * stopped, because the chunks already moved no longer match the migration query. The timeout stays below the
 * `supervisor-default` one.
 */
final class MigratePresetContentsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 80;

    /**
     * Seconds the per-preset lock outlives a crashed worker.
     */
    public int $uniqueFor = 3600;

    public function __construct(public readonly int $presetId) {}

    public function uniqueId(): string
    {
        return (string) $this->presetId;
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHour();
    }

    public function handle(): void
    {
        $preset = Preset::query()->find($this->presetId);

        if (! $preset instanceof Preset) {
            return;
        }

        $preset->migrateContentsToLastVersion();
    }
}
