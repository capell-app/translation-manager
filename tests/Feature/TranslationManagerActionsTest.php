<?php

declare(strict_types=1);

use Capell\Core\Events\StoredCopiesOutdated;
use Capell\TranslationManager\Actions\BuildLocalePublishReadinessAction;
use Capell\TranslationManager\Actions\BuildTranslationMemorySuggestionsAction;
use Capell\TranslationManager\Actions\CreateLocaleFilesAction;
use Capell\TranslationManager\Actions\DuplicateLocaleAction;
use Capell\TranslationManager\Actions\ExportTranslationEntriesToCsvAction;
use Capell\TranslationManager\Actions\ExportTranslationEntriesToPoAction;
use Capell\TranslationManager\Actions\ExportTranslationEntriesToXliffAction;
use Capell\TranslationManager\Actions\ImportTranslationEntriesFromCsvAction;
use Capell\TranslationManager\Actions\ImportTranslationEntriesFromPoAction;
use Capell\TranslationManager\Actions\ImportTranslationEntriesFromXliffAction;
use Capell\TranslationManager\Actions\ListInstalledLocalesAction;
use Capell\TranslationManager\Actions\ListTranslationFilesAction;
use Capell\TranslationManager\Actions\ListTranslationSourcesAction;
use Capell\TranslationManager\Actions\LoadTranslationComparisonAction;
use Capell\TranslationManager\Actions\SaveTranslationEntriesAction;
use Capell\TranslationManager\Actions\ScanMissingTranslationKeysAction;
use Capell\TranslationManager\Contracts\TranslationFileStore;
use Capell\TranslationManager\Contracts\TranslationSourceResolver;
use Capell\TranslationManager\Data\TranslationCsvImportResultData;
use Capell\TranslationManager\Data\TranslationEntryData;
use Capell\TranslationManager\Data\TranslationWriteData;
use Capell\TranslationManager\Exceptions\TranslationFileWriteException;
use Capell\TranslationManager\Exceptions\TranslationValidationException;
use Capell\TranslationManager\Support\FileTranslationFileStore;
use Capell\TranslationManager\Support\LocaleValidator;
use Capell\TranslationManager\Tests\Fixtures\CoordinatedTranslationFilesystem;
use Capell\TranslationManager\Tests\Fixtures\CountingFilesystem;
use Capell\TranslationManager\Tests\Fixtures\PackageTranslationFixtureServiceProvider;
use Capell\TranslationManager\Tests\Fixtures\PauseAfterTranslationPublishFilesystem;
use Capell\TranslationManager\Tests\TranslationManagerTestCase;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Translation\Translator;

uses(TranslationManagerTestCase::class);

