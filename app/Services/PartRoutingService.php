<?php

namespace App\Services;

use App\Mail\PoProcessNotificationMail;
use App\Models\NpcPart;
use App\Models\NpcPartProcess;
use App\Models\NpcProcess;
use App\Models\Product;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Spatie\Activitylog\Facades\Activity;

class PartRoutingService
{
    /**
     * Validate process, QE, and MGM target dates against delivery date and sequence order.
     * Returns null when valid, or an error message string when invalid.
     */
    public static function validateSchedule(
        string $deliveryDate,
        array $routing,
        ?string $qcTargetDate,
        ?string $mgmTargetDate
    ): ?string {
        $sorted = collect($routing)->sortBy('sequence_order')->values();
        $previousDate = null;
        $previousProcessName = null;

        foreach ($sorted as $route) {
            $processName = $route['process_name'] ?? 'Process';
            $currentDate = $route['target_completion_date'] ?? null;

            if (empty($currentDate)) {
                return "Target completion date for process '{$processName}' is required.";
            }
            if ($currentDate > $deliveryDate) {
                return "Target completion date for process '{$processName}' ({$currentDate}) cannot exceed delivery date ({$deliveryDate}).";
            }
            if ($previousDate && $currentDate < $previousDate) {
                return "Target date for process '{$processName}' ({$currentDate}) cannot be earlier than previous process '{$previousProcessName}' ({$previousDate}).";
            }

            $previousDate = $currentDate;
            $previousProcessName = $processName;
        }

        if (empty($qcTargetDate)) {
            return 'Target Quality Check (QE) date is required.';
        }
        if ($qcTargetDate > $deliveryDate) {
            return "Quality Check (QE) target date ({$qcTargetDate}) cannot exceed delivery date ({$deliveryDate}).";
        }
        if ($previousDate && $qcTargetDate < $previousDate) {
            return "Quality Check (QE) target date ({$qcTargetDate}) cannot be earlier than the last process '{$previousProcessName}' ({$previousDate}).";
        }

        if (empty($mgmTargetDate)) {
            return 'Target Management Check (MGM) date is required.';
        }
        if ($mgmTargetDate > $deliveryDate) {
            return "Management Check (MGM) target date ({$mgmTargetDate}) cannot exceed delivery date ({$deliveryDate}).";
        }

        $qcMinDate = $qcTargetDate ?: $previousDate;
        if ($qcMinDate && $mgmTargetDate < $qcMinDate) {
            $compareName = $qcTargetDate ? 'Quality Check (QE)' : "the last process '{$previousProcessName}'";
            return "Management Check (MGM) target date ({$mgmTargetDate}) cannot be earlier than {$compareName} ({$qcMinDate}).";
        }

        return null;
    }

    /**
     * Build routing payload from a Product's masterRoutings and a map of
     * [process_id => string|array<int, string>] (ordered by occurrence).
     */
    public static function buildRoutingFromProduct(Product $product, array $datesByProcessId): array
    {
        $product->loadMissing(['masterRoutings.process.departments', 'masterRoutings.department']);

        $routing = [];
        $missingProcesses = [];
        $missingDepartments = [];
        $occurrenceIndex = [];

        foreach ($product->masterRoutings as $mr) {
            if (!$mr->process) {
                continue;
            }

            $processId = $mr->process_id;
            $occIdx = $occurrenceIndex[$processId] ?? 0;
            $occurrenceIndex[$processId] = $occIdx + 1;

            $processName = $mr->process->process_name;
            $defaultDept = $mr->department ?? $mr->process->departments->first();
            $departmentId = $mr->department_id ?? optional($defaultDept)->id;

            if (!$departmentId) {
                $missingDepartments[] = $processName;
            }

            $entry = $datesByProcessId[$processId] ?? null;
            if (is_array($entry)) {
                $date = $entry[$occIdx] ?? null;
            } else {
                $date = ($occIdx === 0) ? $entry : null;
            }

            if (empty($date)) {
                $missingProcesses[] = $occIdx > 0 ? "{$processName} #" . ($occIdx + 1) : $processName;
            }

            $routing[] = [
                'process_id' => $processId,
                'process_name' => $processName,
                'department_id' => $departmentId,
                'target_completion_date' => $date,
                'sequence_order' => $mr->sequence_order,
            ];
        }

        return [
            'routing' => $routing,
            'missing_processes' => $missingProcesses,
            'missing_departments' => $missingDepartments,
        ];
    }

    /**
     * Persist NpcPartProcess rows, update QC/MGM target dates, transition PO_REGISTERED -> WAITING_DEPT_CONFIRM,
     * and queue notification email to the first process's department.
     */
    public static function applyScheduleToPart(
        NpcPart $part,
        array $routing,
        string $qcTargetDate,
        string $mgmTargetDate,
        bool $sendNotification = true
    ): void {
        if (empty($routing)) {
            return;
        }

        $part->processes()->delete();

        $sorted = collect($routing)->sortBy('sequence_order')->values();
        foreach ($sorted as $index => $routeData) {
            $processId = $routeData['process_id'] ?? null;
            if (!$processId && !empty($routeData['process_name'])) {
                $process = NpcProcess::where('process_name', $routeData['process_name'])->first();
                $processId = $process ? $process->id : null;
            }

            Activity::withoutLogs(function () use ($part, $processId, $routeData, $index) {
                NpcPartProcess::create([
                    'npc_part_id' => $part->id,
                    'process_id' => $processId,
                    'department_id' => $routeData['department_id'],
                    'target_completion_date' => $routeData['target_completion_date'],
                    'sequence_order' => $routeData['sequence_order'] ?? ($index + 1),
                    'status' => 'WAITING',
                ]);
            });
        }

        $wasRegistered = $part->status === 'PO_REGISTERED';

        $updateData = [
            'qc_target_date' => $qcTargetDate,
            'mgm_target_date' => $mgmTargetDate,
        ];
        if ($wasRegistered) {
            $updateData['status'] = 'WAITING_DEPT_CONFIRM';
        }

        $part->update($updateData);

        if ($wasRegistered && $sendNotification) {
            $firstProcess = $part->processes()->first();
            if ($firstProcess) {
                try {
                    $recipients = NotificationRecipientService::getRecipientsForNextProcess($firstProcess);
                    if (!empty($recipients)) {
                        Mail::to($recipients)->queue(new PoProcessNotificationMail($firstProcess, $firstProcess));
                    }
                } catch (\Throwable $e) {
                    Log::error('Failed sending initial PO process email notification: ' . $e->getMessage());
                }
            }
        }
    }
}
