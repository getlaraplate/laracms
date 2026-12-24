<?php

declare(strict_types=1);

namespace Laraplate\CMS\Import\Contracts;

use Laraplate\CMS\Import\Dto\ImportGraphDto;

/**
 * @template TSource of array<string, mixed>
 */
interface RecordMapperInterface
{
    /**
     * @param  TSource  $source
     */
    public function mapGraph(array $source): ?ImportGraphDto;
}