beforeEach(function (): void {
    $this->translationBasePath = sys_get_temp_dir() . '/capell-translation-manager/' . Str::uuid()->toString();
    $this->appLanguagePath = $this->translationBasePath . '/app-lang';
    $this->packagePath = $this->translationBasePath . '/fixture-package';

    File::ensureDirectoryExists($this->appLanguagePath . '/en');
    File::ensureDirectoryExists($this->appLanguagePath . '/fr');
    File::ensureDirectoryExists($this->packagePath . '/resources/lang/en');

    config()->set('capell-translation-manager.app_source.path', $this->appLanguagePath);
    config()->set('capell-translation-manager.package_paths', [$this->packagePath . '/resources/lang']);
    config()->set('capell-translation-manager.package_source_writes', false);

    File::put($this->appLanguagePath . '/en/messages.php', <<<'PHP'
<?php

declare(strict_types=1);

return [
    'title' => 'Hello',
    'nested' => [
        'body' => 'Welcome',
        'count' => 10,
    ],
];
PHP);

    File::put($this->appLanguagePath . '/fr/messages.php', <<<'PHP'
<?php

declare(strict_types=1);

return [
    'title' => 'Bonjour',
];
PHP);

    File::put($this->appLanguagePath . '/en.json', json_encode([
        'Plain string' => 'Plain string',
        'Shared button' => 'Shared button',
        'Sentence.with.dot' => 'Sentence with dot',
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

    File::put($this->packagePath . '/composer.json', json_encode([
        'name' => 'capell-app/fixture-package',
        'extra' => [
            'laravel' => [
                'providers' => [
                    PackageTranslationFixtureServiceProvider::class,
                ],
            ],
        ],
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

    File::put($this->packagePath . '/resources/lang/en/package.php', <<<'PHP'
<?php

declare(strict_types=1);

return [
    'heading' => 'Package heading',
];
PHP);
});

afterEach(function (): void {
    File::deleteDirectory($this->translationBasePath);
    File::deleteDirectory(lang_path('vendor/capell-app-fixture-package'));
    File::deleteDirectory(lang_path('vendor/capell-fixture-package'));
});

it('discovers app and package translation sources', function (): void {
    $sources = collect(ListTranslationSourcesAction::run());

    expect($sources->pluck('key')->all())
        ->toContain('app')
        ->toContain('package:capell-app/fixture-package');

    $packageSource = $sources->firstWhere('key', 'package:capell-app/fixture-package');

    throw_if($packageSource === null, RuntimeException::class, 'Expected package translation source to exist.');

    expect($packageSource->namespace)->toBe('capell-fixture-package')
        ->and($packageSource->sourceWritable)->toBeFalse();
});

it('lists locales and compares source and target entries', function (): void {
    $locales = ListInstalledLocalesAction::run('app');
    $files = ListTranslationFilesAction::run('app', 'en', 'fr');
    $entries = collect(LoadTranslationComparisonAction::run('app', 'php:messages', 'en', 'fr'));
    $titleEntry = $entries->firstWhere('key', 'title');
    $bodyEntry = $entries->firstWhere('key', 'nested.body');
    $countEntry = $entries->firstWhere('key', 'nested.count');

    throw_if($titleEntry === null || $bodyEntry === null || $countEntry === null, RuntimeException::class, 'Expected compared translation entries to exist.');

    expect(collect($locales)->pluck('locale')->all())->toContain('en', 'fr')
        ->and(collect($files)->pluck('key')->all())->toContain('php:messages', 'json')
        ->and(collect($files)->firstWhere('key', 'json')?->label)->toBe(__('capell-translation-manager::package.json_translations'))
        ->and($titleEntry->status)->toBe('changed')
        ->and($bodyEntry->status)->toBe('missing')
        ->and($countEntry->editable)->toBeFalse();
});

it('compares a package locale without creating its override directory', function (): void {
    // Catches: opening the Translation Manager page on a host whose release root is read-only. Reading a comparison
    // created lang/vendor/<namespace>/<locale> before reading anything, so the page failed with "mkdir(): Permission
    // denied" although nothing was being written.
    $overrideDirectory = lang_path('vendor/capell-fixture-package');
    File::deleteDirectory($overrideDirectory);

    $entries = collect(LoadTranslationComparisonAction::run('package:capell-app/fixture-package', 'php:package', 'en', 'de'));

    expect($entries->firstWhere('key', 'heading')?->status)->toBe('missing')
        ->and(File::isDirectory($overrideDirectory))->toBeFalse();
});

it('marks translated entries stale when the source file is newer than the target file', function (): void {
    $sourcePath = $this->appLanguagePath . '/en/messages.php';
    $targetPath = $this->appLanguagePath . '/fr/messages.php';

    touch($targetPath, Date::now()->subMinutes(2)->getTimestamp());
    touch($sourcePath, Date::now()->getTimestamp());

    $entries = collect(LoadTranslationComparisonAction::run('app', 'php:messages', 'en', 'fr'));
    $titleEntry = $entries->firstWhere('key', 'title');

    throw_if($titleEntry === null, RuntimeException::class, 'Expected compared translation entry to exist.');

    expect($titleEntry->status)->toBe('stale');
});

it('uses per-key source hashes to avoid stale noise from unrelated source edits', function (): void {
    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', [
        'title' => 'Bonjour',
        'nested.body' => 'Bienvenue',
    ]);

    File::put($this->appLanguagePath . '/en/messages.php', <<<'PHP'
<?php

declare(strict_types=1);

return [
    'title' => 'Hello',
    'nested' => [
        'body' => 'Welcome updated',
        'count' => 10,
    ],
];
PHP);

    touch($this->appLanguagePath . '/en/messages.php', Date::now()->getTimestamp());
    touch($this->appLanguagePath . '/fr/messages.php', Date::now()->subMinutes(2)->getTimestamp());

    $entries = collect(LoadTranslationComparisonAction::run('app', 'php:messages', 'en', 'fr'));

    expect($entries->firstWhere('key', 'title')?->status)->toBe('changed')
        ->and($entries->firstWhere('key', 'nested.body')?->status)->toBe('stale');
});

it('keeps changed status when the target file is newer than the source file', function (): void {
    $sourcePath = $this->appLanguagePath . '/en/messages.php';
    $targetPath = $this->appLanguagePath . '/fr/messages.php';

    touch($sourcePath, Date::now()->subMinutes(2)->getTimestamp());
    touch($targetPath, Date::now()->getTimestamp());

    $entries = collect(LoadTranslationComparisonAction::run('app', 'php:messages', 'en', 'fr'));
    $titleEntry = $entries->firstWhere('key', 'title');

    throw_if($titleEntry === null, RuntimeException::class, 'Expected compared translation entry to exist.');

    expect($titleEntry->status)->toBe('changed');
});

it('memoizes file listings and comparisons until translation files are written', function (): void {
    $filesystem = new CountingFilesystem;

    app()->forgetInstance(TranslationFileStore::class);
    app()->singleton(
        TranslationFileStore::class,
        static fn (): FileTranslationFileStore => new FileTranslationFileStore($filesystem, resolve(LocaleValidator::class)),
    );

    ListTranslationFilesAction::run('app', 'en', 'fr');
    $allFilesCalls = $filesystem->allFilesCalls;

    ListTranslationFilesAction::run('app', 'en', 'fr');

    expect($filesystem->allFilesCalls)->toBe($allFilesCalls);

    $entries = collect(LoadTranslationComparisonAction::run('app', 'php:messages', 'en', 'fr'));
    $lastModifiedCalls = $filesystem->lastModifiedCalls;

    LoadTranslationComparisonAction::run('app', 'php:messages', 'en', 'fr');

    expect($filesystem->lastModifiedCalls)->toBe($lastModifiedCalls)
        ->and($entries->firstWhere('key', 'title')?->targetValue)->toBe('Bonjour');

    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', [
        'title' => 'Salut',
    ]);

    ListTranslationFilesAction::run('app', 'en', 'fr');

    $entries = collect(LoadTranslationComparisonAction::run('app', 'php:messages', 'en', 'fr'));

    expect($filesystem->allFilesCalls)->toBeGreaterThan($allFilesCalls)
        ->and($entries->firstWhere('key', 'title')?->targetValue)->toBe('Salut');
});

it('marks missing target values as covered when Laravel fallback locale has a value', function (): void {
    config()->set('app.fallback_locale', 'fr');

    $entries = collect(LoadTranslationComparisonAction::run('app', 'php:messages', 'en', 'de'));
    $readiness = BuildLocalePublishReadinessAction::run('app', 'en', 'de');

    expect($entries->firstWhere('key', 'title')?->status)->toBe('fallback')
        ->and($readiness->statusCounts['fallback'])->toBe(1)
        ->and($readiness->statusCounts['missing'])->toBeGreaterThanOrEqual(1);
});

it('scans application code for referenced translation keys missing from language files', function (): void {
    $scanPath = $this->translationBasePath . '/views';
    File::ensureDirectoryExists($scanPath);
    File::put($scanPath . '/welcome.blade.php', <<<'BLADE'
{{ __('messages.title') }}
{{ __('messages.missing') }}
{{ __('Plain string') }}
{{ __('capell-fixture-package::package.missing') }}
@lang('messages.nested.body')
BLADE);

    config()->set('capell-translation-manager.scan_paths', [$scanPath]);

    $missingKeys = ScanMissingTranslationKeysAction::run('app', 'en');

    expect(array_map(static fn ($missingKey): string => $missingKey->key, $missingKeys))->toBe(['messages.missing'])
        ->and($missingKeys[0]->line)->toBe(2);
});

it('saves app language files in place while preserving unedited entries', function (): void {
    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', [
        'nested.body' => 'Bienvenue',
    ]);

    $values = require $this->appLanguagePath . '/fr/messages.php';

    expect($values['title'])->toBe('Bonjour')
        ->and($values['nested']['body'])->toBe('Bienvenue');
});

it('has the stored pages made again after words change, once however many files change', function (): void {
    // Bug caught: visitors kept reading the old words on every stored page after an owner had saved new ones.
    Event::fake([StoredCopiesOutdated::class]);

    CreateLocaleFilesAction::run('app', 'de', 'en');
    resolve(DeferredCallbackCollection::class)->invoke();
    Event::assertNotDispatched(StoredCopiesOutdated::class);

    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', ['title' => 'Bonjour']);
    SaveTranslationEntriesAction::run('app', 'php:messages', 'de', ['title' => 'Hallo']);
    resolve(DeferredCallbackCollection::class)->invoke();
    Event::assertDispatchedTimes(StoredCopiesOutdated::class, 1);
});

