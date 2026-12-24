<?php

declare(strict_types=1);

namespace Laraplate\CMS\Console;

use Laraplate\CMS\Import\Support\CmsBulkImporterResolver;
use Laraplate\CMS\Import\Support\SiblingImportersDiscovery;
use Laraplate\Core\Console\AbstractImportCommand;
use Laraplate\Core\Import\Support\BulkImportRunner;
use Override;

final class ImportCommand extends AbstractImportCommand
{
    #[Override]
    protected $name = 'cms:import';

    #[Override]
    protected $description = 'Run a bulk content import through an external importer plugin <fg=cyan>(📰 Laraplate\\CMS)</fg=cyan>';

    public function __construct(
        BulkImportRunner $runner,
        CmsBulkImporterResolver $resolver,
        SiblingImportersDiscovery $discovery,
    ) {
        parent::__construct($runner, $resolver, $discovery);
    }
}
