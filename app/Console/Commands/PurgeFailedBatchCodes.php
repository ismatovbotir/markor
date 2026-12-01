<?php

namespace App\Console\Commands;

use App\Domain\Marking\Models\ImportBatch;
use App\Domain\Marking\Models\MarkingCode;
use App\Domain\Reporting\AuditLog;
use Illuminate\Console\Command;

/**
 * One-off cleanup: before ee28199 a failed import soft-deleted its codes, which kept the unique `code` and made
 * a re-upload skip them as duplicates. This removes those leftover rows for good. Counts only — never code values (§15).
 */
class PurgeFailedBatchCodes extends Command
{
    protected $signature = 'batches:purge-failed-codes {--force : Really delete (without it, only shows what would go)}';
    protected $description = 'Hard-delete soft-deleted codes left by failed import batches so they can be uploaded again';

    public function handle(): int
    {
        $rows = MarkingCode::withoutGlobalScope('owner')->onlyTrashed()
            ->whereIn('import_batch_id', ImportBatch::withoutGlobalScope('owner')->where('status', 'failed')->select('id'))
            ->selectRaw('import_batch_id, count(*) as n')->groupBy('import_batch_id')->pluck('n', 'import_batch_id');

        if ($rows->isEmpty()) {
            $this->info('No leftover codes of failed batches.');
            return self::SUCCESS;
        }

        $batches = ImportBatch::withoutGlobalScope('owner')->whereIn('id', $rows->keys())->get(['id', 'company_id', 'original_filename', 'created_at'])->keyBy('id');
        $this->table(['batch', 'company', 'file', 'loaded', 'codes'], $rows->map(fn ($n, $id) => [
            $id, $batches[$id]->company_id ?? '—', $batches[$id]->original_filename ?? '—', $batches[$id]?->created_at?->format('d.m.Y H:i'), $n,
        ])->values()->all());
        $this->line('Total: ' . $rows->sum() . ' codes in ' . $rows->count() . ' failed batches.');

        if (!$this->option('force')) {
            $this->warn('Dry run. Run again with --force to delete them.');
            return self::SUCCESS;
        }

        foreach ($rows as $batchId => $n) {
            $deleted = MarkingCode::withoutGlobalScope('owner')->onlyTrashed()->where('import_batch_id', $batchId)->forceDelete();
            AuditLog::record('batch.failed_codes_purged', 'import_batch', (int) $batchId, ['codes' => $deleted]);
        }
        $this->info('Deleted ' . $rows->sum() . ' leftover codes.');

        return self::SUCCESS;
    }
}