it('keeps write coordination files outside translation sources', function (): void {
    $targetPath = $this->appLanguagePath . '/fr/messages.php';

    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', [
        'title' => 'Salut',
    ]);

    expect(File::exists($targetPath . '.capell.lock'))->toBeFalse();
});

it('creates app locale files without blank values so missing strings fall back', function (): void {
    CreateLocaleFilesAction::run('app', 'es', 'en');

    $phpValues = require $this->appLanguagePath . '/es/messages.php';
    $jsonValues = json_decode(File::get($this->appLanguagePath . '/es.json'), true);

    expect($phpValues)->toBe([])
        ->and($jsonValues)->toBe([])
        ->and(trim(File::get($this->appLanguagePath . '/es.json')))->toBe('{}');

    app()->setFallbackLocale('en');
    resolve('translator')->setLoaded([]);

    expect(trans('messages.title', [], 'es'))->toBe(trans('messages.title', [], 'en'))
        ->and(trans('messages.title', [], 'es'))->not->toBe('');
});

it('saves JSON language keys literally even when keys contain dots', function (): void {
    SaveTranslationEntriesAction::run('app', 'json', 'fr', [
        'Sentence.with.dot' => 'Phrase avec point',
    ]);

    $jsonValues = json_decode(File::get($this->appLanguagePath . '/fr.json'), true);

    expect($jsonValues)->toHaveKey('Sentence.with.dot')
        ->and($jsonValues['Sentence.with.dot'])->toBe('Phrase avec point')
        ->and($jsonValues)->not->toHaveKey('Sentence');
});

it('rejects invalid JSON translation bytes without replacing existing content', function (): void {
    $targetPath = $this->appLanguagePath . '/fr.json';
    $existingValues = [
        'Existing key' => 'Existing value',
        'Plain string' => 'Texte simple',
    ];
    File::put($targetPath, json_encode($existingValues, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

    $source = resolve(TranslationSourceResolver::class)->source('app');
    $store = new FileTranslationFileStore(new Filesystem, resolve(LocaleValidator::class));

    expect(function () use ($source, $store): void {
        $store->write(new TranslationWriteData(
            source: $source,
            fileKey: 'json',
            locale: 'fr',
            values: ['Plain string' => "Invalid \xB1 byte"],
        ));
    })->toThrow(TranslationFileWriteException::class, 'Unable to encode translation file');

    expect(json_decode(File::get($targetPath), true, flags: JSON_THROW_ON_ERROR))->toBe($existingValues);
});

it('rejects malformed existing JSON without replacing its bytes', function (): void {
    $targetPath = $this->appLanguagePath . '/fr.json';
    $existingContents = '{"Existing key":"Existing value"';
    File::put($targetPath, $existingContents);

    $source = resolve(TranslationSourceResolver::class)->source('app');
    $store = new FileTranslationFileStore(new Filesystem, resolve(LocaleValidator::class));

    expect(function () use ($source, $store): void {
        $store->write(new TranslationWriteData(
            source: $source,
            fileKey: 'json',
            locale: 'fr',
            values: ['Plain string' => 'Texte simple'],
        ));
    })->toThrow(TranslationFileWriteException::class, 'Unable to read existing translation file');

    expect(File::get($targetPath))->toBe($existingContents);
});

it('rejects existing translation files that do not contain an array', function (string $fileKey, string $relativePath, string $existingContents): void {
    $targetPath = $this->appLanguagePath . '/' . $relativePath;
    File::put($targetPath, $existingContents);

    $source = resolve(TranslationSourceResolver::class)->source('app');
    $store = new FileTranslationFileStore(new Filesystem, resolve(LocaleValidator::class));

    expect(function () use ($fileKey, $source, $store): void {
        $store->write(new TranslationWriteData(
            source: $source,
            fileKey: $fileKey,
            locale: 'fr',
            values: ['title' => 'Salut'],
        ));
    })->toThrow(TranslationFileWriteException::class, 'Unable to read existing translation file');

    expect(File::get($targetPath))->toBe($existingContents);
})->with([
    'JSON scalar' => ['json', 'fr.json', '"not a translation map"'],
    'PHP scalar' => ['php:messages', 'fr/messages.php', "<?php\n\ndeclare(strict_types=1);\n\nreturn 'not a translation map';\n"],
]);

it('rejects failed and short PHP writes without replacing existing content', function (string $failure): void {
    $targetPath = $this->appLanguagePath . '/fr/messages.php';
    $existingContents = File::get($targetPath);
    $filesystem = new class($failure) extends Filesystem
    {
        public function __construct(private readonly string $failure) {}

        #[Override]
        public function put(mixed $path, mixed $contents, mixed $lock = false): int|false
        {
            if ($this->failure === 'failed') {
                return false;
            }

            $result = parent::put($path, substr((string) $contents, 0, -1), $lock);

            return is_int($result) ? $result : false;
        }
    };

    $source = resolve(TranslationSourceResolver::class)->source('app');
    $store = new FileTranslationFileStore($filesystem, resolve(LocaleValidator::class));

    expect(function () use ($source, $store): void {
        $store->write(new TranslationWriteData(
            source: $source,
            fileKey: 'php:messages',
            locale: 'fr',
            values: ['title' => 'Salut'],
        ));
    })->toThrow(TranslationFileWriteException::class, 'Unable to stage translation file');

    expect(File::get($targetPath))->toBe($existingContents)
        ->and(glob($targetPath . '.tmp.*') ?: [])->toBe([]);
})->with([
    'failed write' => ['failed'],
    'short write' => ['short'],
]);

it('keeps translation content and source hashes together when metadata staging fails', function (): void {
    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', [
        'title' => 'Bonjour initial',
    ]);

    $targetPath = $this->appLanguagePath . '/fr/messages.php';
    $metadataPath = $targetPath . '.capell-meta.json';
    $existingContents = File::get($targetPath);
    $existingMetadata = File::get($metadataPath);
    $filesystem = new class extends Filesystem
    {
        #[Override]
        public function put(mixed $path, mixed $contents, mixed $lock = false): int|false
        {
            if (is_string($path) && str_contains($path, '.capell-meta.json')) {
                return false;
            }

            $result = parent::put($path, $contents, $lock);

            return is_int($result) ? $result : false;
        }
    };

    $source = resolve(TranslationSourceResolver::class)->source('app');
    $store = new FileTranslationFileStore($filesystem, resolve(LocaleValidator::class));

    expect(function () use ($source, $store): void {
        $store->write(new TranslationWriteData(
            source: $source,
            fileKey: 'php:messages',
            locale: 'fr',
            values: ['title' => 'Salut'],
        ));
    })->toThrow(TranslationFileWriteException::class, 'Unable to stage translation file');

    expect(File::get($targetPath))->toBe($existingContents)
        ->and(File::get($metadataPath))->toBe($existingMetadata);
});

