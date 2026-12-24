<?php

declare(strict_types=1);

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laraplate\CMS\Console\ImportCommand;
use Laraplate\CMS\Import\Support\SiblingImportersDiscovery;
use Laraplate\CMS\Tests\Feature\Import\Stubs\FakeBulkImporter;
use Laraplate\CMS\Tests\Feature\Import\Stubs\FakeImportRow;
use Laraplate\CMS\Tests\Feature\Import\Stubs\LegacyFakeBulkImporter;
use Laraplate\CMS\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function fakeImportRows(?string $connection_name = null): Builder
{
    $model = (new FakeImportRow)->setConnection($connection_name ?? config('database.default'));

    return $model->getConnection()->table($model->getTable());
}

beforeEach(function (): void {
    $default_model = (new FakeImportRow)->setConnection(config('database.default'));
    $default_model->getConnection()->getSchemaBuilder()->create($default_model->getTable(), static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    config([
        'database.connections.affinity' => [
            ...config('database.connections.sqlite'),
            'database' => ':memory:',
        ],
    ]);
    DB::purge('affinity');

    $affinity_model = (new FakeImportRow)->setConnection('affinity');
    $affinity_model->getConnection()->getSchemaBuilder()->create($affinity_model->getTable(), static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    FakeBulkImporter::$lastArguments = [];

    // Isolate from a real sibling laraplate-importers checkout on the host machine.
    $this->app->instance(
        SiblingImportersDiscovery::class,
        new SiblingImportersDiscovery(sys_get_temp_dir() . '/cms-importers-absent-' . uniqid('', true)),
    );
});

afterEach(function (): void {
    $default_model = (new FakeImportRow)->setConnection(config('database.default'));
    $default_model->getConnection()->getSchemaBuilder()->dropIfExists($default_model->getTable());

    $affinity_model = (new FakeImportRow)->setConnection('affinity');
    $affinity_model->getConnection()->getSchemaBuilder()->dropIfExists($affinity_model->getTable());
    DB::purge('affinity');
});

it('resolves the importer by FQCN, forwards args and reports the imported count', function (): void {
    $this->artisan(ImportCommand::class, [
        '--importer' => FakeBulkImporter::class,
        '--arg' => ['records=3'],
    ])
        ->expectsOutputToContain('Imported 3 record(s)')
        ->assertExitCode(0);

    expect(fakeImportRows()->count())->toBe(3)
        ->and(FakeBulkImporter::$lastArguments['records'])->toBe('3');
});

it('honours the --limit option', function (): void {
    $this->artisan(ImportCommand::class, [
        '--importer' => FakeBulkImporter::class,
        '--arg' => ['records=5'],
        '--limit' => 2,
    ])->assertExitCode(0);

    expect(fakeImportRows()->count())->toBe(2)
        ->and(FakeBulkImporter::$lastArguments['limit'])->toBe(2);
});

it('rolls back all writes in --dry-run', function (): void {
    $this->artisan(ImportCommand::class, [
        '--importer' => FakeBulkImporter::class,
        '--arg' => ['records=4'],
        '--dry-run' => true,
    ])
        ->expectsOutputToContain('Dry-run enabled')
        ->assertExitCode(0);

    expect(fakeImportRows()->count())->toBe(0)
        ->and(FakeBulkImporter::$lastArguments['dryRun'])->toBeTrue();
});

it('writes importer rows to its affinity connection', function (): void {
    $this->artisan(ImportCommand::class, [
        '--importer' => FakeBulkImporter::class,
        '--arg' => ['records=3', 'connectionName=affinity'],
    ])->assertExitCode(0);

    expect(fakeImportRows('affinity')->count())->toBe(3)
        ->and(fakeImportRows()->count())->toBe(0);
});

it('rolls back dry-run importer rows on its affinity connection', function (): void {
    $this->artisan(ImportCommand::class, [
        '--importer' => FakeBulkImporter::class,
        '--arg' => ['records=3', 'connectionName=affinity'],
        '--dry-run' => true,
    ])->assertExitCode(0);

    expect(fakeImportRows('affinity')->count())->toBe(0)
        ->and(fakeImportRows()->count())->toBe(0);
});

it('uses the default connection for a legacy importer dry-run', function (): void {
    $this->artisan(ImportCommand::class, [
        '--importer' => LegacyFakeBulkImporter::class,
        '--arg' => ['records=3'],
        '--dry-run' => true,
    ])->assertExitCode(0);

    expect(fakeImportRows()->count())->toBe(0);
});

it('fails when the importer class cannot be found', function (): void {
    $this->artisan(ImportCommand::class, [
        '--importer' => 'Does\\Not\\Exist',
    ])->assertExitCode(1);
});

it('fails when --importer is missing', function (): void {
    $this->artisan(ImportCommand::class)->assertExitCode(1);
});

it('requires an external bootstrap autoloader before resolving', function (): void {
    $bootstrap = tempnam(sys_get_temp_dir(), 'cms_import_bootstrap_') . '.php';
    file_put_contents($bootstrap, "<?php\nif (! defined('CMS_IMPORT_BOOTSTRAP_LOADED')) { define('CMS_IMPORT_BOOTSTRAP_LOADED', true); }\n");

    try {
        $this->artisan(ImportCommand::class, [
            '--importer' => FakeBulkImporter::class,
            '--bootstrap' => $bootstrap,
            '--arg' => ['records=1'],
        ])->assertExitCode(0);

        expect(defined('CMS_IMPORT_BOOTSTRAP_LOADED'))->toBeTrue();
    } finally {
        @unlink($bootstrap);
    }
});

it('fails when the bootstrap file does not exist', function (): void {
    $this->artisan(ImportCommand::class, [
        '--importer' => FakeBulkImporter::class,
        '--bootstrap' => '/tmp/does-not-exist-' . uniqid() . '.php',
    ])->assertExitCode(1);
});

it('fails when the sibling importers autoload prompt is declined', function (): void {
    $fixture = createSiblingImportersFixture();

    try {
        $this->app->instance(SiblingImportersDiscovery::class, new SiblingImportersDiscovery($fixture['root']));

        $this->artisan(ImportCommand::class)
            ->expectsConfirmation($fixture['confirm'], 'no')
            ->assertExitCode(1);
    } finally {
        removeDirectory($fixture['root']);
    }
});

it('fails when an importer is offered but the user skips selection', function (): void {
    $fixture = createSiblingImportersFixture();

    try {
        $this->app->instance(SiblingImportersDiscovery::class, new SiblingImportersDiscovery($fixture['root']));

        $this->artisan(ImportCommand::class)
            ->expectsConfirmation($fixture['confirm'], 'yes')
            ->expectsChoice('Select an importer (optional)', '(skip)', $fixture['choices'])
            ->assertExitCode(1);
    } finally {
        removeDirectory($fixture['root']);
    }
});

it('loads sibling autoload and runs the selected importer', function (): void {
    $fixture = createSiblingImportersFixture();

    try {
        $this->app->instance(SiblingImportersDiscovery::class, new SiblingImportersDiscovery($fixture['root']));

        $this->artisan(ImportCommand::class, [
            '--arg' => ['records=2'],
        ])
            ->expectsConfirmation($fixture['confirm'], 'yes')
            ->expectsChoice('Select an importer (optional)', $fixture['importer'], $fixture['choices'])
            ->expectsOutputToContain('Imported 2 record(s)')
            ->assertExitCode(0);

        expect(fakeImportRows()->count())->toBe(2);
    } finally {
        removeDirectory($fixture['root']);
    }
});

/**
 * @return array{root: string, confirm: string, importer: string, choices: list<string>}
 */
function createSiblingImportersFixture(): array
{
    $root = sys_get_temp_dir() . '/cms-sibling-importers-' . uniqid('', true);
    $class_dir = $root . '/src/Demo/Importers';
    $vendor_dir = $root . '/vendor';

    mkdir($class_dir, 0777, true);
    mkdir($vendor_dir, 0777, true);

    $importer = 'Demo\\Importers\\SelectableBulkImporter';

    file_put_contents($class_dir . '/SelectableBulkImporter.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Demo\Importers;

use Illuminate\Support\Facades\DB;
use Laraplate\CMS\Import\Contracts\BulkImporterInterface;
use Laraplate\CMS\Tests\Feature\Import\Stubs\FakeImportRow;

final class SelectableBulkImporter implements BulkImporterInterface
{
    public function __construct(
        public readonly string $records = '0',
        public readonly bool $dryRun = false,
        public readonly ?int $limit = null,
    ) {}

    public function import(?\Symfony\Component\Console\Output\OutputInterface $output = null): int
    {
        $total = max(0, (int) $this->records);

        if ($this->limit !== null && $this->limit > 0) {
            $total = min($total, $this->limit);
        }

        for ($i = 0; $i < $total; $i++) {
            $model = new FakeImportRow;
            DB::connection(config('database.default'))->table($model->getTable())->insert(['name' => "sibling-{$i}"]);
        }

        return $total;
    }
}
PHP);

    file_put_contents($vendor_dir . '/autoload.php', <<<'PHP'
<?php

spl_autoload_register(static function (string $class): void {
    if ($class !== 'Demo\\Importers\\SelectableBulkImporter') {
        return;
    }

    require dirname(__DIR__) . '/src/Demo/Importers/SelectableBulkImporter.php';
});
PHP);

    return [
        'root' => $root,
        'confirm' => 'Found laraplate-importers at ' . $root . '. Load its Composer autoloader?',
        'importer' => $importer,
        'choices' => ['(skip)', $importer],
    ];
}

function removeDirectory(string $directory): void
{
    if (! is_dir($directory)) {
        return;
    }

    $items = scandir($directory);

    if ($items === false) {
        return;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $path = $directory . '/' . $item;

        if (is_dir($path)) {
            removeDirectory($path);

            continue;
        }

        @unlink($path);
    }

    @rmdir($directory);
}
