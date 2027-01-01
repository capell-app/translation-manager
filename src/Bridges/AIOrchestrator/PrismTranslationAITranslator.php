<?php

declare(strict_types=1);

namespace Capell\TranslationManager\Bridges\AIOrchestrator;

use Capell\AIOrchestrator\Actions\Ai\RecordAiGenerationAction;
use Capell\AIOrchestrator\Exceptions\AiServiceRefusedException;
use Capell\AIOrchestrator\Support\Ai\AiResponse;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Capell\Core\Facades\CapellCore;
use Capell\TranslationManager\Contracts\TranslationAITranslator;
use Capell\TranslationManager\Data\AITranslationSuggestionData;
use Capell\TranslationManager\Data\TranslationEntryData;
use Capell\TranslationManager\Exceptions\AITranslationRefusedException;
use Capell\TranslationManager\Support\PluralForms;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use JsonException;
use Override;
use UnexpectedValueException;

final readonly class PrismTranslationAITranslator implements TranslationAITranslator
{
    public function __construct(private PrismProvider $provider) {}

    #[Override]
    public function available(): bool
    {
        return $this->provider->isAvailable() && $this->provider->canCallInThisContext()
            && $this->provider->hasCredentials();
    }

    #[Override]
    public function translateSelected(string $sourceLocale, string $targetLocale, array $entries): array
    {
        if ($entries === []) {
            return [];
        }

        $model = $this->provider->model(config('capell-translation-manager.ai.model'));
        $maxTokens = max(1, $this->configuredInteger('max_tokens', 2000));
        $messages = $this->messages($sourceLocale, $targetLocale, $entries);
        $encodedMessages = json_encode($messages, JSON_THROW_ON_ERROR);

        $response = $this->ask([
            'user_id' => Auth::id(),
            'ask_id' => (string) Str::uuid(),
            'model' => $model,
            'messages' => $messages,
            'max_tokens' => $maxTokens,
            'temperature' => $this->configuredFloat('temperature', 0.1),
            'idempotency_key' => hash('sha256', implode('|', [
                'translation-manager',
                $sourceLocale,
                $targetLocale,
                $encodedMessages,
            ])),
        ]);
        $this->recordUsage($response);
        $translations = $this->translationsFromResponse($response->content);

        return array_values(array_filter(array_map(
            function (TranslationEntryData $entry) use ($targetLocale, $translations): ?AITranslationSuggestionData {
                $translation = $translations[$entry->key] ?? null;

                if (! is_string($translation)
                    || trim($translation) === ''
                    || ! is_string($entry->sourceValue)
                    || ! $this->preservesStructure($entry->sourceValue, $translation, $targetLocale)) {
                    return null;
                }

                return new AITranslationSuggestionData(
                    key: $entry->key,
                    value: $translation,
                );
            },
            $entries,
        )));
    }

    /** @param array<string, mixed> $request */
    private function ask(array $request): AiResponse
    {
        // AI Orchestrator is optional to this package, though always present when this class is bound.
        if (! CapellCore::isPackageAvailable('capell-app/ai-orchestrator')) {
            throw new AITranslationRefusedException;
        }

        try {
            return $this->provider->chat($request);
        } catch (AiServiceRefusedException $aiServiceRefusedException) {
            throw new AITranslationRefusedException($aiServiceRefusedException->getMessage(), $aiServiceRefusedException->getCode(), previous: $aiServiceRefusedException);
        }
    }

    /**
     * Adds the tokens to the AI generation history, which the AI spend limits total up. A cached
     * reply used none. No source or translated text is stored.
     */
    private function recordUsage(AiResponse $response): void
    {
        if (($response->metadata['cache_hit'] ?? false) === true) {
            return;
        }

        // AI Orchestrator is optional to this package, though always present when this class is bound.
        if (CapellCore::isPackageAvailable('capell-app/ai-orchestrator')) {
            // The provider has already answered, so a failed write is reported rather than thrown.
            rescue(fn () => RecordAiGenerationAction::run([
                'action' => 'translation_manager_translation',
                'model' => $response->model,
                'prompt_tokens' => $response->metadata['prompt_tokens'] ?? 0,
                'completion_tokens' => $response->metadata['completion_tokens'] ?? 0,
                'total_tokens' => $response->tokensUsed,
                'duration' => $response->duration,
            ]));
        }
    }

    private function preservesStructure(string $source, string $translation, string $targetLocale): bool
    {
        $sourcePlural = $this->pluralStructure($source);
        $translatedPlural = $this->pluralStructure($translation);
        $formsOfTheLanguage = $sourcePlural['branches'] > 1
            && $sourcePlural['selectors'] === []
            && $translatedPlural['selectors'] === []
            && $translatedPlural['branches'] === PluralForms::count($targetLocale);

        return $this->laravelPlaceholders($source, $formsOfTheLanguage) === $this->laravelPlaceholders($translation, $formsOfTheLanguage)
            && $this->tokens($source, '/\{[A-Za-z_][A-Za-z0-9_]*\}/') === $this->tokens($translation, '/\{[A-Za-z_][A-Za-z0-9_]*\}/')
            && $this->tokens($source, '/%(?:\d+\$)?[-+0-9.\']*[bcdeEfFgGosuxX]/') === $this->tokens($translation, '/%(?:\d+\$)?[-+0-9.\']*[bcdeEfFgGosuxX]/')
            && $this->tokens($source, '/<\/?[A-Za-z][^>]*>/', false) === $this->tokens($translation, '/<\/?[A-Za-z][^>]*>/', false)
            && ($formsOfTheLanguage || $sourcePlural === $translatedPlural);
    }

    /**
     * Laravel fills in :name, :Name and :NAME alike. A language with more or fewer plural forms repeats a
     * placeholder more or less often, so for those only the names count.
     *
     * @return list<string>
     */
    private function laravelPlaceholders(string $value, bool $namesOnly): array
    {
        $placeholders = array_map(strtolower(...), $this->tokens($value, '/(?<!:):[A-Za-z_][A-Za-z0-9_]*/'));
        sort($placeholders, SORT_STRING);

        return $namesOnly ? array_values(array_unique($placeholders)) : $placeholders;
    }

    /** @return list<string> */
    private function tokens(string $value, string $pattern, bool $sort = true): array
    {
        preg_match_all($pattern, $value, $matches);
        $tokens = $matches[0] ?? [];
        if ($sort) {
            sort($tokens, SORT_STRING);
        }

        return $tokens;
    }

    /** @return array{branches: int, selectors: list<string>} */
    private function pluralStructure(string $value): array
    {
        $branches = explode('|', $value);
        $selectors = [];

        foreach ($branches as $branch) {
            if (preg_match('/^\s*(\{[^}]+\}|\[[^\]]+\])/', $branch, $matches) === 1) {
                $selectors[] = $matches[1];
            }
        }

        return ['branches' => count($branches), 'selectors' => $selectors];
    }

    /**
     * @param  array<int, TranslationEntryData>  $entries
     * @return list<array{role: string, content: string}>
     */
    private function messages(string $sourceLocale, string $targetLocale, array $entries): array
    {
        $sourceEntries = array_map(
            static fn (TranslationEntryData $entry): array => [
                'key' => $entry->key,
                'source' => $entry->sourceValue,
            ],
            $entries,
        );

        return [
            [
                'role' => 'system',
                'content' => implode("\n", [
                    'You translate Laravel localisation strings for a human review workflow.',
                    'Return JSON only in the shape {"translations":{"exact.key":"translation"}}.',
                    'Preserve every input key exactly and do not add keys.',
                    'Preserve placeholders such as :name, {count}, %s, HTML tags, and Laravel plural forms.',
                    'Translate meaning and tone without adding explanations.',
                ]),
            ],
            [
                'role' => 'user',
                'content' => json_encode([
                    'source_locale' => $sourceLocale,
                    'target_locale' => $targetLocale,
                    'entries' => $sourceEntries,
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ],
        ];
    }

    /** @return array<string, string> */
    private function translationsFromResponse(string $content): array
    {
        $content = trim($content);

        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $content, $matches) === 1) {
            $content = trim($matches[1]);
        }

        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new UnexpectedValueException('AI translation response must be valid JSON.', $jsonException->getCode(), previous: $jsonException);
        }

        $translations = is_array($decoded) ? ($decoded['translations'] ?? null) : null;

        if (! is_array($translations) || array_is_list($translations)) {
            throw new UnexpectedValueException('AI translation response must contain a translations object.');
        }

        return array_filter(
            $translations,
            static fn (mixed $translation, mixed $key): bool => is_string($key) && is_string($translation),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    private function configuredInteger(string $key, int $fallback): int
    {
        $value = config("capell-translation-manager.ai.{$key}", $fallback);

        return is_numeric($value) ? (int) $value : $fallback;
    }

    private function configuredFloat(string $key, float $fallback): float
    {
        $value = config("capell-translation-manager.ai.{$key}", $fallback);

        return is_numeric($value) ? (float) $value : $fallback;
    }
}
