<?php

declare(strict_types=1);

namespace Laraplate\CMS\Tests\Stubs\OldTagNames;

use Laraplate\CMS\Services\TagTypeRegistry;

/**
 * A service of a module written before the tags moved to Core: it asks for the registry by the name of the CMS.
 */
final readonly class NeedsOldRegistry
{
    public function __construct(public TagTypeRegistry $registry) {}
}
