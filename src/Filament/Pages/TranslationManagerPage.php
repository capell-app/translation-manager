<?php

declare(strict_types=1);

namespace Capell\TranslationManager\Filament\Pages;

use BackedEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Support\Notifications\FailureReason;
use Capell\TranslationManager\Actions\CreateLocaleFilesAction;
use Capell\TranslationManager\Actions\DuplicateLocaleAction;
use Capell\TranslationManager\Actions\ExportTranslationEntriesToCsvAction;
use Capell\TranslationManager\Actions\ExportTranslationEntriesToPoAction;
use Capell\TranslationManager\Actions\ExportTranslationEntriesToXliffAction;
use Capell\TranslationManager\Actions\FilterTranslationEntriesAction;
use Capell\TranslationManager\Actions\FindNextTranslationWorkAction;
use Capell\TranslationManager\Actions\ImportTranslationEntriesFromCsvAction;
use Capell\TranslationManager\Actions\ImportTranslationEntriesFromPoAction;
use Capell\TranslationManager\Actions\ImportTranslationEntriesFromXliffAction;
use Capell\TranslationManager\Actions\ListInstalledLocalesAction;
use Capell\TranslationManager\Actions\ListTranslationFilesAction;
use Capell\TranslationManager\Actions\ListTranslationSourcesAction;
use Capell\TranslationManager\Actions\LoadTranslationComparisonAction;
use Capell\TranslationManager\Actions\QueueTranslationScanAction;
use Capell\TranslationManager\Actions\SaveTranslationEntriesAction;
use Capell\TranslationManager\Actions\TranslateSelectedEntriesAction;
use Capell\TranslationManager\Contracts\TranslationAITranslator;
use Capell\TranslationManager\Data\LocaleSummaryData;
use Capell\TranslationManager\Data\TranslationEntryData;
use Capell\TranslationManager\Data\TranslationFileData;
use Capell\TranslationManager\Data\TranslationImportData;
use Capell\TranslationManager\Data\TranslationLocaleOperationData;
use Capell\TranslationManager\Data\TranslationSourceData;
use Capell\TranslationManager\Exceptions\AITranslationRefusedException;
use Capell\TranslationManager\Exceptions\TranslationImportFormatException;
use Capell\TranslationManager\Exceptions\TranslationValidationException;
use Capell\TranslationManager\Models\TranslationScanRun;
use Capell\TranslationManager\Support\TranslationManagerAuthorization;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Override;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class TranslationManagerPage extends Page
{
    private const string SESSION_SELECTION_KEY = 'capell.translation-manager.selection';

    public ?string $sourceKey = null;

    public string $sourceLocale = 'en';

    public ?string $targetLocale = null;

    public ?string $fileKey = null;

    public string $filter = 'needs_attention';

    /** @var array<int, array{key: string, label: string}> */
    public array $sources = [];

    /** @var list<array{locale: string, fileCount: int, sourceAvailable: bool, overrideAvailable: bool}> */
    public array $locales = [];

    /** @var array<int, array{key: string, label: string, type: string, relativePath: string}> */
    public array $files = [];

    /** @var list<array{index: int, key: string, sourceValue: string|null, targetValue: string|null, status: string, editable: bool}> */
    public array $entries = [];

    /** @var array<string, string|null> */
    public array $originalEntryValues = [];

    public int $unsavedEntryCount = 0;

    public ?string $focusedEntryKey = null;

    public ?string $continueMessage = null;

    /** @var ?array{property: string, value: string|null, label: string} */
    public ?array $pendingNavigation = null;

    /** @var array<int, array{locale: string, fileCount: int, entryCount: int, missing: int, stale: int, changed: int, same: int, extra: int, fallback: int, ready: bool}> */
    public array $readinessMatrix = [];

    #[Locked]
    public ?TranslationImportData $pendingImport = null;

    #[Locked]
    public ?TranslationLocaleOperationData $pendingLocaleOperation = null;

    /** @var array<int, string> */
    public array $selectedEntryKeys = [];

    /** @var array<string, string> */
    public array $pendingAiSuggestions = [];

    /** @var array<int, array{key: string, path: string, line: int}> */
    public array $missingCodeKeys = [];

    public ?int $readinessScanRunId = null;

    public ?int $missingKeysScanRunId = null;

    public ?string $readinessScanStatus = null;

    public ?string $missingKeysScanStatus = null;

    /** @var array{sourceKey: string|null, sourceLocale: string, targetLocale: string|null, fileKey: string|null, filter: string} */
    public array $committedSelection = [
        'sourceKey' => null,
        'sourceLocale' => 'en',
        'targetLocale' => null,
        'fileKey' => null,
        'filter' => 'needs_attention',
    ];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLanguage;

    protected static ?string $slug = 'translation-manager';

    protected static ?int $navigationSort = 91;

    protected string $view = 'capell-translation-manager::filament.pages.translation-manager';

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-translation-manager::package.navigation_label');
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Developer;
    }

    #[Override]
    public static function canAccess(): bool
    {
        return TranslationManagerAuthorization::canView();
    }

    #[Override]
    public function getTitle(): string
    {
        return (string) __('capell-translation-manager::package.title');
    }

    public function mount(): void
    {
        $selection = session()->get(self::SESSION_SELECTION_KEY, []);
        $configuredSourceLocale = config('capell-translation-manager.source_locale', 'en');
        $this->sourceLocale = is_array($selection) && is_string($selection['sourceLocale'] ?? null)
            ? $selection['sourceLocale']
            : (is_string($configuredSourceLocale) ? $configuredSourceLocale : 'en');
        $this->targetLocale = is_array($selection) && is_string($selection['targetLocale'] ?? null) ? $selection['targetLocale'] : null;
        $this->fileKey = is_array($selection) && is_string($selection['fileKey'] ?? null) ? $selection['fileKey'] : null;
        $this->filter = is_array($selection) && is_string($selection['filter'] ?? null) ? $selection['filter'] : 'needs_attention';

        $this->loadSources();
        $savedSourceKey = is_array($selection) && is_string($selection['sourceKey'] ?? null) ? $selection['sourceKey'] : null;
        $sourceKeys = array_column($this->sources, 'key');
        $this->sourceKey = in_array($savedSourceKey, $sourceKeys, true) ? $savedSourceKey : ($this->sources[0]['key'] ?? null);
        $this->refreshBrowser();
    }

    public function updatedSourceKey(): void
    {
        if ($this->guardDirtyNavigation('sourceKey', $this->sourceKey, __('capell-translation-manager::package.source'))) {
            return;
        }

        $this->fileKey = null;
        $this->targetLocale = null;
        $this->filter = 'needs_attention';
        $this->refreshBrowser();
    }

    public function updatedSourceLocale(): void
    {
        if ($this->guardDirtyNavigation('sourceLocale', $this->sourceLocale, __('capell-translation-manager::package.source_locale'))) {
            return;
        }

        $this->filter = 'needs_attention';
        $this->refreshFiles();
        $this->loadEntries();
        $this->refreshReadinessMatrix(force: true);
        $this->commitSelection();
    }

    public function updatedTargetLocale(): void
    {
        if ($this->guardDirtyNavigation('targetLocale', $this->targetLocale, __('capell-translation-manager::package.target_locale'))) {
            return;
        }

        $this->filter = 'needs_attention';
        $this->refreshFiles();
        $this->loadEntries();
        $this->commitSelection();
    }

    public function updatedFileKey(): void
    {
        if ($this->guardDirtyNavigation('fileKey', $this->fileKey, __('capell-translation-manager::package.file'))) {
            return;
        }

        $this->filter = 'needs_attention';
        $this->loadEntries();
        $this->commitSelection();
    }

    public function updatedFilter(): void
    {
        $this->rememberSelection();
    }

    public function refreshBrowser(bool $forceReadinessScan = false): void
    {
        if ($this->hasUnsavedChanges()) {
            $this->pendingNavigation = ['property' => 'reload', 'value' => $forceReadinessScan ? '1' : null, 'label' => __('capell-translation-manager::package.reload_translations')];

            return;
        }

        $this->reloadBrowser($forceReadinessScan);
    }

    public function refreshScanResults(): void
    {
        $this->refreshScanResult(QueueTranslationScanAction::Readiness, $this->readinessScanRunId);
        $this->refreshScanResult(QueueTranslationScanAction::MissingKeys, $this->missingKeysScanRunId);
    }

    public function scanStatusLabel(string $status): string
    {
        return match ($status) {
            'running' => (string) __('capell-translation-manager::package.scan_status_running'),
            'succeeded' => (string) __('capell-translation-manager::package.scan_status_finished'),
            'failed' => (string) __('capell-translation-manager::package.scan_status_failed'),
            'stuck' => (string) __('capell-translation-manager::package.scan_status_stuck'),
            default => (string) __('capell-translation-manager::package.scan_status_waiting'),
        };
    }

    public function saveTranslations(): bool
    {
        TranslationManagerAuthorization::authorizeManage();

        if ($this->sourceKey === null || $this->fileKey === null || $this->targetLocale === null) {
            return false;
        }

        try {
            SaveTranslationEntriesAction::run(
                $this->sourceKey,
                $this->fileKey,
                $this->targetLocale,
                $this->currentDirtyEditableTranslationValues(),
                $this->sourceLocale,
            );
        } catch (TranslationValidationException $exception) {
            Notification::make()
                ->title(__('capell-translation-manager::package.save_failed'))
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return false;
        } catch (Throwable $throwable) {
            Notification::make()
                ->title(__('capell-translation-manager::package.save_failed'))
                ->body(FailureReason::of($throwable)->toHtml())
                ->danger()
                ->send();

            return false;
        }

        $this->loadEntries();
        $this->queueReadinessScan();

        Notification::make()
            ->title(__('capell-translation-manager::package.saved'))
            ->success()
            ->send();

        return true;
    }

    public function saveAndContinue(): void
    {
        if ($this->saveTranslations()) {
            $this->applyPendingNavigation();
        }
    }

    public function discardChangesAndContinue(): void
    {
        if (! in_array($this->pendingNavigation['property'] ?? null, ['import', 'localeOperation'], true)) {
            $this->loadEntries();
        }

        $this->applyPendingNavigation();
    }

    public function stayOnCurrentFile(): void
    {
        $this->pendingNavigation = null;
        $this->pendingImport = null;
        $this->pendingLocaleOperation = null;
        $this->refreshDirtyState();
    }

    public function acceptAiSuggestion(string $key): void
    {
        if (! array_key_exists($key, $this->pendingAiSuggestions)) {
            return;
        }

        foreach ($this->entries as $index => $entry) {
            if ($entry['key'] !== $key) {
                continue;
            }

            if (! $entry['editable']) {
                continue;
            }

            $this->entries[$index]['targetValue'] = $this->pendingAiSuggestions[$key];
            unset($this->pendingAiSuggestions[$key]);
            $this->refreshDirtyState();

            return;
        }
    }

    public function rejectAiSuggestion(string $key): void
    {
        unset($this->pendingAiSuggestions[$key]);
    }

    /**
     * @return array<int, array{index: int, key: string, sourceValue: string|null, targetValue: string|null, status: string, editable: bool}>
     */
    public function filteredEntries(): array
    {
        return FilterTranslationEntriesAction::run($this->entries, $this->filter);
    }

    public function aiAvailable(): bool
    {
        return resolve(TranslationAITranslator::class)->available();
    }

    public function dirtyEntryCount(): int
    {
        $currentValues = [];

        foreach ($this->entries as $entry) {
            if ($entry['editable']) {
                $currentValues[$entry['key']] = is_string($entry['targetValue'])
                    ? $entry['targetValue']
                    : null;
            }
        }

        $dirtyKeys = array_unique(array_merge(array_keys($this->originalEntryValues), array_keys($currentValues)));

        return count(array_filter(
            $dirtyKeys,
            fn (string $key): bool => ($this->originalEntryValues[$key] ?? null) !== ($currentValues[$key] ?? null),
        ));
    }

    public function hasUnsavedChanges(): bool
    {
        return $this->dirtyEntryCount() > 0;
    }

    /** @return array{locale: string, fileCount: int, entryCount: int, missing: int, stale: int, changed: int, same: int, extra: int, fallback: int, ready: bool}|null */
    public function selectedReadiness(): ?array
    {
        if ($this->targetLocale === null) {
            return null;
        }

        foreach ($this->readinessMatrix as $readiness) {
            if ($readiness['locale'] === $this->targetLocale) {
                return $readiness;
            }
        }

        return null;
    }

    public function continueTranslating(): void
    {
        if ($this->sourceKey === null || $this->targetLocale === null) {
            return;
        }

        $nextWork = FindNextTranslationWorkAction::run($this->sourceKey, $this->sourceLocale, $this->targetLocale);
        $this->continueMessage = null;

        if ($nextWork === null) {
            $this->continueMessage = __('capell-translation-manager::package.locale_ready_for_review');

            return;
        }

        if ($this->fileKey !== $nextWork->fileKey) {
            if ($this->guardDirtyNavigation('fileKey', $nextWork->fileKey, __('capell-translation-manager::package.file'))) {
                return;
            }

            $this->fileKey = $nextWork->fileKey;
            $this->loadEntries();
        }

        $this->filter = 'needs_attention';
        $this->focusedEntryKey = $nextWork->key;
        $this->commitSelection();
        $this->dispatch('translation-manager-focus-entry', id: 'translation-entry-' . hash('xxh128', $nextWork->key));
    }

    /**
     * @return array<string, string>
     */
    public function localeOptions(): array
    {
        return collect($this->locales)
            ->mapWithKeys(fn (array $locale): array => [$locale['locale'] => $locale['locale']])
            ->all();
    }

    public function updatedEntries(): void
    {
        $this->refreshDirtyState();
    }

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            Action::make('createLocale')
                ->visible(fn (): bool => TranslationManagerAuthorization::canManage())
                ->label(__('capell-translation-manager::package.create_locale'))
                ->icon(Heroicon::OutlinedPlusCircle)
                ->extraAttributes(['class' => 'hidden'])
                ->schema([
                    TextInput::make('locale')
                        ->label(__('capell-translation-manager::package.locale'))
                        ->required(),
                ])
                ->action(function (array $data): void {
                    if ($this->sourceKey === null) {
                        return;
                    }

                    $this->requestLocaleOperation(new TranslationLocaleOperationData(
                        targetLocale: (string) $data['locale'],
                    ));
                }),
            Action::make('duplicateLocale')
                ->visible(fn (): bool => TranslationManagerAuthorization::canManage())
                ->label(__('capell-translation-manager::package.duplicate_locale'))
                ->icon(Heroicon::OutlinedDocumentDuplicate)
                ->modalDescription(__('capell-translation-manager::package.duplicate_locale_description'))
                ->extraAttributes(['class' => 'hidden'])
                ->schema([
                    Select::make('from_locale')
                        ->label(__('capell-translation-manager::package.from_locale'))
                        ->options(fn (): array => $this->localeOptions())
                        ->required(),
                    TextInput::make('target_locale')
                        ->label(__('capell-translation-manager::package.target_locale'))
                        ->required(),
                ])
                ->action(function (array $data): void {
                    if ($this->sourceKey === null) {
                        return;
                    }

                    $this->requestLocaleOperation(new TranslationLocaleOperationData(
                        targetLocale: (string) $data['target_locale'],
                        fromLocale: (string) $data['from_locale'],
                    ));
                }),
            Action::make('translateSelected')
                // AI stays out of sight until a provider key is connected: no disabled button, no explanation.
                ->visible(fn (): bool => TranslationManagerAuthorization::canManage() && $this->aiAvailable())
                ->label(__('capell-translation-manager::package.translate_selected'))
                ->icon(Heroicon::OutlinedSparkles)
                ->extraAttributes(['class' => 'hidden'])
                ->action(function (): void {
                    $this->translateSelectedEntries();
                }),
            Action::make('exportCsv')
                ->label(__('capell-translation-manager::package.export_csv'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->extraAttributes(['class' => 'hidden'])
                ->action(fn (): ?StreamedResponse => $this->exportCurrentFile('csv')),
            Action::make('exportXliff')
                ->label(__('capell-translation-manager::package.export_xliff'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->extraAttributes(['class' => 'hidden'])
                ->action(fn (): ?StreamedResponse => $this->exportCurrentFile('xliff')),
            Action::make('exportXliff2')
                ->label(__('capell-translation-manager::package.export_xliff2'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->extraAttributes(['class' => 'hidden'])
                ->action(fn (): ?StreamedResponse => $this->exportCurrentFile('xliff2')),
            Action::make('exportPo')
                ->label(__('capell-translation-manager::package.export_po'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->extraAttributes(['class' => 'hidden'])
                ->action(fn (): ?StreamedResponse => $this->exportCurrentFile('po')),
            Action::make('importTranslations')
                ->visible(fn (): bool => TranslationManagerAuthorization::canManage())
                ->label(__('capell-translation-manager::package.import_translations'))
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->modalDescription(__('capell-translation-manager::package.import_writes_file'))
                ->extraAttributes(['class' => 'hidden'])
                ->schema([
                    Select::make('format')
                        ->label(__('capell-translation-manager::package.import_format'))
                        ->options([
                            'csv' => __('capell-translation-manager::package.format_csv'),
                            'xliff' => __('capell-translation-manager::package.format_xliff'),
                            'po' => __('capell-translation-manager::package.format_po'),
                        ])
                        ->default('csv')
                        ->required(),
                    FileUpload::make('file')
                        ->label(__('capell-translation-manager::package.import_file'))
                        ->helperText(__('capell-translation-manager::package.import_file_help', ['size' => (int) ceil($this->importMaxBytes() / 1024)]))
                        ->maxSize((int) ceil($this->importMaxBytes() / 1024))
                        ->acceptedFileTypes(['text/csv', 'application/vnd.ms-excel', 'text/plain', 'application/xml', 'text/xml', 'application/x-xliff+xml', 'text/x-gettext-translation', 'application/octet-stream'])
                        ->storeFiles(false)
                        ->columnSpanFull(),
                    Textarea::make('contents')
                        ->label(__('capell-translation-manager::package.import_contents'))
                        ->helperText(__('capell-translation-manager::package.import_contents_help'))
                        ->rows(12)
                        ->columnSpanFull(),
                    Toggle::make('dry_run')
                        ->label(__('capell-translation-manager::package.import_dry_run'))
                        ->helperText(__('capell-translation-manager::package.import_dry_run_help'))
                        ->default(false),
                ])
                ->action(function (array $data): void {
                    $import = $this->importFromForm($data);

                    if (! $import instanceof TranslationImportData) {
                        return;
                    }

                    if (! $import->dryRun && $this->hasUnsavedChanges()) {
                        $this->pendingImport = $import;
                        $this->pendingNavigation = ['property' => 'import', 'value' => null, 'label' => __('capell-translation-manager::package.import_translations')];

                        return;
                    }

                    $this->importCurrentFile($import);
                }),
            Action::make('publishReadiness')
                ->label(__('capell-translation-manager::package.publish_readiness'))
                ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                ->extraAttributes(['class' => 'hidden'])
                ->action(function (): void {
                    $this->notifyCurrentPublishReadiness();
                }),
            Action::make('scanMissingKeys')
                ->label(__('capell-translation-manager::package.scan_missing_keys'))
                ->icon(Heroicon::OutlinedMagnifyingGlass)
                ->extraAttributes(['class' => 'hidden'])
                ->action(function (): void {
                    $this->scanMissingCodeKeys();
                }),
            Action::make('saveTranslations')
                ->visible(fn (): bool => TranslationManagerAuthorization::canManage())
                ->label(__('capell-translation-manager::package.save_file'))
                ->icon(Heroicon::OutlinedCloudArrowUp)
                ->color('primary')
                ->action(function (): void {
                    $this->saveTranslations();
                }),
        ];
    }

    private function importMaxBytes(): int
    {
        $max = config('capell-translation-manager.import.max_bytes', 2 * 1024 * 1024);

        return is_numeric($max) ? max(1024, (int) $max) : 2 * 1024 * 1024;
    }

    private function requestLocaleOperation(TranslationLocaleOperationData $operation): void
    {
        TranslationManagerAuthorization::authorizeManage();

        if ($this->hasUnsavedChanges()) {
            $this->pendingLocaleOperation = $operation;
            $this->pendingNavigation = [
                'property' => 'localeOperation',
                'value' => $operation->targetLocale,
                'label' => __('capell-translation-manager::package.target_locale'),
            ];
            $this->refreshDirtyState();

            return;
        }

        $this->applyLocaleOperation($operation);
    }

    private function applyLocaleOperation(TranslationLocaleOperationData $operation): void
    {
        if ($this->sourceKey === null) {
            return;
        }

        try {
            if ($operation->fromLocale === null) {
                CreateLocaleFilesAction::run($this->sourceKey, $operation->targetLocale, $this->sourceLocale);
            } else {
                DuplicateLocaleAction::run($this->sourceKey, $operation->fromLocale, $operation->targetLocale);
            }
        } catch (Throwable $throwable) {
            Notification::make()
                ->title(__('capell-translation-manager::package.locale_operation_failed'))
                ->body(FailureReason::of($throwable)->toHtml())
                ->danger()
                ->send();

            return;
        }

        $this->targetLocale = $operation->targetLocale;
        $this->reloadBrowser();
        $this->queueReadinessScan();

        Notification::make()
            ->title($operation->fromLocale === null
                ? __('capell-translation-manager::package.locale_created')
                : __('capell-translation-manager::package.locale_duplicated'))
            ->success()
            ->send();
    }

    private function reloadBrowser(bool $forceReadinessScan = false): void
    {
        $this->refreshLocales();
        $this->refreshFiles();
        $this->loadEntries();
        $this->refreshReadinessMatrix(force: $forceReadinessScan);
        $this->commitSelection();
    }

    private function loadSources(): void
    {
        $this->sources = array_values(array_map(
            fn (TranslationSourceData $source): array => [
                'key' => $source->key,
                'label' => $source->label,
            ],
            ListTranslationSourcesAction::run(),
        ));
    }

    private function refreshLocales(): void
    {
        if ($this->sourceKey === null) {
            $this->locales = [];

            return;
        }

        $this->locales = array_values(array_map(
            fn (LocaleSummaryData $locale): array => [
                'locale' => $locale->locale,
                'fileCount' => $locale->fileCount,
                'sourceAvailable' => $locale->sourceAvailable,
                'overrideAvailable' => $locale->overrideAvailable,
            ],
            ListInstalledLocalesAction::run($this->sourceKey),
        ));

        $localeNames = array_column($this->locales, 'locale');

        if ($this->targetLocale === null || ! in_array($this->targetLocale, $localeNames, true)) {
            $this->targetLocale = $this->firstDifferentLocale($localeNames) ?? $this->sourceLocale;
        }
    }

    private function refreshFiles(): void
    {
        if ($this->sourceKey === null || $this->targetLocale === null) {
            $this->files = [];
            $this->fileKey = null;

            return;
        }

        $this->files = array_values(array_map(
            fn (TranslationFileData $file): array => [
                'key' => $file->key,
                'label' => $file->label,
                'type' => $file->type,
                'relativePath' => $file->relativePath,
            ],
            ListTranslationFilesAction::run($this->sourceKey, $this->sourceLocale, $this->targetLocale),
        ));

        $fileKeys = array_column($this->files, 'key');

        if ($this->fileKey === null || ! in_array($this->fileKey, $fileKeys, true)) {
            $this->fileKey = $this->files[0]['key'] ?? null;
        }
    }

    private function loadEntries(): void
    {
        $this->selectedEntryKeys = [];
        $this->pendingAiSuggestions = [];

        if ($this->sourceKey === null || $this->fileKey === null || $this->targetLocale === null) {
            $this->entries = [];
            $this->originalEntryValues = [];
            $this->refreshDirtyState();

            return;
        }

        $this->entries = array_values(collect(LoadTranslationComparisonAction::run($this->sourceKey, $this->fileKey, $this->sourceLocale, $this->targetLocale))
            ->map(fn (TranslationEntryData $entry, int $index): array => [
                'index' => $index,
                'key' => $entry->key,
                'sourceValue' => $entry->sourceValue,
                'targetValue' => $entry->targetValue,
                'status' => $entry->status,
                'editable' => $entry->editable,
            ])
            ->values()
            ->all());

        $this->originalEntryValues = collect($this->entries)
            ->filter(fn (array $entry): bool => $entry['editable'])
            ->mapWithKeys(fn (array $entry): array => [$entry['key'] => $entry['targetValue']])
            ->all();
        $this->refreshDirtyState();
    }

    private function refreshReadinessMatrix(bool $force = false): void
    {
        if ($this->sourceKey === null) {
            $this->readinessMatrix = [];

            return;
        }

        $latestRun = $this->latestSuccessfulScan(QueueTranslationScanAction::Readiness);
        $this->readinessMatrix = $this->readinessResultRows($latestRun);

        if ($force || ! $latestRun instanceof TranslationScanRun) {
            $this->queueReadinessScan();
        }
    }

    private function exportCurrentFile(string $format): ?StreamedResponse
    {
        if ($this->sourceKey === null || $this->fileKey === null || $this->targetLocale === null) {
            return null;
        }

        $contents = match ($format) {
            'xliff' => ExportTranslationEntriesToXliffAction::run($this->sourceKey, $this->fileKey, $this->sourceLocale, $this->targetLocale),
            'xliff2' => ExportTranslationEntriesToXliffAction::run($this->sourceKey, $this->fileKey, $this->sourceLocale, $this->targetLocale, '2.0'),
            'po' => ExportTranslationEntriesToPoAction::run($this->sourceKey, $this->fileKey, $this->sourceLocale, $this->targetLocale),
            default => ExportTranslationEntriesToCsvAction::run($this->sourceKey, $this->fileKey, $this->sourceLocale, $this->targetLocale),
        };

        return response()->streamDownload(
            static function () use ($contents): void {
                echo $contents;
            },
            $this->downloadFilename($format),
            ['Content-Type' => match ($format) {
                'xliff', 'xliff2' => 'application/x-xliff+xml',
                'po' => 'text/x-gettext-translation',
                default => 'text/csv',
            }],
        );
    }

    /**
     * Builds the import from the uploaded file, or the pasted text when no file was chosen,
     * and refuses anything over the size cap before it is parsed.
     *
     * @param  array<string, mixed>  $data
     */
    private function importFromForm(array $data): ?TranslationImportData
    {
        $file = $data['file'] ?? null;
        $file = is_array($file) ? (reset($file) ?: null) : $file;

        $contents = $file instanceof TemporaryUploadedFile ? (string) file_get_contents($file->getRealPath()) : (is_string($data['contents'] ?? null) ? $data['contents'] : '');
        $format = is_string($data['format'] ?? null) ? $data['format'] : 'csv';

        if (strlen($contents) > $this->importMaxBytes()) {
            Notification::make()
                ->title(__('capell-translation-manager::package.import_failed'))
                ->body(__('capell-translation-manager::package.import_too_large', ['size' => (int) ceil($this->importMaxBytes() / 1024)]))
                ->danger()
                ->send();

            return null;
        }

        return new TranslationImportData($format, $contents, ($data['dry_run'] ?? false) === true);
    }

    private function importCurrentFile(TranslationImportData $data): bool
    {
        TranslationManagerAuthorization::authorizeManage();

        if ($this->sourceKey === null || $this->fileKey === null || $this->targetLocale === null) {
            return false;
        }

        $contents = $data->contents;
        try {
            $result = match ($data->format) {
                'xliff' => ImportTranslationEntriesFromXliffAction::run($this->sourceKey, $this->fileKey, $this->targetLocale, $contents, $data->dryRun),
                'po' => ImportTranslationEntriesFromPoAction::run($this->sourceKey, $this->fileKey, $this->targetLocale, $contents, $data->dryRun),
                default => ImportTranslationEntriesFromCsvAction::run($this->sourceKey, $this->fileKey, $this->targetLocale, $contents, $data->dryRun),
            };
        } catch (TranslationImportFormatException $exception) {
            $message = match ($exception->reason) {
                'csv_headers' => __('capell-translation-manager::package.import_csv_headers'),
                'po_empty' => __('capell-translation-manager::package.import_po_empty'),
                'xliff_empty' => __('capell-translation-manager::package.import_xliff_empty'),
                'xliff_doctype' => __('capell-translation-manager::package.import_xliff_doctype'),
                'xliff_xml' => __('capell-translation-manager::package.import_xliff_xml'),
                default => __('capell-translation-manager::package.import_failed'),
            };
            Notification::make()->title(__('capell-translation-manager::package.import_failed'))->body($message)->danger()->send();

            return false;
        } catch (Throwable $throwable) {
            Notification::make()->title(__('capell-translation-manager::package.import_failed'))->body(FailureReason::of($throwable)->toHtml())->danger()->send();

            return false;
        }

        if (! $result->dryRun) {
            $this->reloadBrowser(forceReadinessScan: true);
        }

        $details = [];
        foreach (array_slice($result->diagnostics, 0, 10) as $diagnostic) {
            if (! is_int($diagnostic['position']) || $diagnostic['position'] < 1) {
                continue;
            }

            $reason = match ($diagnostic['reason']) {
                'missing_key' => __('capell-translation-manager::package.import_missing_key'),
                'missing_context' => __('capell-translation-manager::package.import_missing_context'),
                'missing_target' => __('capell-translation-manager::package.import_missing_target'),
                'unknown_key' => __('capell-translation-manager::package.import_unknown_key'),
                'blank_value' => __('capell-translation-manager::package.import_blank_value'),
                'invalid_value' => __('capell-translation-manager::package.import_invalid_value'),
                default => __('capell-translation-manager::package.import_invalid_entry'),
            };
            $details[] = __('capell-translation-manager::package.import_entry_reason', [
                'position' => $diagnostic['position'], 'reason' => $reason,
            ]);
        }

        if ($result->skippedCount > 0) {
            $details[] = __('capell-translation-manager::package.import_correct_and_retry');
        }

        $notification = Notification::make()
            ->title($result->dryRun
                ? __('capell-translation-manager::package.import_preview', [
                    'imported' => $result->importedCount,
                    'skipped' => $result->skippedCount,
                ])
                : __('capell-translation-manager::package.imported', [
                    'imported' => $result->importedCount,
                    'skipped' => $result->skippedCount,
                ]))
            ->body(implode(' ', $details));
        $result->skippedCount > 0 ? $notification->warning() : $notification->success();
        $notification->send();

        return true;
    }

    private function notifyCurrentPublishReadiness(): void
    {
        if ($this->sourceKey === null || $this->targetLocale === null) {
            return;
        }

        $this->queueReadinessScan();

        Notification::make()
            ->title(__('capell-translation-manager::package.scan_queued'))
            ->success()
            ->send();
    }

    private function scanMissingCodeKeys(): void
    {
        if ($this->sourceKey === null) {
            return;
        }

        $run = QueueTranslationScanAction::run(QueueTranslationScanAction::MissingKeys, $this->sourceKey, $this->sourceLocale);
        $run->refresh();

        $this->missingKeysScanRunId = $this->scanRunId($run);
        $this->missingKeysScanStatus = $run->status;
        $this->refreshScanResult(QueueTranslationScanAction::MissingKeys, $this->missingKeysScanRunId);

        Notification::make()
            ->title(__('capell-translation-manager::package.scan_queued'))
            ->success()
            ->send();
    }

    private function queueReadinessScan(): void
    {
        if ($this->sourceKey === null) {
            return;
        }

        $run = QueueTranslationScanAction::run(QueueTranslationScanAction::Readiness, $this->sourceKey, $this->sourceLocale);
        $run->refresh();

        $this->readinessScanRunId = $this->scanRunId($run);
        $this->readinessScanStatus = $run->status;
        $this->refreshScanResult(QueueTranslationScanAction::Readiness, $this->readinessScanRunId);
    }

    private function latestSuccessfulScan(string $type): ?TranslationScanRun
    {
        if ($this->sourceKey === null) {
            return null;
        }

        return TranslationScanRun::query()
            ->where('type', $type)
            ->where('source_key', $this->sourceKey)
            ->where('source_locale', $this->sourceLocale)
            ->where('status', 'succeeded')
            ->latest('id')
            ->first();
    }

    /** @return list<array<string, mixed>> */
    private function scanResultRows(?TranslationScanRun $run): array
    {
        if (! $run instanceof TranslationScanRun || ! is_array($run->result)) {
            return [];
        }

        $rows = [];

        foreach ($run->result as $row) {
            if (! is_array($row)) {
                continue;
            }

            $normalized = [];
            foreach ($row as $key => $value) {
                if (is_string($key)) {
                    $normalized[$key] = $value;
                }
            }

            $rows[] = $normalized;
        }

        return $rows;
    }

    /** @return list<array{locale: string, fileCount: int, entryCount: int, missing: int, stale: int, changed: int, same: int, extra: int, fallback: int, ready: bool}> */
    private function readinessResultRows(?TranslationScanRun $run): array
    {
        $rows = [];
        foreach ($this->scanResultRows($run) as $row) {
            if (is_string($row['locale'] ?? null)
                && is_int($row['fileCount'] ?? null)
                && is_int($row['entryCount'] ?? null)
                && is_int($row['missing'] ?? null)
                && is_int($row['stale'] ?? null)
                && is_int($row['changed'] ?? null)
                && is_int($row['same'] ?? null)
                && is_int($row['extra'] ?? null)
                && is_int($row['fallback'] ?? null)
                && is_bool($row['ready'] ?? null)) {
                $rows[] = [
                    'locale' => $row['locale'],
                    'fileCount' => $row['fileCount'],
                    'entryCount' => $row['entryCount'],
                    'missing' => $row['missing'],
                    'stale' => $row['stale'],
                    'changed' => $row['changed'],
                    'same' => $row['same'],
                    'extra' => $row['extra'],
                    'fallback' => $row['fallback'],
                    'ready' => $row['ready'],
                ];
            }
        }

        return $rows;
    }

    /** @return list<array{key: string, path: string, line: int}> */
    private function missingKeyResultRows(?TranslationScanRun $run): array
    {
        $rows = [];
        foreach ($this->scanResultRows($run) as $row) {
            if (is_string($row['key'] ?? null) && is_string($row['path'] ?? null) && is_int($row['line'] ?? null)) {
                $rows[] = [
                    'key' => $row['key'],
                    'path' => $row['path'],
                    'line' => $row['line'],
                ];
            }
        }

        return $rows;
    }

    private function scanRunId(TranslationScanRun $run): int
    {
        $runId = $run->getKey();
        throw_unless(is_int($runId), RuntimeException::class, 'Translation scan run must have an integer key.');

        return $runId;
    }

    private function refreshScanResult(string $type, ?int $runId): void
    {
        if ($runId === null) {
            return;
        }

        $run = TranslationScanRun::query()->find($runId);

        if (! $run instanceof TranslationScanRun) {
            return;
        }

        if ($type === QueueTranslationScanAction::Readiness) {
            $this->readinessScanStatus = $run->status;
        } else {
            $this->missingKeysScanStatus = $run->status;
        }

        if ($run->isStuck()) {
            $this->stopWaitingForScan($type);

            return;
        }

        if (! in_array($run->status, ['succeeded', 'failed'], true)) {
            return;
        }

        if ($run->status === 'succeeded') {
            if ($type === QueueTranslationScanAction::Readiness) {
                $this->readinessMatrix = $this->readinessResultRows($run);
                $this->readinessScanRunId = null;
            } else {
                $this->missingCodeKeys = $this->missingKeyResultRows($run);
                $this->missingKeysScanRunId = null;
            }
        }

        if ($run->status === 'failed') {
            Notification::make()
                ->title(__('capell-translation-manager::package.scan_failed'))
                ->danger()
                ->send();

            if ($type === QueueTranslationScanAction::Readiness) {
                $this->readinessScanRunId = null;
            } else {
                $this->missingKeysScanRunId = null;
            }
        }
    }

    private function stopWaitingForScan(string $type): void
    {
        if ($type === QueueTranslationScanAction::Readiness) {
            $this->readinessScanRunId = null;
            $this->readinessScanStatus = 'stuck';

            return;
        }

        $this->missingKeysScanRunId = null;
        $this->missingKeysScanStatus = 'stuck';
    }

    private function downloadFilename(string $format): string
    {
        return str($this->sourceKey . '-' . $this->sourceLocale . '-' . $this->targetLocale . '-' . $this->fileKey)
            ->replace([':', '/', '\\'], '-')
            ->append('.' . match ($format) {
                'xliff', 'xliff2' => 'xlf',
                'po' => 'po',
                default => 'csv',
            })
            ->toString();
    }

    private function translateSelectedEntries(): void
    {
        TranslationManagerAuthorization::authorizeManage();

        if ($this->targetLocale === null) {
            return;
        }

        $entryData = array_values(array_map(
            fn (array $entry): TranslationEntryData => new TranslationEntryData(
                key: $entry['key'],
                sourceValue: is_string($entry['sourceValue']) ? $entry['sourceValue'] : null,
                targetValue: is_string($entry['targetValue']) ? $entry['targetValue'] : null,
                status: $entry['status'],
                editable: $entry['editable'],
            ),
            $this->entries,
        ));

        try {
            $suggestions = TranslateSelectedEntriesAction::run($this->sourceLocale, $this->targetLocale, $entryData, $this->selectedEntryKeys, $this->sourceKey);
        } catch (AITranslationRefusedException $aiTranslationRefusedException) {
            Notification::make()
                ->title(__('capell-translation-manager::package.not_translated'))
                ->body($aiTranslationRefusedException->getMessage())
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        $suggestionsByKey = [];

        foreach ($suggestions as $suggestion) {
            $suggestionsByKey[$suggestion->key] = $suggestion->value;
        }

        $this->pendingAiSuggestions = $suggestionsByKey;

        if ($suggestionsByKey === []) {
            Notification::make()
                ->title(__('capell-translation-manager::package.not_translated'))
                ->body(__('capell-translation-manager::package.no_suggestions'))
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('capell-translation-manager::package.translated'))
            ->success()
            ->send();
    }

    /**
     * @return array<string, string|null>
     */
    private function currentDirtyEditableTranslationValues(): array
    {
        if ($this->sourceKey === null || $this->fileKey === null || $this->targetLocale === null) {
            return [];
        }

        $submittedEntries = collect($this->entries)
            ->keyBy(fn (array $entry): string => $entry['key']);
        $dirtyKeys = $submittedEntries
            ->filter(function (array $entry, string $key): bool {
                $submittedValue = array_key_exists('targetValue', $entry) && is_string($entry['targetValue'])
                    ? $entry['targetValue']
                    : null;

                return ($this->originalEntryValues[$key] ?? null) !== $submittedValue;
            })
            ->keys();

        return collect(LoadTranslationComparisonAction::run(
            $this->sourceKey,
            $this->fileKey,
            $this->sourceLocale,
            $this->targetLocale,
        ))
            ->filter(fn (TranslationEntryData $entry): bool => $entry->editable && $dirtyKeys->containsStrict($entry->key))
            ->mapWithKeys(function (TranslationEntryData $entry) use ($submittedEntries): array {
                $submittedEntry = $submittedEntries->get($entry->key);
                $submittedValue = is_array($submittedEntry) && array_key_exists('targetValue', $submittedEntry)
                    ? $submittedEntry['targetValue']
                    : null;

                return [$entry->key => is_string($submittedValue) ? $submittedValue : null];
            })
            ->all();
    }

    private function rememberSelection(): void
    {
        session()->put(self::SESSION_SELECTION_KEY, [
            'sourceKey' => $this->sourceKey,
            'sourceLocale' => $this->sourceLocale,
            'targetLocale' => $this->targetLocale,
            'fileKey' => $this->fileKey,
            'filter' => $this->filter,
        ]);
    }

    private function commitSelection(): void
    {
        $this->pendingNavigation = null;
        $this->pendingImport = null;
        $this->pendingLocaleOperation = null;
        $this->refreshDirtyState();
        $this->rememberSelection();
        $this->committedSelection = [
            'sourceKey' => $this->sourceKey,
            'sourceLocale' => $this->sourceLocale,
            'targetLocale' => $this->targetLocale,
            'fileKey' => $this->fileKey,
            'filter' => $this->filter,
        ];
    }

    private function refreshDirtyState(): void
    {
        $this->unsavedEntryCount = $this->dirtyEntryCount();
        $this->dispatch('translation-manager-dirty-state', count: $this->unsavedEntryCount);
    }

    private function guardDirtyNavigation(string $property, ?string $desiredValue, string $label): bool
    {
        if (($this->committedSelection[$property] ?? null) === $desiredValue || ! $this->hasUnsavedChanges()) {
            return false;
        }

        $committedValue = $this->committedSelection[$property] ?? null;
        $this->{$property} = $committedValue;
        $this->pendingNavigation = [
            'property' => $property,
            'value' => $desiredValue,
            'label' => $label,
        ];
        $this->refreshDirtyState();

        return true;
    }

    private function applyPendingNavigation(): void
    {
        if ($this->pendingNavigation === null) {
            return;
        }

        $navigation = $this->pendingNavigation;
        if ($navigation['property'] === 'localeOperation') {
            if ($this->pendingLocaleOperation instanceof TranslationLocaleOperationData) {
                $this->applyLocaleOperation($this->pendingLocaleOperation);
            }

            return;
        }

        if ($navigation['property'] === 'import') {
            if ($this->pendingImport instanceof TranslationImportData && $this->importCurrentFile($this->pendingImport)) {
                $this->pendingImport = null;
                $this->pendingNavigation = null;
            }

            return;
        }

        $this->pendingNavigation = null;
        $this->focusedEntryKey = null;

        match ($navigation['property']) {
            'sourceKey' => $this->applySourceKeyNavigation($navigation['value']),
            'sourceLocale' => $this->applySourceLocaleNavigation($navigation['value']),
            'targetLocale' => $this->applyTargetLocaleNavigation($navigation['value']),
            'fileKey' => $this->applyFileNavigation($navigation['value']),
            'reload' => $this->reloadBrowser($navigation['value'] === '1'),
            default => null,
        };
    }

    private function applySourceKeyNavigation(?string $value): void
    {
        $this->sourceKey = $value;
        $this->fileKey = null;
        $this->targetLocale = null;
        $this->filter = 'needs_attention';
        $this->refreshBrowser();
    }

    private function applySourceLocaleNavigation(?string $value): void
    {
        if ($value === null) {
            return;
        }

        $this->sourceLocale = $value;
        $this->filter = 'needs_attention';
        $this->refreshFiles();
        $this->loadEntries();
        $this->refreshReadinessMatrix(force: true);
        $this->commitSelection();
    }

    private function applyTargetLocaleNavigation(?string $value): void
    {
        $this->targetLocale = $value;
        $this->filter = 'needs_attention';
        $this->refreshFiles();
        $this->loadEntries();
        $this->commitSelection();
    }

    private function applyFileNavigation(?string $value): void
    {
        $this->fileKey = $value;
        $this->filter = 'needs_attention';
        $this->loadEntries();
        $this->commitSelection();
    }

    /**
     * @param  array<int, string>  $locales
     */
    private function firstDifferentLocale(array $locales): ?string
    {
        foreach ($locales as $locale) {
            if ($locale !== $this->sourceLocale) {
                return $locale;
            }
        }

        return null;
    }
}
