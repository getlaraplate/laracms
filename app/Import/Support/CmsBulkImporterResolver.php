<?php

declare(strict_types=1);

namespace Laraplate\CMS\Import\Support;

use Illuminate\Contracts\Container\Container;
use Laraplate\CMS\Import\Contracts\BulkImporterInterface;
use Laraplate\Core\Import\Contracts\BulkImporterInterface as CoreBulkImporterInterface;
use Laraplate\Core\Import\Contracts\BulkImporterResolverInterface;
use Laraplate\Core\Import\Support\ContainerBulkImporterResolver;

final readonly class CmsBulkImporterResolver implements BulkImporterResolverInterface
{
    private ContainerBulkImporterResolver $resolver;

    public function __construct(Container $container)
    {
        $this->resolver = new ContainerBulkImporterResolver($container, BulkImporterInterface::class);
    }

    public function resolve(string $importerClass, array $parameters): CoreBulkImporterInterface
    {
        return $this->resolver->resolve($importerClass, $parameters);
    }

    public function contract(): string
    {
        return BulkImporterInterface::class;
    }
}
