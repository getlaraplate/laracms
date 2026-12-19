<?php

declare(strict_types=1);

namespace Laraplate\CMS\Import\Support;

use Laraplate\CMS\Models\Content;
use Laraplate\Core\Services\DynamicContentsService;
use Laraplate\Core\Services\DynamicEntityService;

final class ImportPostProcessor
{
    public function run(bool $clearCaches = true, bool $reindex = false): void
    {
        if ($clearCaches) {
            DynamicContentsService::getInstance()->clearAllCaches();
            DynamicEntityService::getInstance()->clearAllCaches();
        }

        // `--no-search` and dry-run select Scout's null engine by name, the string 'null'.
        if ($reindex && ! in_array(config('scout.driver'), [null, 'null'], true)) {
            Content::makeAllSearchable();
        }
    }
}