it('rolls back translation content when metadata publication fails', function (): void {
    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', [
        'title' => 'Bonjour initial',
    ]);

    $targetPath = $this->appLanguagePath . '/fr/messages.php';
    $metadataPath = $targetPath . '.capell-meta.json';
    $existingContents = File::get($targetPath);
    $existingMetadata = File::get($metadataPath);
    $filesystem = new class($metadataPath) extends Filesystem
    {
        private bool $failed = false;

        public function __construct(private readonly string $metadataPath) {}

        #[Override]
        public function move(mixed $path, mixed $target): bool
        {
            if (! $this->failed && $target === $this->metadataPath) {
                $this->failed = true;

                return false;
            }

            return parent::move($path, $target);
        }
    };

    $source = resolve(TranslationSourceResolver::class)->source('app');
    $store = new FileTranslationFileStore($filesystem, resolve(LocaleValidator::class));

    expect(function () use ($source, $store): void {
        $store->write(new TranslationWriteData(
            source: $source,
            fileKey: 'php:messages',
            locale: 'fr',
            values: ['title' => 'Salut'],
        ));
    })->toThrow(TranslationFileWriteException::class, 'Unable to publish translation file');

    expect(File::get($targetPath))->toBe($existingContents)
        ->and(File::get($metadataPath))->toBe($existingMetadata)
        ->and(File::exists($targetPath . '.capell-transaction.json'))->toBeFalse();
});

it('serialises concurrent translation updates without losing unrelated keys', function (): void {
    $source = resolve(TranslationSourceResolver::class)->source('app');
    $localeValidator = resolve(LocaleValidator::class);
    $firstReady = $this->translationBasePath . '/first.ready';
    $firstRelease = $this->translationBasePath . '/first.release';
    $firstDone = $this->translationBasePath . '/first.done';
    $secondReady = $this->translationBasePath . '/second.ready';
    $secondRelease = $this->translationBasePath . '/second.release';
    $secondDone = $this->translationBasePath . '/second.done';

    $firstPid = pcntl_fork();
    expect($firstPid)->toBeGreaterThanOrEqual(0);

    if ($firstPid === 0) {
        try {
            $store = new FileTranslationFileStore(
                new CoordinatedTranslationFilesystem($firstReady, $firstRelease),
                $localeValidator,
            );
            $store->write(new TranslationWriteData(
                source: $source,
                fileKey: 'php:messages',
                locale: 'fr',
                values: ['nested.first' => 'Premier'],
            ));
            file_put_contents($firstDone, 'done', LOCK_EX);
            exit(0);
        } catch (Throwable $exception) {
            file_put_contents($firstDone . '.error', $exception->getMessage(), LOCK_EX);
            exit(1);
        }
    }

    expect(waitForTranslationTestMarker($firstReady))->toBeTrue();

    $secondPid = pcntl_fork();
    expect($secondPid)->toBeGreaterThanOrEqual(0);

    if ($secondPid === 0) {
        try {
            $store = new FileTranslationFileStore(
                new CoordinatedTranslationFilesystem($secondReady, $secondRelease),
                $localeValidator,
            );
            $store->write(new TranslationWriteData(
                source: $source,
                fileKey: 'php:messages',
                locale: 'fr',
                values: ['nested.second' => 'Deuxième'],
            ));
            file_put_contents($secondDone, 'done', LOCK_EX);
            exit(0);
        } catch (Throwable $exception) {
            file_put_contents($secondDone . '.error', $exception->getMessage(), LOCK_EX);
            exit(1);
        }
    }

    $secondReachedWriteWhileFirstWasPaused = waitForTranslationTestMarker($secondReady, 1_000_000);

    if ($secondReachedWriteWhileFirstWasPaused) {
        File::put($secondRelease, 'release');
        $secondCompletedFirst = waitForTranslationTestMarker($secondDone);
        File::put($firstRelease, 'release');
        $firstCompleted = waitForTranslationTestMarker($firstDone);
    } else {
        File::put($firstRelease, 'release');
        $firstCompleted = waitForTranslationTestMarker($firstDone);
        $secondReachedWriteAfterFirstCompleted = waitForTranslationTestMarker($secondReady);
        File::put($secondRelease, 'release');
        $secondCompletedFirst = waitForTranslationTestMarker($secondDone);

        expect($secondReachedWriteAfterFirstCompleted)->toBeTrue();
    }

    pcntl_waitpid($firstPid, $firstStatus);
    pcntl_waitpid($secondPid, $secondStatus);

    expect($firstCompleted)->toBeTrue()
        ->and($secondCompletedFirst)->toBeTrue()
        ->and(pcntl_wifexited($firstStatus))->toBeTrue()
        ->and(pcntl_wexitstatus($firstStatus))->toBe(0)
        ->and(pcntl_wifexited($secondStatus))->toBeTrue()
        ->and(pcntl_wexitstatus($secondStatus))->toBe(0);

    $values = require $this->appLanguagePath . '/fr/messages.php';

    expect($values['nested'] ?? null)->toBe([
        'first' => 'Premier',
        'second' => 'Deuxième',
    ]);
});

it('recovers an interrupted publication before accepting the next write', function (): void {
    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', [
        'title' => 'Bonjour initial',
    ]);

    $source = resolve(TranslationSourceResolver::class)->source('app');
    $localeValidator = resolve(LocaleValidator::class);
    $targetPath = $this->appLanguagePath . '/fr/messages.php';
    $publicationReady = $this->translationBasePath . '/publication.ready';
    $publicationRelease = $this->translationBasePath . '/publication.release';
    $childPid = pcntl_fork();
    expect($childPid)->toBeGreaterThanOrEqual(0);

    if ($childPid === 0) {
        $store = new FileTranslationFileStore(
            new PauseAfterTranslationPublishFilesystem($targetPath, $publicationReady, $publicationRelease),
            $localeValidator,
        );
        $store->write(new TranslationWriteData(
            source: $source,
            fileKey: 'php:messages',
            locale: 'fr',
            values: ['title' => 'Interrupted title'],
        ));
        exit(1);
    }

    expect(waitForTranslationTestMarker($publicationReady))->toBeTrue()
        ->and(posix_kill($childPid, SIGKILL))->toBeTrue();

    pcntl_waitpid($childPid, $childStatus);

    expect(pcntl_wifsignaled($childStatus))->toBeTrue()
        ->and(pcntl_wtermsig($childStatus))->toBe(SIGKILL);

    $comparison = collect(LoadTranslationComparisonAction::run('app', 'php:messages', 'en', 'fr'));

    expect($comparison->firstWhere('key', 'title')?->targetValue)->toBe('Bonjour initial');

    $store = new FileTranslationFileStore(new Filesystem, $localeValidator);
    $store->write(new TranslationWriteData(
        source: $source,
        fileKey: 'php:messages',
        locale: 'fr',
        values: ['nested.body' => 'Corps final'],
    ));

    $values = require $targetPath;

    expect($values['title'])->toBe('Bonjour initial')
        ->and($values['nested']['body'])->toBe('Corps final')
        ->and(File::exists($targetPath . '.capell-transaction.json'))->toBeFalse()
        ->and(glob($targetPath . '.tmp.*') ?: [])->toBe([])
        ->and(glob($targetPath . '.capell-meta.json.tmp.*') ?: [])->toBe([]);
});

