<?php

namespace App\Console\Commands;

use App\Services\DocumentStore;
use Illuminate\Console\Command;

class CleanupInactiveStudents extends Command
{
    protected $signature = 'exams:cleanup-inactive-students';

    protected $description = 'Mark students with expired exam heartbeats as incomplete.';

    public function handle(DocumentStore $documents): int
    {
        $processed = 0;
        $stopped = 0;
        foreach ($documents->children('exams') as $examId => $exam) {
            if (($exam['monitoringEnabled'] ?? false) !== true) {
                continue;
            }
            $end = isset($exam['endTime'])
                ? (is_numeric($exam['endTime']) ? (int) $exam['endTime'] : strtotime((string) $exam['endTime']))
                : false;
            $expired = $end !== false && $end > 0 && now()->timestamp >= $end + 300;
            foreach ($documents->children("examResults/{$examId}/students") as $uid => $student) {
                if (($student['isActive'] ?? false) !== true
                    || in_array($student['status'] ?? null, ['completed', 'incomplete'], true)) {
                    continue;
                }
                $heartbeat = $student['lastHeartbeatAt'] ?? null;
                $heartbeatTime = is_numeric($heartbeat)
                    ? (int) $heartbeat
                    : (is_string($heartbeat) ? strtotime($heartbeat) : false);
                $stale = $heartbeatTime === false || $heartbeatTime === 0
                    || now()->timestamp - $heartbeatTime > 180;
                if ($expired || $stale) {
                    $documents->set("examResults/{$examId}/students/{$uid}", [
                        'status' => 'incomplete',
                        'incompleteReason' => $expired ? 'exam_ended' : 'heartbeat_timeout',
                        'isActive' => false,
                        'currentIndex' => 'stopped',
                        'submittedAt' => now()->toIso8601String(),
                        'updatedAt' => now()->toIso8601String(),
                        'lastHeartbeatAt' => $student['lastHeartbeatAt'] ?? now()->toIso8601String(),
                    ], true);
                    $processed++;
                }
            }
            if ($expired) {
                $documents->set("exams/{$examId}", [
                    'status' => 'finished',
                    'monitoringEnabled' => false,
                    'monitoringStoppedAt' => now()->toIso8601String(),
                    'monitoringStoppedReason' => 'auto_expired',
                ], true);
                $stopped++;
            }
        }

        $this->info("Marked {$processed} students incomplete; auto-stopped {$stopped} exams.");

        return self::SUCCESS;
    }
}
