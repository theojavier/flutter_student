<?php

namespace App\Console\Commands;

use App\Services\DocumentStore;
use Illuminate\Console\Command;

class UpdateExamCheatStats extends Command
{
    protected $signature = 'exams:update-cheat-stats {examId?}';

    protected $description = 'Recalculate cheating statistics for one or all exams.';

    public function handle(DocumentStore $documents): int
    {
        $examIds = $this->argument('examId')
            ? [(string) $this->argument('examId')]
            : $documents->children('exams')->keys()->all();
        foreach ($examIds as $examId) {
            $students = $documents->children("examResults/{$examId}/students");
            $cheated = $students->filter(fn (array $student): bool => (int) ($student['cheatingCount'] ?? 0) > 0)->count();
            $exam = $documents->get("exams/{$examId}") ?? [];
            $documents->set("examCheatStats/{$examId}", [
                'subject' => $exam['subject'] ?? 'Unknown',
                'totalStudents' => $students->count(),
                'cheatedStudents' => $cheated,
                'cheatRate' => $students->isEmpty() ? 0 : $cheated / $students->count(),
                'lastUpdated' => now()->toIso8601String(),
            ], true);
        }

        $this->info('Updated cheating statistics for '.count($examIds).' exam(s).');

        return self::SUCCESS;
    }
}