function waitForTranslationTestMarker(string $path, int $timeoutMicroseconds = 5_000_000): bool
{
    $deadline = hrtime(true) + ($timeoutMicroseconds * 1_000);

    while (! is_file($path)) {
        if (hrtime(true) >= $deadline) {
            return false;
        }

        Sleep::usleep(10_000);
    }

    return true;
}

it('exports compared translation entries as CSV', function (): void {
    $csv = ExportTranslationEntriesToCsvAction::run('app', 'php:messages', 'en', 'fr');
    $rows = array_map(
        str_getcsv(...),
        explode(PHP_EOL, trim(ltrim((string) $csv, "\u{FEFF}"))),
    );

    expect($rows[0])->toBe(['key', 'source_value', 'target_value', 'status'])
        ->and($rows)->toContain(['nested.body', 'Welcome', '', 'missing'])
        ->and($rows)->toContain(['title', 'Hello', 'Bonjour', 'changed']);
});

it('preserves raw formula-like translations through CSV round trips without PHP 8.4 deprecations', function (): void {
    $values = ['title' => '=1+1', 'quoted' => 'A "quote" and a \\backslash', 'literal' => "'=literal"];
    File::put($this->appLanguagePath . '/en/messages.php', '<?php return ' . var_export(array_fill_keys(array_keys($values), 'Source'), true) . ';');
    File::put($this->appLanguagePath . '/fr/messages.php', '<?php return ' . var_export($values, true) . ';');
    set_error_handler(static function (int $severity, string $message, string $file, int $line): false {
        if ($severity === E_DEPRECATED) {
            throw new ErrorException($message, 0, $severity, $file, $line);
        }

        return false;
    });
    try {
        $csv = ExportTranslationEntriesToCsvAction::run('app', 'php:messages', 'en', 'fr');
        File::put($this->appLanguagePath . '/fr/messages.php', '<?php return [];');
        ImportTranslationEntriesFromCsvAction::run('app', 'php:messages', 'fr', $csv);
    } finally {
        restore_error_handler();
    }

    $restored = require $this->appLanguagePath . '/fr/messages.php';
    foreach ($values as $key => $value) {
        expect($restored[$key])->toBe($value);
    }
});

it('imports target translation values from CSV through the file store', function (): void {
    $csv = <<<'CSV'
key,target_value
nested.body,Bienvenue
title,Salut
,"Ignored blank key"
CSV;

    $result = ImportTranslationEntriesFromCsvAction::run('app', 'php:messages', 'fr', $csv);
    $values = require $this->appLanguagePath . '/fr/messages.php';

    expect($result->importedCount)->toBe(2)
        ->and($result->skippedCount)->toBe(1)
        ->and($values['title'])->toBe('Salut')
        ->and($values['nested']['body'])->toBe('Bienvenue');
});

it('imports a file a translator saved in a German Excel', function (): void {
    $csv = mb_convert_encoding("key;source_value;target_value;status\r\ntitle;Hello;Schöne Grüße;changed\r\n", 'Windows-1252', 'UTF-8');

    ImportTranslationEntriesFromCsvAction::run('app', 'php:messages', 'fr', (string) $csv);

    expect(data_get(File::getRequire($this->appLanguagePath . '/fr/messages.php'), 'title'))->toBe('Schöne Grüße');
});

it('imports JSON target translation values from CSV without splitting dotted keys', function (): void {
    $csv = <<<'CSV'
key,target_value
Sentence.with.dot,Phrase avec point
CSV;

    ImportTranslationEntriesFromCsvAction::run('app', 'json', 'fr', $csv);

    $jsonValues = json_decode(File::get($this->appLanguagePath . '/fr.json'), true);

    expect($jsonValues)->toHaveKey('Sentence.with.dot')
        ->and($jsonValues['Sentence.with.dot'])->toBe('Phrase avec point')
        ->and($jsonValues)->not->toHaveKey('Sentence');
});

it('exports compared translation entries as XLIFF', function (): void {
    $xliff = ExportTranslationEntriesToXliffAction::run('app', 'php:messages', 'en', 'fr');

    expect($xliff)->toContain('<xliff version="1.2">')
        ->and($xliff)->toContain('source-language="en"')
        ->and($xliff)->toContain('target-language="fr"')
        ->and($xliff)->toContain('<trans-unit id="nested.body" resname="nested.body">')
        ->and($xliff)->toContain('<source>Welcome</source>')
        ->and($xliff)->toContain('<target state="missing"></target>');
});

it('imports target translation values from XLIFF', function (): void {
    $xliff = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<xliff version="1.2">
  <file source-language="en" target-language="fr" datatype="plaintext" original="app:php:messages">
    <body>
      <trans-unit id="nested.body" resname="nested.body">
        <source>Welcome</source>
        <target>Bienvenue</target>
      </trans-unit>
      <trans-unit id="title" resname="title">
        <source>Hello</source>
        <target>Salut</target>
      </trans-unit>
      <trans-unit id="">
        <source>Ignored</source>
        <target>Ignored</target>
      </trans-unit>
    </body>
  </file>
</xliff>
XML;

    $result = ImportTranslationEntriesFromXliffAction::run('app', 'php:messages', 'fr', $xliff);
    $values = require $this->appLanguagePath . '/fr/messages.php';

    expect($result->importedCount)->toBe(2)
        ->and($result->skippedCount)->toBe(1)
        ->and($values['title'])->toBe('Salut')
        ->and($values['nested']['body'])->toBe('Bienvenue');
});

it('rejects XLIFF documents which declare external entities', function (): void {
    $secretPath = $this->translationBasePath . '/secret.txt';
    File::put($secretPath, 'external-entity-secret');

    $xliff = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE xliff [<!ENTITY secret SYSTEM "file://{$secretPath}">]>
<xliff version="1.2">
  <file source-language="en" target-language="fr" datatype="plaintext" original="app:php:messages">
    <body>
      <trans-unit id="title" resname="title"><source>Hello</source><target>&secret;</target></trans-unit>
    </body>
  </file>
</xliff>
XML;

    expect(fn (): TranslationCsvImportResultData => ImportTranslationEntriesFromXliffAction::run('app', 'php:messages', 'fr', $xliff))
        ->toThrow(InvalidArgumentException::class, 'Translation XLIFF must not declare a document type.');

    $values = require $this->appLanguagePath . '/fr/messages.php';

    expect($values['title'])->toBe('Bonjour');
});

