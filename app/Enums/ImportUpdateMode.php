<?php

declare(strict_types=1);

namespace Laraplate\CMS\Enums;

use InvalidArgumentException;

/**
 * How a re-run treats a record it imported before.
 *
 * `Changed`. A record whose source date is newer is rewritten, unless it was edited locally after its last
 * import: then it is kept and reported. The default.
 * `Skip`. A registered record is left alone.
 * `All`. Every record is rewritten, local edits included.
 */
enum ImportUpdateMode: string
{
    case Changed = 'changed';
    case Skip = 'skip';
    case All = 'all';

    /**
     * The mode an importer runs in, from its `update` and `force` arguments and the
     * `cms.import.skip_existing` setting. `force` is an alias of `all`, and so is
     * turning `skip_existing` off: both have always meant "rewrite everything".
     */
    public static function resolve(?string $update, mixed $force, bool $skip_existing): self
    {
        if (self::isTruthy($force) || ! $skip_existing) {
            return self::All;
        }

        if ($update === null || mb_trim($update) === '') {
            return self::Changed;
        }

        return self::tryFrom(mb_strtolower(mb_trim($update)))
            ?? throw new InvalidArgumentException("Unknown update mode [{$update}]. Use changed, skip or all.");
    }

    private static function isTruthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return is_scalar($value) && in_array(mb_strtolower((string) $value), ['1', 'true', 'yes'], true);
    }
}
