<?php

declare(strict_types=1);

use Capell\TranslationManager\Bridges\AIOrchestrator\PrismTranslationAITranslator;
use Capell\TranslationManager\Data\TranslationEntryData;
use Capell\TranslationManager\Tests\Fixtures\TranslationPrismProviderFake;
use Capell\TranslationManager\Tests\TranslationManagerTestCase;

uses(TranslationManagerTestCase::class);

it('rejects suggestions that alter protected translation structure', function (string $source, string $translation): void {
    $translator = new PrismTranslationAITranslator(new TranslationPrismProviderFake(json_encode([
        'translations' => ['message' => $translation],
    ], JSON_THROW_ON_ERROR)));

    $suggestions = $translator->translateSelected('en', 'fr', [
        new TranslationEntryData('message', $source, null, 'missing', true),
    ]);

    expect($suggestions)->toBe([]);
})->with([
    'Laravel placeholder removed' => ['Welcome, :name', 'Bienvenue'],
    'braced placeholder changed' => ['Hello {name}', 'Bonjour {user}'],
    'printf placeholder changed' => ['Downloaded %1$s of %2$d files', 'Téléchargé %1$s fichiers'],
    'HTML tag removed' => ['Read <strong>:count</strong> results', 'Lire :count résultats'],
    'HTML tag order changed' => ['Read <strong><em>this</em></strong>', 'Lire <em><strong>ceci</strong></em>'],
    'plural branch removed' => ['{0} None|{1} One|[2,*] :count items', '{0} Aucun|[2,*] :count éléments'],
    'plural selector changed' => ['{0} None|[1,*] :count items', '{1} Aucun|[1,*] :count éléments'],
]);

it('returns suggestions when protected translation structure is preserved', function (): void {
    $translator = new PrismTranslationAITranslator(new TranslationPrismProviderFake(
        '{"translations":{"message":"<strong>Bonjour :name</strong>, vous avez %1$d article|<strong>Bonjour :name</strong>, vous avez %1$d articles"}}',
    ));

    $suggestions = $translator->translateSelected('en', 'fr', [
        new TranslationEntryData(
            'message',
            '<strong>Hello :name</strong>, you have %1$d item|<strong>Hello :name</strong>, you have %1$d items',
            null,
            'missing',
            true,
        ),
    ]);

    expect($suggestions)->toHaveCount(1)
        ->and($suggestions[0]->key)->toBe('message');
});

it('keeps a suggestion that has the plural forms or the capital placeholder its language needs', function (string $locale, string $source, string $translation): void {
    $translator = new PrismTranslationAITranslator(new TranslationPrismProviderFake(json_encode([
        'translations' => ['message' => $translation],
    ], JSON_THROW_ON_ERROR)));

    $suggestions = $translator->translateSelected('en', $locale, [
        new TranslationEntryData('message', $source, null, 'missing', true),
    ]);

    expect(array_column($suggestions, 'value'))->toBe([$translation]);
})->with([
    'three plural forms in Polish' => ['pl', ':count file|:count files', ':count plik|:count pliki|:count plików'],
    'one form in Japanese' => ['ja', ':count file|:count files', ':count 件のファイル'],
    'a sentence that starts with the placeholder' => ['de', 'The :attribute is required.', ':Attribute ist erforderlich.'],
]);

it('asks for new suggestions each time somebody presses the button', function (): void {
    $provider = new TranslationPrismProviderFake('{"translations":{"title":"Bonjour"}}');
    $translator = new PrismTranslationAITranslator($provider);
    $entries = [new TranslationEntryData('title', 'Hello', null, 'missing', true)];

    $translator->translateSelected('en', 'fr', $entries);
    $translator->translateSelected('en', 'fr', $entries);

    expect(array_unique(array_filter(array_column($provider->requests, 'ask_id'), is_string(...))))->toHaveCount(2);
});