it('exports and imports target translation values as PO gettext', function (): void {
    $po = ExportTranslationEntriesToPoAction::run('app', 'php:messages', 'en', 'fr');

    expect($po)->toContain('msgctxt "nested.body"')
        ->and($po)->toContain('msgid "Welcome"')
        ->and($po)->toContain('msgstr ""');

    $result = ImportTranslationEntriesFromPoAction::run('app', 'php:messages', 'fr', <<<'PO'
msgctxt "nested.body"
msgid "Welcome"
msgstr "Bienvenue"

msgctxt "title"
msgid "Hello"
msgstr "Salut"

msgid "Ignored"
msgstr "Ignored"
PO);

    $values = require $this->appLanguagePath . '/fr/messages.php';

    expect($result->importedCount)->toBe(2)
        ->and($result->skippedCount)->toBe(1)
        ->and($values['title'])->toBe('Salut')
        ->and($values['nested']['body'])->toBe('Bienvenue');
});

it('imports every letter of a po file whole', function (string $words): void {
    $result = ImportTranslationEntriesFromPoAction::run('app', 'php:messages', 'fr', "msgctxt \"title\"\r\nmsgid \"Hello\"\r\nmsgstr \"{$words}\"\r\n");

    expect($result->importedCount)->toBe(1)
        ->and((require $this->appLanguagePath . '/fr/messages.php')['title'])->toBe($words);
})->with(['Åsa Öberg', 'Привет, хорошо', '🎉']);

it('builds locale publish readiness from missing and stale entries', function (): void {
    $sourcePath = $this->appLanguagePath . '/en/messages.php';
    $targetPath = $this->appLanguagePath . '/fr/messages.php';

    touch($targetPath, Date::now()->subMinutes(2)->getTimestamp());
    touch($sourcePath, Date::now()->getTimestamp());

    $readiness = BuildLocalePublishReadinessAction::run('app', 'en', 'fr');

    expect($readiness->ready)->toBeFalse()
        ->and($readiness->fileCount)->toBe(2)
        ->and($readiness->entryCount)->toBeGreaterThanOrEqual(5)
        ->and($readiness->statusCounts['missing'])->toBeGreaterThanOrEqual(1)
        ->and($readiness->statusCounts['stale'])->toBeGreaterThanOrEqual(1);

    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', [
        'title' => 'Bonjour',
        'nested.body' => 'Bienvenue',
    ]);
    SaveTranslationEntriesAction::run('app', 'json', 'fr', [
        'Plain string' => 'Texte simple',
        'Shared button' => 'Bouton',
        'Sentence.with.dot' => 'Phrase avec point',
    ]);
    touch($sourcePath, Date::now()->subMinutes(2)->getTimestamp());
    touch($targetPath, Date::now()->getTimestamp());

    $readiness = BuildLocalePublishReadinessAction::run('app', 'en', 'fr');

    expect($readiness->ready)->toBeTrue()
        ->and($readiness->statusCounts['missing'])->toBe(0)
        ->and($readiness->statusCounts['stale'])->toBe(0);
});

it('rejects CSV imports without required columns', function (): void {
    ImportTranslationEntriesFromCsvAction::run('app', 'php:messages', 'fr', "key,value\nnested.body,Bienvenue\n");
})->throws(InvalidArgumentException::class);

it('rejects translation file keys that escape the locale directory', function (): void {
    SaveTranslationEntriesAction::run('app', 'php:../escape', 'fr', [
        'title' => 'Escaped',
    ]);
})->throws(InvalidArgumentException::class);

it('rejects locale names that escape the language directory while reading', function (): void {
    LoadTranslationComparisonAction::run('app', 'php:messages', '../en', 'fr');
})->throws(InvalidArgumentException::class);

it('allows nested PHP translation files inside a locale directory', function (): void {
    File::ensureDirectoryExists($this->appLanguagePath . '/en/admin');
    File::put($this->appLanguagePath . '/en/admin/messages.php', <<<'PHP'
<?php

declare(strict_types=1);

return [
    'title' => 'Admin title',
];
PHP);

    SaveTranslationEntriesAction::run('app', 'php:admin/messages', 'fr', [
        'title' => 'Titre admin',
    ]);

    $values = require $this->appLanguagePath . '/fr/admin/messages.php';

    expect($values['title'])->toBe('Titre admin');
});

it('ignores invalid locale file names discovered on disk', function (): void {
    File::put($this->appLanguagePath . '/bad.locale.json', json_encode(['Unsafe' => 'Unsafe'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

    $locales = collect(ListInstalledLocalesAction::run('app'))->pluck('locale')->all();

    expect($locales)->toContain('en', 'fr')
        ->and($locales)->not->toContain('bad.locale');
});

it('writes package translations to Laravel override files by default', function (): void {
    DuplicateLocaleAction::run('package:capell-app/fixture-package', 'en', 'fr');
    SaveTranslationEntriesAction::run('package:capell-app/fixture-package', 'php:package', 'fr', [
        'heading' => 'Titre de package',
    ]);

    $overridePath = lang_path('vendor/capell-fixture-package/fr/package.php');
    $sourcePath = $this->packagePath . '/resources/lang/fr/package.php';
    $values = require $overridePath;

    expect(File::exists($overridePath))->toBeTrue()
        ->and(File::exists($sourcePath))->toBeFalse()
        ->and($values['heading'])->toBe('Titre de package');
});

it('shows the saved wording of a package whose provider does not name its namespace', function (): void {
    // Navigation, Publishing Studio, Media Library and the themes register their wording like this.
    File::put($this->packagePath . '/composer.json', json_encode([
        'name' => 'capell-app/fixture-package',
    ], JSON_THROW_ON_ERROR));
    resolve(Translator::class)->addNamespace('capell-fixture-package', $this->packagePath . '/resources/lang');

    SaveTranslationEntriesAction::run('package:capell-app/fixture-package', 'php:package', 'en', [
        'heading' => 'Our own heading',
    ]);

    expect(resolve(Translator::class)->get('capell-fixture-package::package.heading'))->toBe('Our own heading');
});

it('merges package override files with source files while comparing translations', function (): void {
    File::put($this->packagePath . '/resources/lang/en/package.php', <<<'PHP'
<?php

declare(strict_types=1);

return [
    'heading' => 'Package heading',
    'cta' => 'Read more',
];
PHP);

    File::ensureDirectoryExists(lang_path('vendor/capell-fixture-package/fr'));
    File::put(lang_path('vendor/capell-fixture-package/fr/package.php'), <<<'PHP'
<?php

declare(strict_types=1);

return [
    'heading' => 'Titre de package',
];
PHP);

    $entries = collect(LoadTranslationComparisonAction::run('package:capell-app/fixture-package', 'php:package', 'en', 'fr'));

    expect($entries->firstWhere('key', 'heading')?->targetValue)->toBe('Titre de package')
        ->and($entries->firstWhere('key', 'cta')?->sourceValue)->toBe('Read more')
        ->and($entries->firstWhere('key', 'cta')?->status)->toBe('missing');
});

it('rejects translated strings that drop source placeholders', function (): void {
    File::put($this->appLanguagePath . '/en/messages.php', <<<'PHP'
<?php

declare(strict_types=1);

return [
    'cart' => 'You have :count items',
];
PHP);

    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', [
        'cart' => 'Vous avez des articles',
    ]);
})->throws(InvalidArgumentException::class, 'The cart translation must preserve these placeholders: :count.');

it('rejects translated strings that drop source plural forms', function (): void {
    File::put($this->appLanguagePath . '/en/messages.php', <<<'PHP'
<?php

declare(strict_types=1);

return [
    'cart' => 'One item|Many items',
];
PHP);

    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', [
        'cart' => 'Plusieurs articles',
    ]);
})->throws(InvalidArgumentException::class, 'The cart translation must preserve the same plural forms as the source string.');

