<?php

namespace App\Console\Commands;

use App\Services\DocumentStore;
use Illuminate\Console\Command;

class UpdateExamStatusesMonthly extends Command
{
    protected $signature = 'exams:update-statuses';

    protected $description = 'Update exam status fields from their scheduled end times.';

    public function handle(DocumentStore $documents): int
    {
        $updated = 0;
        foreach ($documents->children('exams') as $examId => $exam) {
            $current = strtolower((string) ($exam['status'] ?? ''));
            if (in_array($current, ['finished', 'finish', 'completed', 'complete'], true)) {
                $status = 'finished';
            } elseif (! isset($exam['startTime'], $exam['endTime'])) {
                $status = 'ongoing';
            } else {
                $end = is_numeric($exam['endTime']) ? (int) $exam['endTime'] : strtotime((string) $exam['endTime']);
                $status = $end !== false && $end > 0 && now()->timestamp >= $end ? 'finished' : 'ongoing';
            }

            if ($current !== $status) {
                $documents->set("exams/{$examId}", ['status' => $status], true);
                $updated++;
            }
        }

        $this->info("Updated {$updated} exam statuses.");

        return self::SUCCESS;
    }
}
