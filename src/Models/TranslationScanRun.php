<?php

declare(strict_types=1);

namespace Capell\TranslationManager\Models;

use Capell\Core\Concerns\HasCapellTable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Override;

/**
 * @property int $id
 * @property string $type
 * @property string $source_key
 * @property string $source_locale
 * @property string $status
 * @property array<string, mixed>|list<array<string, mixed>>|null $result
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property string|null $error_message
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class TranslationScanRun extends Model
{
    use HasCapellTable;

    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    /** A scan takes minutes. One that has not moved for this long was lost, for instance when the queue was cleared. */
    public const int LostAfterMinutes = 60;

    /** A scan that has waited this long to start most likely has no queue worker. */
    private const int StartsWithinMinutes = 5;

    protected $table = 'capell_translation_scan_runs';

    /** @var list<string> */
    protected $guarded = ['id'];

    /** Nothing is likely to happen to this scan any more, so nobody should be kept waiting for it. */
    public function isStuck(): bool
    {
        return match ($this->status) {
            'queued' => $this->created_at?->lt(now()->subMinutes(self::StartsWithinMinutes)) ?? false,
            'running' => $this->updated_at?->lt(now()->subMinutes(self::LostAfterMinutes)) ?? false,
            default => false,
        };
    }

    /** @return array<string, string> */
    #[Override]
    protected function casts(): array
    {
        return [
            'result' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