it('duplicates a language whole when one of its entries has a fault', function (): void {
    File::put($this->appLanguagePath . '/en/messages.php', "<?php return ['cart' => 'You have :count items', 'title' => 'Hello'];");
    File::put($this->appLanguagePath . '/en/shop.php', "<?php return ['pay' => 'Pay'];");
    File::put($this->appLanguagePath . '/fr/messages.php', "<?php return ['cart' => 'Vos articles', 'title' => 'Bonjour'];");
    File::put($this->appLanguagePath . '/fr/shop.php', "<?php return ['pay' => 'Payer'];");

    DuplicateLocaleAction::run('app', 'fr', 'fr_CA');

    expect(File::getRequire($this->appLanguagePath . '/fr_CA/messages.php'))->toBe(['title' => 'Bonjour'])
        ->and(File::getRequire($this->appLanguagePath . '/fr_CA/shop.php'))->toBe(['pay' => 'Payer']);
});

it('fills only what is missing when it copies onto a language that has words', function (): void {
    File::put($this->appLanguagePath . '/en/messages.php', "<?php return ['title' => 'Hello', 'body' => 'Welcome', 'nav' => ['home' => 'Home'], 'menu' => ['open' => 'Open']];");
    File::put($this->appLanguagePath . '/fr/messages.php', "<?php return ['title' => 'Salut', 'body' => '', 'nav' => 'Navigation'];");

    DuplicateLocaleAction::run('app', 'en', 'fr');

    expect(File::getRequire($this->appLanguagePath . '/fr/messages.php'))->toBe([
        'title' => 'Salut',
        'body' => 'Welcome',
        'nav' => 'Navigation',
        'menu' => ['open' => 'Open'],
    ]);
});

it('suggests translations from exact source-value memory matches', function (): void {
    File::put($this->appLanguagePath . '/en/messages.php', <<<'PHP'
<?php

declare(strict_types=1);

return [
    'title' => 'Hello',
    'alternate' => 'Hello',
];
PHP);

    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', [
        'title' => 'Bonjour',
    ]);

    $suggestions = BuildTranslationMemorySuggestionsAction::run('app', 'en', 'fr', [
        new TranslationEntryData('alternate', 'Hello', null, 'missing', true),
    ]);

    expect($suggestions)->toHaveCount(1)
        ->and($suggestions[0]->key)->toBe('alternate')
        ->and($suggestions[0]->value)->toBe('Bonjour');
});

it('rejects translated strings that violate configured glossary terms', function (): void {
    config()->set('capell-translation-manager.glossary.fr', [
        'CMS' => 'SGC',
    ]);

    File::put($this->appLanguagePath . '/en/messages.php', <<<'PHP'
<?php

declare(strict_types=1);

return [
    'product' => 'Capell CMS',
];
PHP);

    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', [
        'product' => 'Gestionnaire Capell',
    ]);
})->throws(InvalidArgumentException::class, 'The product translation must use "SGC" for the glossary term "CMS".');

it('can write package source files only when package source writes are enabled', function (): void {
    config()->set('capell-translation-manager.package_source_writes', true);

    SaveTranslationEntriesAction::run('package:capell-app/fixture-package', 'php:package', 'fr', [
        'heading' => 'Titre source',
    ]);

    $sourcePath = $this->packagePath . '/resources/lang/fr/package.php';
    $overridePath = lang_path('vendor/capell-fixture-package/fr/package.php');
    $values = require $sourcePath;

    expect(File::exists($sourcePath))->toBeTrue()
        ->and(File::exists($overridePath))->toBeFalse()
        ->and($values['heading'])->toBe('Titre source');
});

it('skips unknown keys and blank cells and reports them by row on import', function (): void {
    $csv = "key,source_value,target_value,status\ntitle,Hello,Salut,changed\nnested.body,Welcome,,missing\nghost.key,,Fantôme,extra\n";

    $result = ImportTranslationEntriesFromCsvAction::run('app', 'php:messages', 'fr', $csv);

    expect($result->importedCount)->toBe(1)
        ->and($result->skippedCount)->toBe(2)
        ->and($result->diagnostics)->toBe([
            ['position' => 3, 'reason' => 'blank_value'],
            ['position' => 4, 'reason' => 'unknown_key'],
        ])
        ->and(File::getRequire($this->appLanguagePath . '/fr/messages.php'))->toBe(['title' => 'Salut']);
});

it('neutralises spreadsheet formulas on export and restores them on import', function (): void {
    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', ['title' => '=HYPERLINK("http://example.test")']);

    $csv = ExportTranslationEntriesToCsvAction::run('app', 'php:messages', 'en', 'fr');

    expect($csv)->toContain("'=HYPERLINK")
        ->and($csv)->not->toContain(',=HYPERLINK');

    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', ['title' => 'Bonjour']);
    ImportTranslationEntriesFromCsvAction::run('app', 'php:messages', 'fr', $csv);

    expect(data_get(File::getRequire($this->appLanguagePath . '/fr/messages.php'), 'title'))->toBe('=HYPERLINK("http://example.test")');
});

