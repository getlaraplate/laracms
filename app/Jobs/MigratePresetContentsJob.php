<?php

declare(strict_types=1);

namespace Laraplate\CMS\Jobs;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Laraplate\CMS\Models\Preset;

/**
 * Moves the contents of a preset to the preset's active presettable version, one `chunkById(1000)` page per
 * update statement, so the request that asks for it never rewrites the contents.
 *
 * A run stops after `$maxChunks` pages or `TIME_BUDGET_SECONDS` seconds, under the `supervisor-default` timeout, and
 * queues the next run while contents remain: no run can time out on a large preset. The cursor is the data itself,
 * since the rows already moved no longer match the migration query. The runs of a preset never overlap
 * (`WithoutOverlapping`, released and retried, never dropped) and a click while one is queued or running queues
 * nothing, because the unique lock is held until a run starts and the overlap lock while it runs.
 */
final class MigratePresetContentsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const int TIME_BUDGET_SECONDS = 60;

    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 80;

    /**
     * Seconds the per-preset unique lock outlives a crashed worker.
     */
    public int $uniqueFor = 3600;

    public function __construct(
        public readonly int $presetId,
        public readonly int $maxChunks = 50,
    ) {}

    /**
     * Whether a run of the preset is queued or running, read from the two locks that guard it.
     */
    public static function isActiveFor(int $presetId): bool
    {
        $job = new self($presetId);
        $overlap_key = new WithoutOverlapping((string) $presetId)->getLockKey($job);

        foreach ([$overlap_key, UniqueLock::getKey($job)] as $key) {
            $lock = Cache::lock($key, 1);

            if (! $lock->get()) {
                return true;
            }

            $lock->release();
        }

        return false;
    }

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [new WithoutOverlapping((string) $this->presetId)->releaseAfter(10)->expireAfter(self::TIME_BUDGET_SECONDS + 60)];
    }

    public function uniqueId(): string
    {
        return (string) $this->presetId;
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function handle(): void
    {
        $preset = Preset::query()->find($this->presetId);

        if (! $preset instanceof Preset) {
            return;
        }

        $preset->migrateRelatedModelsToLastVersion($this->maxChunks, microtime(true) + self::TIME_BUDGET_SECONDS);

        if ($preset->hasRelatedModelsToMigrate()) {
            self::dispatch($this->presetId, $this->maxChunks);
        }
    }
}
