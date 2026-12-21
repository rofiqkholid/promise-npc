<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\NpcPart;
use App\Models\NpcEvent;
use App\Models\VehicleModel;
use Carbon\Carbon;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $filterYear = $request->input('chart_year', date('Y'));
        $filterMonth = $request->input('chart_month');
        $filterCustomer = $request->input('chart_customer');
        $filterPo = $request->input('chart_po');
        $filterModel = $request->input('chart_model');

        $applyEventFilters = function($q) use ($filterYear, $filterMonth, $filterCustomer, $filterPo, $filterModel) {
            if ($filterYear) {
                $q->whereYear('created_at', $filterYear);
            }
            if ($filterMonth) {
                $q->whereMonth('created_at', $filterMonth);
            }
            if ($filterCustomer) {
                $q->whereHas('parts.product', function($q2) use ($filterCustomer) {
                    $q2->where('customer_id', $filterCustomer);
                });
            }
            if ($filterPo) {
                $q->where('po_no', 'like', "%{$filterPo}%");
            }
            if ($filterModel) {
                $q->where('model_id', $filterModel);
            }
        };

        $noFilters = function($q) {};

        // 1. Top Level Metrics (KPI Cards) — count only; detail lists are lazy-loaded on click
        $totalPO = NpcEvent::count();

        $poOnHandQuery = NpcEvent::where(function ($q) {
            $q->whereDoesntHave('parts')
              ->orWhereHas('parts', function ($q2) {
                  $q2->whereNotIn('status', ['CLOSED', 'OUTSTANDING']);
              });
        });
        $poOnHand = (clone $poOnHandQuery)->count();

        $poComplete = NpcEvent::whereHas('parts')->whereDoesntHave('parts', function ($q) {
            $q->whereNotIn('status', ['CLOSED', 'OUTSTANDING']);
        })->count();

        $stock = NpcPart::where('status', 'FINISHED')
            ->whereHas('event')
            ->distinct('npc_event_id')
            ->count('npc_event_id');

        $activeModelsCount = VehicleModel::whereIn(
            'id',
            (clone $poOnHandQuery)->whereNotNull('model_id')->select('model_id')
        )->distinct()->count('name');

        $metrics = [
            'total_po' => $totalPO,
            'po_on_hand' => $poOnHand,
            'po_complete' => $poComplete,
            'stock' => $stock,
            'active_models' => $activeModelsCount,
        ];

        // 2. Nearest Events (Draft POs)
        $nearestEvents = NpcEvent::with(['vehicleModel.customer', 'customerCategory', 'deliveryGroup'])
            ->where($noFilters)
            ->whereHas('parts', function($q) {
                $q->whereNotNull('delivery_date');
            })
            ->whereDoesntHave('parts', function($q) {
                $q->where('status', '!=', 'PO_REGISTERED');
            })
            ->withMin('parts as nearest_delivery_date', 'delivery_date')
            ->orderBy('nearest_delivery_date', 'asc')
            ->get();

        // --- DASHBOARD V2 CHARTS DATA ---
        
        // Chart 1: Plan vs Actual
        $isFiltered = !empty($filterCustomer) || !empty($filterPo) || !empty($filterModel) || $filterYear != date('Y') || !empty($filterMonth);
        $applyPartFilters = function($q) use ($filterCustomer) {
            if ($filterCustomer) {
                $q->whereHas('product', function($q2) use ($filterCustomer) {
                    $q2->where('customer_id', $filterCustomer);
                });
            }
        };

        $poChunks = $this->buildCustomerChartChunks($applyEventFilters, $isFiltered, $applyPartFilters);

        // Chart 1b: PO Progress
        $progressYear = $request->input('progress_year', date('Y'));
        $progressMonth = $request->input('progress_month');
        $progressCustomer = $request->input('progress_customer');
        $progressPo = $request->input('progress_po');
        $progressModel = $request->input('progress_model');

        $applyProgressFilters = function($q) use ($progressYear, $progressMonth, $progressCustomer, $progressPo, $progressModel) {
            if ($progressYear) {
                $q->whereYear('created_at', $progressYear);
            }
            if ($progressMonth) {
                $q->whereMonth('created_at', $progressMonth);
            }
            if ($progressCustomer) {
                $q->whereHas('parts.product', function($q2) use ($progressCustomer) {
                    $q2->where('customer_id', $progressCustomer);
                });
            }
            if ($progressPo) {
                $q->where('po_no', 'like', "%{$progressPo}%");
            }
            if ($progressModel) {
                $q->where('model_id', $progressModel);
            }
        };

        $applyProgressPartFilters = function($q) use ($progressCustomer) {
            if ($progressCustomer) {
                $q->whereHas('product', function($q2) use ($progressCustomer) {
                    $q2->where('customer_id', $progressCustomer);
                });
            }
        };

        $progressChunks = $this->buildChartChunks($applyProgressFilters, $applyProgressPartFilters);

        // We still need to provide $trendChart in a format that works, or pass chunks directly to view.
        // Let's pass $poChunks directly.

        // Chart 2: Department Workload (Waiting Processes)
        $waitingProcesses = \App\Models\NpcPartProcess::with('department')
            ->whereHas('part.event', $noFilters)
            ->where('status', 'WAITING')
            ->get();
            
        $deptCounts = [];
        foreach ($waitingProcesses as $proc) {
            $deptName = $proc->department ? $proc->department->name : 'Unknown';
            if (!isset($deptCounts[$deptName])) {
                $deptCounts[$deptName] = 0;
            }
            $deptCounts[$deptName]++;
        }
        
        arsort($deptCounts); // Sort high to low
        
        $departmentChart = [
            'labels' => array_keys($deptCounts),
            'data' => array_values($deptCounts)
        ];

        // Chart 3: Customer Proportion (Active Parts)
        $activeParts = NpcPart::with('event.customerCategory')
            ->whereHas('event', $noFilters)
            ->whereNotIn('status', ['CLOSED', 'OUTSTANDING'])
            ->get();
            
        $custCounts = [];
        foreach ($activeParts as $pt) {
            $custName = $pt->event->customerCategory->name ?? 'No Category';
            if (!isset($custCounts[$custName])) {
                $custCounts[$custName] = 0;
            }
            $custCounts[$custName]++;
        }

        arsort($custCounts); // Sort high to low
        
        $customerChart = [
            'labels' => array_keys($custCounts),
            'data' => array_values($custCounts)
        ];

        $npcDepts = \App\Models\NpcDepartment::orderBy('name')->get();
        $idQE = $npcDepts->where('name', 'QE')->first()->id ?? -1;
        $idNPC = $npcDepts->where('name', 'NPC')->first()->id ?? -1;
        
        $actionDept = $request->input('action_dept');
        $applyDeptFilter = function($q) use ($actionDept, $idQE, $idNPC) {
            if (!$actionDept) return;
            
            if ($actionDept === 'MGM') {
                $q->where(function($sub) {
                    $sub->where('status', 'WAITING_MGM_CHECK')
                        ->orWhere(function($app) {
                            $app->where('status', 'WAITING_APPROVAL')
                                ->whereHas('checksheet', function($cs) {
                                    $cs->where('approval_status', 'like', '%MGM%');
                                });
                        });
                });
            } elseif (is_numeric($actionDept)) {
                $q->where(function($sub) use ($actionDept, $idQE, $idNPC) {
                    $sub->where('status', 'WAITING_DEPT_CONFIRM');
                    
                    if ($actionDept == $idQE) {
                        $sub->orWhere('status', 'WAITING_QE_CHECK')
                            ->orWhere(function($app) {
                                $app->where('status', 'WAITING_APPROVAL')
                                    ->whereHas('checksheet', function($cs) {
                                        $cs->where('approval_status', 'like', '%QE%');
                                    });
                            });
                    }
                    if ($actionDept == $idNPC) {
                        $sub->orWhere('status', 'PO_REGISTERED');
                    }
                });
            }
        };

        // b. Delayed Parts (Past delivery date or past process target date, excluding finished/closed)
        $delayedParts = NpcPart::with(['product', 'event.customerCategory', 'processes.department', 'processes.process'])
            ->whereHas('event', $noFilters)
            ->whereNotIn('status', ['FINISHED', 'CLOSED'])
            ->where($applyDeptFilter)
            ->where(function($q) {
                $q->where(function($q1) {
                    $q1->whereNotNull('delivery_date')
                       ->where('delivery_date', '<', \Carbon\Carbon::today());
                })->orWhereHas('processes', function($q2) {
                    $q2->where('status', 'WAITING')
                       ->whereNotNull('target_completion_date')
                       ->where('target_completion_date', '<', \Carbon\Carbon::today());
                });
            })
            ->orderBy('delivery_date', 'asc')
            ->get();

        // c. Rolled Back Parts (Action Required)
        $rolledBackParts = NpcPart::with(['product', 'event.customerCategory', 'processes.department', 'processes.process'])
            ->whereHas('event', $noFilters)
            ->whereNotNull('rollback_reason')
            ->where($applyDeptFilter)
            ->orderBy('updated_at', 'desc')
            ->get();

        if (is_numeric($actionDept)) {
            $filterActiveProcess = function($part) use ($actionDept, $idQE, $idNPC) {
                if ($part->status === 'WAITING_DEPT_CONFIRM') {
                    $activeProcess = $part->processes->where('status', 'WAITING')->sortBy('sequence_order')->first();
                    return $activeProcess && $activeProcess->department_id == $actionDept;
                }
                
                if ($actionDept == $idQE) {
                    if ($part->status === 'WAITING_QE_CHECK') return true;
                    if ($part->status === 'WAITING_APPROVAL' && $part->checksheet && str_contains($part->checksheet->approval_status, 'QE')) return true;
                }
                
                if ($actionDept == $idNPC) {
                    if ($part->status === 'PO_REGISTERED') return true;
                }
                
                return false;
            };
            $delayedParts = $delayedParts->filter($filterActiveProcess)->values();
            $rolledBackParts = $rolledBackParts->filter($filterActiveProcess)->values();
        }

        $delayedParts = $delayedParts->take(5);
        $rolledBackParts = $rolledBackParts->take(10);

        // 4. Remain Deliveries (Grouped by PO)
        $remainDeliveries = NpcEvent::with(['customerCategory', 'vehicleModel', 'parts.product.vehicleModel', 'deliveryGroup'])
            ->where($noFilters)
            ->whereHas('parts', function($q) {
                $q->where('status', 'FINISHED');
            })
            ->withCount(['parts as total_items', 'parts as remaining_items' => function($q) {
                $q->whereNotIn('status', ['CLOSED', 'OUTSTANDING']);
            }])
            ->addSelect(['nearest_delivery_date' => NpcPart::select('delivery_date')
                ->whereColumn('npc_event_id', 'npc_events.id')
                ->whereNotIn('status', ['CLOSED', 'OUTSTANDING'])
                ->whereNotNull('delivery_date')
                ->orderBy('delivery_date', 'asc')
                ->limit(1)
            ])
            ->orderBy('nearest_delivery_date', 'asc')
            ->get();

        // Filter options for view
        $customers = \App\Models\Customer::orderBy('code')->get();
        $vehicleModels = \App\Models\VehicleModel::whereIn('id', function($q) { $q->selectRaw('MIN(id)')->from('models')->groupBy('name', 'customer_id'); })->orderBy('name')->get();
        $availableYears = NpcEvent::selectRaw('YEAR(created_at) as year')->distinct()->orderBy('year', 'desc')->pluck('year');
        if ($availableYears->isEmpty()) {
            $availableYears = collect([date('Y')]);
        }

        return view('dashboard', compact(
            'metrics', 'nearestEvents', 'delayedParts', 'rolledBackParts', 'remainDeliveries',
            'poChunks', 'progressChunks', 'departmentChart', 'customerChart',
            'filterYear', 'filterMonth', 'filterCustomer', 'filterPo', 'filterModel', 
            'progressYear', 'progressMonth', 'progressCustomer', 'progressPo', 'progressModel',
            'customers', 'vehicleModels', 'availableYears', 'npcDepts', 'actionDept'
        ));
    }

    private function buildChartChunks($applyFilterCallback, $partFilterCallback = null)
    {
        $queryEvents = NpcEvent::with(['customerCategory', 'deliveryGroup', 'vehicleModel', 'parts' => function($q) use ($partFilterCallback) {
            $q->select('id', 'npc_event_id', 'status', 'product_id')->with(['product.customer', 'product.vehicleModel', 'processes', 'processes.department']);
            if ($partFilterCallback) {
                $partFilterCallback($q);
            }
        }]);

        $applyFilterCallback($queryEvents);

        $queryEvents->addSelect([
            'nearest_delivery_date' => NpcPart::select('delivery_date')
                ->whereColumn('npc_event_id', 'npc_events.id')
                ->whereNotNull('delivery_date')
                ->orderBy('delivery_date', 'asc')
                ->limit(1),
            'has_active_parts' => NpcPart::selectRaw('CASE WHEN count(*) > 0 THEN 1 ELSE 0 END')
                ->whereColumn('npc_event_id', 'npc_events.id')
                ->whereNotIn('status', ['FINISHED', 'CLOSED', 'OUTSTANDING'])
        ]);

        $recentEvents = $queryEvents->orderByDesc('has_active_parts')
            ->orderBy('nearest_delivery_date', 'asc')
            ->whereHas('parts')
            ->get();

        $chunks = [];
        $currentChunk = [];
        
        // Group the events first by PO No and Delivery Group
        $groupedEvents = [];
        foreach ($recentEvents as $ev) {
            $poLabel = $ev->po_no ? $ev->po_no : 'EV-'.$ev->id;
            $grName = $ev->deliveryGroup ? $ev->deliveryGroup->name : 'Unknown Batch';
            $groupKey = $poLabel . '_' . $grName;
            
            if (!isset($groupedEvents[$groupKey])) {
                $groupedEvents[$groupKey] = [
                    'id' => $ev->id,
                    'po_no' => $poLabel,
                    'gr_name' => $grName,
                    'custName' => $ev->customerCategory ? $ev->customerCategory->name : 'Unknown',
                    'modelStr' => $ev->vehicleModel ? $ev->vehicleModel->name : '-',
                    'parts' => [],
                    'batches' => []
                ];
            }
            
            if (!isset($groupedEvents[$groupKey]['batches'][$grName])) {
                $groupedEvents[$groupKey]['batches'][$grName] = [
                    'plan' => 0,
                    'actual' => 0
                ];
            }
            
            $groupedEvents[$groupKey]['batches'][$grName]['plan'] += $ev->parts->count();
            
            foreach ($ev->parts as $part) {
                $groupedEvents[$groupKey]['parts'][] = $part;
                if (in_array($part->status, ['FINISHED', 'CLOSED', 'OUTSTANDING'])) {
                    $groupedEvents[$groupKey]['batches'][$grName]['actual']++;
                }
            }
        }
        
        foreach ($groupedEvents as $group) {
            $poLabel = $group['po_no'];
            $custName = $group['custName'];
            
            // Delivery Group is omitted since multiple batches are aggregated
            $firstLineLabel = $custName . ' (' . $poLabel . ')';

            // Get unique customers and models from parts
            $customers = [];
            foreach($group['parts'] as $part) {
                if ($part->product && $part->product->customer) {
                    $customers[] = $part->product->customer->code;
                }
            }
            $customers = array_unique($customers);
            $customerStr = count($customers) > 0 ? implode(', ', $customers) : '-';
            
            $modelStr = $group['modelStr'];

            // Multi-line label for Chart.js Tooltip
            $chartTooltip = [
                $firstLineLabel,
                $customerStr . ' | ' . $modelStr
            ];
            
            if (count($group['batches']) > 1) {
                $chartTooltip[] = '----------------';
                foreach ($group['batches'] as $grName => $counts) {
                    $chartTooltip[] = $grName . ' - Plan: ' . $counts['plan'] . ', Act: ' . $counts['actual'];
                }
            } elseif (count($group['batches']) == 1) {
                $singleBatch = array_key_first($group['batches']);
                $chartTooltip[1] .= ' | ' . $singleBatch;
            }
            
            // X-Axis label (Array for multiline, let Chart.js handle it)
            $fullLabel = trim($poLabel . ' ' . $group['gr_name']);
            $chartLabel = $this->wrapChartLabel($fullLabel, 14, 3);
            
            $totalItems = count($group['parts']);
            $finishedItems = 0;
            $unfinishedItems = 0;
            $deptCounts = [];
            
            foreach($group['parts'] as $part) {
                if (in_array($part->status, ['FINISHED', 'CLOSED', 'OUTSTANDING'])) {
                    $finishedItems++; // Keep this for overall logic if needed
                }
                
                $unfinishedItems++; // Just increment for all or let it be
                
                $currentDept = 'NPC'; // default
                
                if ($part->status === 'PO_REGISTERED') {
                    $currentDept = 'NPC';
                } elseif ($part->status === 'WAITING_DEPT_CONFIRM' || $part->status === 'WAITING_ME_CHECK') {
                    $currentDept = 'Production';
                } elseif ($part->status === 'WAITING_QE_CHECK' || $part->status === 'WAITING_APPROVAL') {
                    $currentDept = 'Quality';
                } elseif ($part->status === 'WAITING_MGM_CHECK') {
                    $currentDept = 'MGM';
                } elseif ($part->status === 'FINISHED') {
                    $currentDept = 'Finished';
                } elseif ($part->status === 'CLOSED' || $part->status === 'OUTSTANDING') {
                    $currentDept = 'Delivered';
                }
                
                if(!isset($deptCounts[$currentDept])) $deptCounts[$currentDept] = 0;
                $deptCounts[$currentDept]++;
            }
            
            $inProgressItems = $totalItems - $finishedItems;
            $rate = $totalItems > 0 ? round(($finishedItems / $totalItems) * 100) : 0;
            
            $poData = [
                'id' => $group['id'],
                'po_no' => $poLabel,
                'chartLabel' => $chartLabel,
                'chartTooltip' => $chartTooltip,
                'totalItems' => $totalItems,
                'finishedItems' => $finishedItems,
                'inProgressItems' => $inProgressItems,
                'unfinishedItems' => $unfinishedItems,
                'rate' => $rate,
                'deptCounts' => $deptCounts
            ];
            
            $currentChunk[] = $poData;
            
            if (count($currentChunk) == 5) {
                $chunks[] = $currentChunk;
                $currentChunk = [];
            }
        }
        
        if (count($currentChunk) > 0) {
            $chunks[] = $currentChunk;
        }
        
        return $chunks;
    }

    private function buildCustomerChartChunks($applyFilterCallback, $isFiltered = false, $partFilterCallback = null)
    {
        $queryEvents = NpcEvent::with(['customerCategory', 'deliveryGroup', 'vehicleModel', 'parts' => function($q) use ($partFilterCallback) {
            $q->select('id', 'npc_event_id', 'status', 'product_id')->with(['product.customer', 'product.vehicleModel', 'processes', 'processes.department']);
            if ($partFilterCallback) {
                $partFilterCallback($q);
            }
        }]);

        $applyFilterCallback($queryEvents);

        $queryEvents->addSelect(['nearest_delivery_date' => NpcPart::select('delivery_date')
            ->whereColumn('npc_event_id', 'npc_events.id')
            ->whereNotNull('delivery_date')
            ->orderBy('delivery_date', 'asc')
            ->limit(1)
        ]);

        $recentEvents = $queryEvents->orderBy('nearest_delivery_date', 'asc')
        ->whereHas('parts') // Include all POs (active and closed)
        ->get();

        $chunks = [];
        $currentChunk = [];
        
        // Group the events
        $groupedData = [];
        foreach ($recentEvents as $ev) {
            foreach ($ev->parts as $part) {
                if ($part->product && $part->product->customer) {
                    $custCode = $part->product->customer->code;
                    $custName = $part->product->customer->name;
                    $poNo = $ev->po_no ?? 'EV-'.$ev->id;
                    $catName = $ev->customerCategory ? $ev->customerCategory->name : 'Unknown';
                    $internalCatId = $ev->customerCategory ? $ev->customerCategory->internal_category_id : 999;
                    
                    if ($isFiltered) {
                        $groupKey = $custCode . '-' . $poNo . '-' . $catName; // Group by PO AND Category
                        $chartLabel = $catName; // The label on X-axis is Event (Category)
                        $tooltipTitle = $catName . ' (' . $custCode . ') - ' . $poNo;
                        $sortOrder = $internalCatId; // Sort by internal category ID
                        $stackKey = $poNo; // The sub-item inside the bar/tooltip is PO No
                    } else {
                        $groupKey = $custCode; // Group by customer
                        $chartLabel = $custCode; // The label on X-axis is Customer Code
                        $tooltipTitle = $custCode;
                        $sortOrder = 0; // Don't sort customers by category
                        $stackKey = $catName; // The sub-item inside the bar/tooltip is Category
                    }
                    
                    if (!isset($groupedData[$groupKey])) {
                        $groupedData[$groupKey] = [
                            'key' => $groupKey,
                            'chartLabel' => $chartLabel,
                            'tooltipTitle' => $tooltipTitle,
                            'sortOrder' => $sortOrder,
                            'totalItems' => 0,
                            'categories' => [],
                            'deliveryGroups' => []
                        ];
                    }
                    
                    if ($ev->deliveryGroup && !in_array($ev->deliveryGroup->name, $groupedData[$groupKey]['deliveryGroups'])) {
                        $groupedData[$groupKey]['deliveryGroups'][] = $ev->deliveryGroup->name;
                    }
                    
                    if (!isset($groupedData[$groupKey]['categories'][$stackKey])) {
                        $groupedData[$groupKey]['categories'][$stackKey] = [
                            'planItems' => 0,
                            'actualItems' => 0,
                            'groups' => []
                        ];
                    }
                    
                    $groupName = $ev->deliveryGroup ? $ev->deliveryGroup->name : 'No Group';
                    if (!isset($groupedData[$groupKey]['categories'][$stackKey]['groups'][$groupName])) {
                        $groupedData[$groupKey]['categories'][$stackKey]['groups'][$groupName] = [
                            'planItems' => 0,
                            'actualItems' => 0
                        ];
                    }
                    
                    $groupedData[$groupKey]['totalItems']++;
                    $groupedData[$groupKey]['categories'][$stackKey]['planItems']++;
                    $groupedData[$groupKey]['categories'][$stackKey]['groups'][$groupName]['planItems']++;
                    
                    if (in_array($part->status, ['FINISHED', 'CLOSED', 'OUTSTANDING'])) {
                        $groupedData[$groupKey]['categories'][$stackKey]['actualItems']++;
                        $groupedData[$groupKey]['categories'][$stackKey]['groups'][$groupName]['actualItems']++;
                    }
                }
            }
        }
        
        $groupedDataValues = array_values($groupedData);
        
        foreach ($groupedDataValues as $group) {
            $totalItems = $group['totalItems'];
            
            $catData = [];
            foreach ($group['categories'] as $catName => $cat) {
                $planPct = $totalItems > 0 ? round(($cat['planItems'] / $totalItems) * 100, 1) : 0;
                $actPct = $totalItems > 0 ? round(($cat['actualItems'] / $totalItems) * 100, 1) : 0;
                
                $groupsDetail = [];
                foreach ($cat['groups'] as $gName => $gData) {
                    $gPlanPct = $totalItems > 0 ? round(($gData['planItems'] / $totalItems) * 100, 1) : 0;
                    $gActPct = $totalItems > 0 ? round(($gData['actualItems'] / $totalItems) * 100, 1) : 0;
                    $groupsDetail[$gName] = [
                        'planPct' => $gPlanPct,
                        'actualPct' => $gActPct,
                        'planItems' => $gData['planItems'],
                        'actualItems' => $gData['actualItems']
                    ];
                }

                $catData[$catName] = [
                    'planPct' => $planPct,
                    'actualPct' => $actPct,
                    'planItems' => $cat['planItems'],
                    'actualItems' => $cat['actualItems'],
                    'groups' => $groupsDetail
                ];
            }
            
            $tooltipTitle = $group['tooltipTitle'];
            
            $chartTooltip = [
                $tooltipTitle,
                'Total: ' . $totalItems . ' items'
            ];
            
            $custData = [
                'id' => $group['key'],
                'po_no' => $group['chartLabel'],
                'chartLabel' => $this->wrapChartLabel($group['chartLabel'], 14, 2),
                'chartTooltip' => $chartTooltip,
                'totalItems' => $totalItems,
                'categories' => $catData
            ];
            
            $currentChunk[] = $custData;
            
            if (count($currentChunk) == 5) {
                $chunks[] = $currentChunk;
                $currentChunk = [];
            }
        }
        
        if (count($currentChunk) > 0) {
            $chunks[] = $currentChunk;
        }
        
        return $chunks;
    }

    /**
     * Wrap label into multiple lines so that it does not overflow horizontally in charts.
     */
    private function wrapChartLabel(string $text, int $maxLen = 14, int $maxLines = 3): array
    {
        $text = trim($text);
        if (empty($text)) {
            return [];
        }
        if (mb_strlen($text) <= $maxLen) {
            return [$text];
        }

        // Split on space, hyphen, underscore, slash, or before '('
        $tokens = preg_split('/(?<=[ \-_\\/])|(?=[(])/', $text, -1, PREG_SPLIT_NO_EMPTY);
        $lines = [];
        $currentLine = '';

        foreach ($tokens as $token) {
            while (mb_strlen($token) > $maxLen) {
                $take = mb_substr($token, 0, $maxLen);
                $token = mb_substr($token, $maxLen);
                if ($currentLine !== '') {
                    $lines[] = trim($currentLine);
                    $currentLine = '';
                }
                $lines[] = trim($take);
            }

            if ($currentLine === '') {
                $currentLine = $token;
            } elseif (mb_strlen($currentLine . $token) <= $maxLen) {
                $currentLine .= $token;
            } else {
                $lines[] = trim($currentLine);
                $currentLine = $token;
            }
        }
        if ($currentLine !== '') {
            $lines[] = trim($currentLine);
        }

        if (count($lines) > $maxLines) {
            $lastLine = implode(' ', array_slice($lines, $maxLines - 1));
            $lines = array_slice($lines, 0, $maxLines - 1);
            if (mb_strlen($lastLine) > $maxLen) {
                $lastLine = mb_substr($lastLine, 0, $maxLen - 2) . '..';
            }
            $lines[] = $lastLine;
        }

        return $lines;
    }

    /**
     * Lazy-load paginated KPI popover detail items on demand.
     */
    public function kpiDetails(Request $request, string $type)
    {
        $perPage = max(5, min(50, (int) $request->input('per_page', 10)));

        $poOnHandFilter = function ($q) {
            $q->whereDoesntHave('parts')
              ->orWhereHas('parts', function ($q2) {
                  $q2->whereNotIn('status', ['CLOSED', 'OUTSTANDING']);
              });
        };

        $formatPoItem = fn ($item) => [
            'title' => $item->po_no ?? '-',
            'subtitle' => (optional($item->customerCategory)->name ?? '-') . ' - ' . (optional($item->deliveryGroup)->name ?? '-'),
        ];

        $paginator = match ($type) {
            'active_models' => VehicleModel::whereIn(
                'id',
                NpcEvent::where($poOnHandFilter)->whereNotNull('model_id')->select('model_id')
            )
                ->select('name')
                ->distinct()
                ->orderBy('name')
                ->paginate($perPage),

            'total_po' => NpcEvent::select('id', 'po_no', 'customer_category_id', 'delivery_group_id')
                ->with(['customerCategory:id,name', 'deliveryGroup:id,name'])
                ->orderByDesc('id')
                ->paginate($perPage),

            'po_on_hand' => NpcEvent::where($poOnHandFilter)
                ->select('id', 'po_no', 'customer_category_id', 'delivery_group_id')
                ->with(['customerCategory:id,name', 'deliveryGroup:id,name'])
                ->orderByDesc('id')
                ->paginate($perPage),

            'po_complete' => NpcEvent::whereHas('parts')
                ->whereDoesntHave('parts', function ($q) {
                    $q->whereNotIn('status', ['CLOSED', 'OUTSTANDING']);
                })
                ->select('id', 'po_no', 'customer_category_id', 'delivery_group_id')
                ->with(['customerCategory:id,name', 'deliveryGroup:id,name'])
                ->orderByDesc('id')
                ->paginate($perPage),

            'stock' => NpcEvent::whereHas('parts', function ($q) {
                    $q->where('status', 'FINISHED');
                })
                ->select('id', 'po_no', 'customer_category_id', 'delivery_group_id')
                ->with(['customerCategory:id,name', 'deliveryGroup:id,name'])
                ->orderByDesc('id')
                ->paginate($perPage),

            default => abort(404),
        };

        $items = $type === 'active_models'
            ? $paginator->getCollection()->map(fn ($model) => [
                'title' => $model->name ?? '-',
                'subtitle' => null,
            ])->values()
            : $paginator->getCollection()->map($formatPoItem)->values();

        return response()->json([
            'items' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem() ?? 0,
                'to' => $paginator->lastItem() ?? 0,
            ],
        ]);
    }

    /**
     * Get vehicle models for filter dropdown.
     */
    public function selectModels(Request $request)
    {
        $models = VehicleModel::where('customer_id', $request->customer_id)
            ->where('status_id', 3) // Only Project status
            ->whereIn('id', function ($q) {
                $q->selectRaw('MIN(id)')->from('models')->where('status_id', 3)->groupBy('name', 'customer_id');
            })
            ->orderBy('name')
            ->get(['id', 'name as text']);

        return response()->json(['results' => $models]);
    }

    /**
     * Get customers for filter dropdown.
     */
    public function selectCustomers()
    {
        return response()->json(['results' => []]);
    }

    /**
     * Get statuses for filter dropdown.
     */
    public function selectStatuses()
    {
        return response()->json(['results' => []]);
    }
}