it('checks plural forms only for plural strings and against the selected source locale', function (): void {
    File::put($this->appLanguagePath . '/en/messages.php', "<?php return ['nav' => 'Home | About', 'items' => '{0} None|{1} One|[2,*] :count items'];");
    File::ensureDirectoryExists($this->appLanguagePath . '/de');
    File::put($this->appLanguagePath . '/de/messages.php', "<?php return ['nav' => 'Start'];");

    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', ['nav' => 'Accueil']);

    expect(function (): void {
        SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', ['items' => '{0} Aucun|[2,*] :count articles']);
    })
        ->toThrow(TranslationValidationException::class)
        ->and(data_get(File::getRequire($this->appLanguagePath . '/fr/messages.php'), 'nav'))->toBe('Accueil');

    // Against a German source whose string has a placeholder, the French edit must keep it.
    File::put($this->appLanguagePath . '/de/messages.php', "<?php return ['nav' => 'Start :name'];");

    expect(function (): void {
        SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', ['nav' => 'Accueil'], 'de');
    })
        ->toThrow(TranslationValidationException::class);
});

it('accepts the plural forms and capital placeholders a language needs', function (string $locale, string $source, string $translation): void {
    File::put($this->appLanguagePath . '/en/messages.php', '<?php return ' . var_export(['line' => $source], true) . ';');

    SaveTranslationEntriesAction::run('app', 'php:messages', $locale, ['line' => $translation]);

    expect(data_get(File::getRequire($this->appLanguagePath . '/' . $locale . '/messages.php'), 'line'))->toBe($translation);
})->with([
    'three plural forms in Polish' => ['pl', ':count file|:count files', ':count plik|:count pliki|:count plików'],
    'one form in Japanese' => ['ja', 'One file|:count files', ':count 件のファイル'],
    'a sentence that starts with the placeholder' => ['de', 'The :attribute is required.', ':Attribute ist erforderlich.'],
]);

it('remembers translation memory until a translation is written', function (): void {
    Cache::flush();
    $entries = [new TranslationEntryData('items', 'Hello', null, 'missing', true)];
    File::put($this->appLanguagePath . '/fr/messages.php', '<?php return [];');

    $first = BuildTranslationMemorySuggestionsAction::run('app', 'en', 'fr', $entries);
    expect($first)->toHaveCount(0);

    File::put($this->appLanguagePath . '/fr/messages.php', "<?php return ['title' => 'Salut'];");

    // Still remembered: the file changed on disk without a write through the store.
    expect(BuildTranslationMemorySuggestionsAction::run('app', 'en', 'fr', $entries))->toHaveCount(0);

    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', ['title' => 'Salut']);

    expect(BuildTranslationMemorySuggestionsAction::run('app', 'en', 'fr', $entries))->toHaveCount(1);
});

it('imports XLIFF 2.0 units and reduces inline tags to what the translator sees', function (): void {
    $xliff = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<xliff xmlns="urn:oasis:names:tc:xliff:document:2.0" version="2.0" srcLang="en" trgLang="fr">
  <file id="f1">
    <unit id="title"><segment><source>Hello</source><target>Salut <pc id="1">tout</pc> <ph id="2" equiv=":name"/></target></segment></unit>
    <unit id="nested.body"><segment><source>Welcome</source><target>Bienvenue</target></segment></unit>
  </file>
</xliff>
XML;

    $result = ImportTranslationEntriesFromXliffAction::run('app', 'php:messages', 'fr', $xliff);

    expect($result->importedCount)->toBe(2)
        ->and($result->skippedCount)->toBe(0)
        ->and(data_get(File::getRequire($this->appLanguagePath . '/fr/messages.php'), 'title'))->toBe('Salut tout :name')
        ->and(data_get(File::getRequire($this->appLanguagePath . '/fr/messages.php'), 'nested.body'))->toBe('Bienvenue');
});

it('exports XLIFF 2.0 that its own importer reads back', function (): void {
    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', ['title' => 'Salut']);

    $xliff = ExportTranslationEntriesToXliffAction::run('app', 'php:messages', 'en', 'fr', '2.0');
    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', ['title' => 'Autre']);
    ImportTranslationEntriesFromXliffAction::run('app', 'php:messages', 'fr', $xliff);

    expect($xliff)->toContain('urn:oasis:names:tc:xliff:document:2.0')
        ->and(data_get(File::getRequire($this->appLanguagePath . '/fr/messages.php'), 'title'))->toBe('Salut');
});

it('previews an import without writing anything', function (string $format): void {
    $before = File::get($this->appLanguagePath . '/fr/messages.php');

    $result = match ($format) {
        'csv' => ImportTranslationEntriesFromCsvAction::run('app', 'php:messages', 'fr', "key,target_value\ntitle,Salut\nghost,X\n", true),
        'po' => ImportTranslationEntriesFromPoAction::run('app', 'php:messages', 'fr', "msgctxt \"title\"\nmsgid \"Hello\"\nmsgstr \"Salut\"\n", true),
        default => ImportTranslationEntriesFromXliffAction::run('app', 'php:messages', 'fr', '<xliff version="1.2"><file><body><trans-unit id="title"><target>Salut</target></trans-unit></body></file></xliff>', true),
    };

    expect($result->dryRun)->toBeTrue()
        ->and($result->importedCount)->toBe(1)
        ->and(File::get($this->appLanguagePath . '/fr/messages.php'))->toBe($before);
})->with(['csv', 'po', 'xliff']);

it('forgets translation memory on a write when the cache returns the memory version as a numeric string', function (): void {
    useTranslationMemoryNumericStringCache();
    $entries = [new TranslationEntryData('items', 'Hello', null, 'missing', true)];
    File::put($this->appLanguagePath . '/fr/messages.php', '<?php return [];');
    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', ['other' => 'Autre']);

    expect(BuildTranslationMemorySuggestionsAction::run('app', 'en', 'fr', $entries))->toHaveCount(0);

    SaveTranslationEntriesAction::run('app', 'php:messages', 'fr', ['title' => 'Salut']);

    expect(BuildTranslationMemorySuggestionsAction::run('app', 'en', 'fr', $entries))->toHaveCount(1);
});

/** Makes the default cache return stored numbers as numeric strings, as the Redis store (and Valkey) does. */
function useTranslationMemoryNumericStringCache(): void
{
    Cache::extend('translation-memory-numeric-strings', fn (): Repository => Cache::repository(new class extends ArrayStore
    {
        #[Override]
        public function get($key): mixed
        {
            $value = parent::get($key);

            return is_int($value) || is_float($value) ? (string) $value : $value;
        }
    }));
    config()->set('cache.stores.translation-memory-numeric-strings', ['driver' => 'translation-memory-numeric-strings']);
    config()->set('cache.default', 'translation-memory-numeric-strings');
}
