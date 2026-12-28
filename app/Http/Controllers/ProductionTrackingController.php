<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class ProductionTrackingController extends Controller
{
    private function buildQuery($statusParam, $search = null)
    {
        $query = \App\Models\NpcPart::with(['event.customerCategory', 'event.deliveryGroup', 'processes.process', 'processes.department', 'checkpoints', 'checksheet.rejectedBy', 'product.vehicleModel.customer', 'drawingRevision']);

        if ($statusParam !== 'all') {
            if ($statusParam === 'CLOSED') {
                $query->whereIn('status', ['CLOSED', 'OUTSTANDING']);
            }
        }
        
        if (request()->has('filter') && request('filter') === 'ecn_updated') {
            $query->whereNotIn('status', ['FINISHED', 'CLOSED'])
                  ->whereNotNull('part_revision_id')
                  ->whereHas('product.docPackage', function ($q) {
                      $q->whereColumn('doc_packages.current_revision_id', '!=', 'npc_parts.part_revision_id');
                  });
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->whereHas('product', function ($q) use ($search) {
                    $q->where('part_no', 'like', "%{$search}%")
                      ->orWhere('part_name', 'like', "%{$search}%");
                })
                ->orWhereHas('event', function ($q) use ($search) {
                    $q->where('po_no', 'like', "%{$search}%");
                });
            });
        }
        
        if (request()->filled('customer_filter') && request('customer_filter') !== 'null' && request('customer_filter') !== 'all') {
            $customerFilter = request('customer_filter');
            $query->whereHas('product.vehicleModel', function ($q) use ($customerFilter) {
                $q->where('customer_id', $customerFilter);
            });
        }

        if (request()->filled('model_filter') && request('model_filter') !== 'null' && request('model_filter') !== 'all') {
            $modelFilter = request('model_filter');
            $query->whereHas('event', function ($q) use ($modelFilter) {
                $q->where('model_id', $modelFilter);
            });
        }

        if (request()->filled('po_filter') && request('po_filter') !== 'null' && request('po_filter') !== 'all') {
            $poFilter = request('po_filter');
            $query->whereHas('event', function ($q) use ($poFilter) {
                $q->where('po_no', $poFilter);
            });
        }

        if (request()->has('status_filter') && request('status_filter') !== '') {
            $query->where('status', request('status_filter'));
        }

        if (request()->filled('work_status_filter') && !in_array(request('work_status_filter'), ['all', 'null', ''])) {
            $workStatus = request('work_status_filter');
            $pendingMap = [
                'PO_REGISTERED'        => ['PO_REGISTERED'],
                'WAITING_DEPT_CONFIRM' => ['PO_REGISTERED', 'WAITING_DEPT_CONFIRM'],
                'WAITING_QE_CHECK'     => ['PO_REGISTERED', 'WAITING_DEPT_CONFIRM', 'WAITING_QE_CHECK'],
                'WAITING_MGM_CHECK'    => ['PO_REGISTERED', 'WAITING_DEPT_CONFIRM', 'WAITING_QE_CHECK', 'WAITING_MGM_CHECK'],
            ];

            if (isset($pendingMap[$statusParam])) {
                if ($workStatus === 'pending') {
                    $query->whereIn('status', $pendingMap[$statusParam]);
                } elseif ($workStatus === 'done') {
                    $query->whereNotIn('status', $pendingMap[$statusParam]);
                }
            }
        }

        if (request()->filled('target_date_filter') && request('target_date_filter') !== 'null' && request('target_date_filter') !== '') {
            $targetDate = request('target_date_filter');
            if ($statusParam === 'WAITING_MGM_CHECK') {
                $query->where(function($q) use ($targetDate) {
                    $q->whereDate('mgm_target_date', $targetDate)
                      ->orWhere(function($subQ) use ($targetDate) {
                          $subQ->whereNull('mgm_target_date')->whereDate('delivery_date', $targetDate);
                      });
                });
            } elseif ($statusParam === 'WAITING_QE_CHECK') {
                $query->where(function($q) use ($targetDate) {
                    $q->whereDate('qc_target_date', $targetDate)
                      ->orWhere(function($subQ) use ($targetDate) {
                          $subQ->whereNull('qc_target_date')->whereDate('delivery_date', $targetDate);
                      });
                });
            } else {
                $query->whereDate('delivery_date', $targetDate);
            }
        }
        
        return $query;
    }

    private function renderTrackingPage($statusParam, $pageTitle, $pageIcon, $pageDesc, $viewFile = 'tracking.index')
    {
        if (request()->ajax()) {
            $search = request('search')['value'] ?? null; // Datatables sends search in search[value]
            $query = $this->buildQuery($statusParam, $search);
            
            if (request('fetch_all_ids') == '1') {
                $parts = $query->get();
                $ids = [];
                foreach ($parts as $part) {
                    if ($viewFile === 'tracking.qc' || $viewFile === 'tracking.stock') {
                        if ($part->checksheet && !in_array($part->status, ['PO_REGISTERED', 'WAITING_DEPT_CONFIRM'])) {
                            $ids[] = $part->hashed_id;
                        }
                    } else {
                        $ids[] = $part->hashed_id;
                    }
                }
                return response()->json(['ids' => $ids]);
            }

            $dt = \Yajra\DataTables\Facades\DataTables::of($query)
                ->filter(function ($query) {
                    // Search is already handled in buildQuery()
                })
                ->order(function ($query) use ($statusParam) {
                    if (
                        request('work_status_filter') === 'pending' &&
                        in_array($statusParam, ['WAITING_DEPT_CONFIRM', 'WAITING_QE_CHECK', 'WAITING_MGM_CHECK'], true)
                    ) {
                        $query->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END ASC', [$statusParam]);
                    }
                    $query->orderBy('created_at', 'desc');
                })
                ->addIndexColumn()
                ->addColumn('hashed_id', function ($part) {
                    return $part->hashed_id;
                });
                
            if ($viewFile === 'tracking.qc') {
                $dt->addColumn('create_checksheet_url', function ($part) {
                    return route('checksheets.create', $part->hashed_id);
                })
                ->addColumn('print_label_url', function ($part) {
                    return route('checksheets.print-label', $part->hashed_id);
                })
                ->addColumn('rollback_qc_url', function ($part) {
                    return route('tracking.qc.rollback', $part->hashed_id);
                })
                ->addColumn('rollback_process_url', function ($part) {
                    return route('tracking.process.rollback', $part->hashed_id);
                })
                ->addColumn('has_checksheet', function ($part) {
                    return $part->checksheet && ($part->checksheet->qe_checked_by !== null || $part->checksheet->accuracy_percentage !== null);
                })
                ->addColumn('can_rollback_process', function ($part) {
                    return $part->status === 'WAITING_QE_CHECK';
                })
                ->addColumn('can_rollback', function ($part) {
                    return $part->status === 'WAITING_MGM_CHECK' && (!$part->checksheet || !$part->checksheet->mgm_checked_by);
                })
                ->addColumn('is_rejected', function ($part) {
                    return (bool) (($part->checksheet && $part->checksheet->reject_reason && !$part->checksheet->resubmitted_at) || ($part->rollback_reason && $part->status === 'WAITING_QE_CHECK'));
                })
                ->addColumn('reject_reason', function ($part) {
                    return ($part->checksheet && $part->checksheet->reject_reason && !$part->checksheet->resubmitted_at)
                        ? $part->checksheet->reject_reason
                        : ($part->rollback_reason ?? null);
                })
                ->addColumn('rejected_by_name', function ($part) {
                    return optional(optional($part->checksheet)->rejectedBy)->name ?? null;
                })
                ->addColumn('rejected_from_stage', function ($part) {
                    return optional($part->checksheet)->rejected_from_stage ?? null;
                })
                ->addColumn('rejected_from_stage_label', function ($part) {
                    if (!$part->checksheet || !$part->checksheet->rejected_from_stage) {
                        return null;
                    }
                    $stage = $part->checksheet->rejected_from_stage;
                    $levelMap = [
                        'WAITING_QE_STAFF'   => 'QE Staff',
                        'WAITING_MGM_STAFF'  => 'NPC Staff',
                        'WAITING_QE_SPV'     => 'QE SPV',
                        'WAITING_MGM_SPV'    => 'NPC SPV',
                        'WAITING_QE_ASSMAN'  => 'QE Asst Mgr',
                        'WAITING_MGM_ASSMAN' => 'NPC Asst Mgr',
                        'WAITING_QE_MGR'     => 'QE Mgr',
                        'WAITING_MGM_MGR'    => 'NPC Mgr',
                        'APPROVED'           => 'Fully Approved',
                    ];
                    return $levelMap[$stage] ?? str_replace('WAITING_', '', $stage);
                })
                ->addColumn('rejected_at_formatted', function ($part) {
                    return optional($part->checksheet)->rejected_at ? \Carbon\Carbon::parse($part->checksheet->rejected_at)->format('d M Y, H:i') : null;
                })
                ->addColumn('reject_photo_url', function ($part) {
                    if ($part->checksheet && $part->checksheet->reject_photo_path) {
                        return url('file/storage/' . ltrim(str_replace('public/', '', $part->checksheet->reject_photo_path), '/'));
                    }
                    return null;
                });
            } elseif ($viewFile === 'tracking.production') {
                $dt->addColumn('can_manage_active_process', function ($part) {
                    $activeProcess = $part->processes->sortBy('sequence_order')->firstWhere(function ($p) {
                        return in_array($p->status, ['WAITING', 'HOLD'], true);
                    });
                    if (!$activeProcess || !auth()->check()) {
                        return false;
                    }
                    return auth()->user()->belongsToNpcDepartment($activeProcess->department);
                });
                $dt->addColumn('can_rollback_previous_process', function ($part) {
                    $lastFinished = $part->processes->whereIn('status', ['FINISHED', 'HOLD'])->sortByDesc('sequence_order')->first();
                    if (!$lastFinished || !auth()->check()) {
                        return false;
                    }
                    $activeProcess = $part->processes->sortBy('sequence_order')->firstWhere(function ($p) {
                        return in_array($p->status, ['WAITING', 'HOLD'], true);
                    });
                    return auth()->user()->belongsToNpcDepartment($lastFinished->department)
                        || ($activeProcess && auth()->user()->belongsToNpcDepartment($activeProcess->department));
                });
                $dt->addColumn('complete_process_url', function ($part) {
                    return route('tracking.process.complete', $part->hashed_id);
                })
                ->addColumn('rollback_process_url', function ($part) {
                    return route('tracking.process.rollback', $part->hashed_id);
                })
                ->addColumn('hold_process_url', function ($part) {
                    return route('tracking.process.hold', $part->hashed_id);
                })
                ->addColumn('resume_process_url', function ($part) {
                    return route('tracking.process.resume', $part->hashed_id);
                });
            } elseif ($viewFile === 'tracking.stock') {
                $dt->addColumn('deliver_url', function ($part) {
                    return route('tracking.deliver', $part->hashed_id);
                })
                ->addColumn('print_label_url', function ($part) {
                    return route('checksheets.print-label', $part->hashed_id);
                });
            } elseif ($viewFile === 'tracking.setup') {
                $dt->addColumn('routing_edit_url', function ($part) {
                    return route('parts.routing.edit', $part->hashed_id);
                })
                ->addColumn('rollback_setup_url', function ($part) {
                    return route('tracking.setup.rollback', $part->hashed_id);
                })
                ->addColumn('can_rollback_setup', function ($part) {
                    return $part->status === 'WAITING_DEPT_CONFIRM' && !$part->processes->where('status', 'FINISHED')->count();
                })
                ->addColumn('is_overdue', function ($part) {
                    return \Carbon\Carbon::now()->startOfDay()->diffInDays(\Carbon\Carbon::parse($part->delivery_date)->startOfDay(), false) < 0;
                });
            } elseif ($viewFile === 'tracking.mgm') {
                $dt->addColumn('create_checksheet_url', function ($part) {
                    return route('checksheets.create', $part->hashed_id);
                })
                ->addColumn('export_checksheet_url', function ($part) {
                    return $part->checksheet ? route('checksheets.export', $part->checksheet->hashed_id) : null;
                })
                ->addColumn('master_status', function ($part) {
                    return optional(optional($part->product)->productDetail)->master_checksheet_status ?? 'DRAFT';
                });
            } elseif ($viewFile === 'tracking.index') {
                $dt->addColumn('has_ecn_update', function ($part) {
                    return $part->has_ecn_update;
                });
            }
            
            // Add other pages when ready
            
            return $dt->make(true);
        }

        // For DataTables views, we don't need the actual parts data on initial load.
        if (in_array($viewFile, ['tracking.qc', 'tracking.production', 'tracking.stock', 'tracking.setup', 'tracking.mgm', 'tracking.index'])) {
            $parts = new \Illuminate\Pagination\LengthAwarePaginator([], 0, 15);
        } else {
            // For other views that still use normal Laravel pagination
            $search = request('search');
            $parts = $this->buildQuery($statusParam, $search)->latest()->paginate(15)->appends(request()->query());
        }
        
        $customers = \App\Models\Customer::orderBy('name')->get();
        $models = \App\Models\VehicleModel::whereIn('id', function($q) { $q->selectRaw('MIN(id)')->from('models')->groupBy('name', 'customer_id'); })->orderBy('name')->get();
        $poList = \App\Models\NpcEvent::select('po_no')->whereNotNull('po_no')->where('po_no', '!=', '')->distinct()->orderBy('po_no')->get();
        
        // Conditional Status: only fetch statuses that are applicable for the current page
        $baseQuery = $this->buildQuery($statusParam, null);
        $status_options = $baseQuery->select('status')->distinct()->pluck('status');

        return view($viewFile, compact('parts', 'statusParam', 'pageTitle', 'pageIcon', 'pageDesc', 'customers', 'models', 'poList', 'status_options'));
    }

    public function index(\Illuminate\Http\Request $request)
    {
        $metrics = [
            'draft' => \App\Models\NpcPart::where('status', 'PO_REGISTERED')->count(),
            'part_making' => \App\Models\NpcPart::whereIn('status', ['WAITING_DEPT_CONFIRM', 'IN_PRODUCTION'])->count(),
            'qe' => \App\Models\NpcPart::where('status', 'WAITING_QE_CHECK')->count(),
            'mgm' => \App\Models\NpcPart::whereIn('status', ['WAITING_MGM_CHECK', 'WAITING_APPROVAL'])->count(),
            'delivery' => \App\Models\NpcPart::whereIn('status', ['FINISHED', 'OUTSTANDING'])->count(), // Note: delivery in filter had FINISHED and OUTSTANDING, CLOSED was separate
        ];

        if ($request->ajax()) {
            $query = \App\Models\NpcEvent::with(['customerCategory', 'parts.product', 'parts.processes.process', 'parts.processes.department', 'parts.checksheet'])->whereHas('parts');
            
            // Note: DataTables search is usually handled by $request->search['value'] but we will let Yajra handle it.
            // Custom search logic if we want to search in related tables:
            
            return \Yajra\DataTables\Facades\DataTables::of($query)
                ->order(function ($q) {
                    $q->orderBy('created_at', 'desc');
                })
                ->addIndexColumn()
                ->addColumn('earliest_delivery', function ($po) {
                    return $po->parts->min('delivery_date');
                })
                ->addColumn('total_parts', function ($po) {
                    return $po->parts->count();
                })
                ->addColumn('closed_parts', function ($po) {
                    return $po->parts->where('status', 'CLOSED')->count();
                })
                ->addColumn('created_date_formatted', function ($po) {
                    return $po->created_at ? $po->created_at->format('d M y') : '-';
                })
                ->filter(function ($query) use ($request) {
                    if ($request->has('search') && !empty($request->search['value'])) {
                        $search = $request->search['value'];
                        $query->where(function ($q) use ($search) {
                            $q->where('po_no', 'like', "%{$search}%")
                              ->orWhere('delivery_to', 'like', "%{$search}%")
                              ->orWhereHas('customerCategory', function ($q) use ($search) {
                                  $q->where('name', 'like', "%{$search}%")
                                    ->orWhereHas('customer', function ($q) use ($search) {
                                        $q->where('code', 'like', "%{$search}%")
                                          ->orWhere('name', 'like', "%{$search}%");
                                    });
                              });
                        });
                    }

                    if ($request->filled('customer_filter') && $request->customer_filter !== 'all') {
                        $customerFilter = $request->customer_filter;
                        $query->whereHas('customerCategory.customer', function ($q) use ($customerFilter) {
                            $q->where('id', $customerFilter);
                        });
                    }

                    if ($request->filled('model_filter') && $request->model_filter !== 'all') {
                        $modelFilter = $request->model_filter;
                        $query->where('model_id', $modelFilter);
                    }

                    if ($request->filled('po_filter') && $request->po_filter !== 'all') {
                        $poFilter = $request->po_filter;
                        $query->where('po_no', $poFilter);
                    }

                    if ($request->filled('date_filter')) {
                        $dateFilter = $request->date_filter;
                        $query->whereHas('parts', function ($q) use ($dateFilter) {
                            $q->whereDate('delivery_date', $dateFilter);
                        });
                    }

                    if ($request->filled('progress_filter') && $request->progress_filter !== 'all') {
                        $prog = $request->progress_filter;
                        if ($prog === 'closed') {
                            $query->whereDoesntHave('parts', function ($q) {
                                $q->where('status', '!=', 'CLOSED');
                            });
                        } elseif ($prog === 'draft') {
                            $query->whereHas('parts', function ($q) {
                                $q->where('status', 'PO_REGISTERED');
                            });
                        } elseif ($prog === 'part_making') {
                            $query->whereHas('parts', function ($q) {
                                $q->whereIn('status', ['WAITING_DEPT_CONFIRM', 'IN_PRODUCTION']);
                            });
                        } elseif ($prog === 'qe') {
                            $query->whereHas('parts', function ($q) {
                                $q->where('status', 'WAITING_QE_CHECK');
                            });
                        } elseif ($prog === 'mgm') {
                            $query->whereHas('parts', function ($q) {
                                $q->whereIn('status', ['WAITING_MGM_CHECK', 'WAITING_APPROVAL']);
                            });
                        } elseif ($prog === 'delivery') {
                            $query->whereHas('parts', function ($q) {
                                $q->whereIn('status', ['FINISHED', 'OUTSTANDING']);
                            });
                        }
                    }
                })
                ->make(true);
        }

        // Just pass an empty paginator to avoid breaking any blade view that might still expect it (if we didn't remove it)
        // Or simply empty collection
        $pos = new \Illuminate\Pagination\LengthAwarePaginator([], 0, 10);

        $customers = \App\Models\Customer::orderBy('name')->get();
        $models = \App\Models\VehicleModel::whereIn('id', function($q) { $q->selectRaw('MIN(id)')->from('models')->groupBy('name', 'customer_id'); })->orderBy('name')->get();
        $poList = \App\Models\NpcEvent::select('po_no')->whereNotNull('po_no')->where('po_no', '!=', '')->distinct()->orderBy('po_no')->get();
        $status_options = collect([]);

        return view('tracking.global', [
            'pos' => $pos,
            'statusParam' => 'all',
            'pageTitle' => 'Global Tracking',
            'pageIcon' => 'fa-globe',
            'pageDesc' => 'Track progress based on Purchase Order (PO)',
            'metrics' => $metrics,
            'customers' => $customers,
            'models' => $models,
            'poList' => $poList,
            'status_options' => $status_options
        ]);
    }

    public function setup(\Illuminate\Http\Request $request)
    {
        return $this->renderTrackingPage('PO_REGISTERED', 'Setup Routing Production', 'fa-route', 'Preparation of routing and production schedule for new PO', 'tracking.setup');
    }

    public function production(\Illuminate\Http\Request $request)
    {
        return $this->renderTrackingPage('WAITING_DEPT_CONFIRM', 'Process Production', 'fa-industry', 'Monitor the progress of components currently in the production stage', 'tracking.production');
    }

    public function qc(\Illuminate\Http\Request $request)
    {
        return $this->renderTrackingPage('WAITING_QE_CHECK', 'Quality Inspection (QC)', 'fa-microscope', 'Input and validation of quality inspection', 'tracking.qc');
    }

    public function mgm(\Illuminate\Http\Request $request)
    {
        return $this->renderTrackingPage('WAITING_MGM_CHECK', 'Management Check', 'fa-user-tie', 'Validation and final confirmation by management', 'tracking.mgm');
    }

    public function stock(\Illuminate\Http\Request $request)
    {
        return $this->renderTrackingPage('FINISHED', 'Finished Stock', 'fa-boxes-stacked', 'Finished components ready to be shipped', 'tracking.stock');
    }

    public function history(\Illuminate\Http\Request $request)
    {
        return $this->renderTrackingPage('CLOSED', 'Delivery History', 'fa-truck-fast', 'Components that have been delivered to the customer');
    }

    public function updateStatus(\Illuminate\Http\Request $request, \App\Models\NpcPart $part)
    {
        $request->validate([
            'status' => 'required|in:PO_REGISTERED,WAITING_DEPT_CONFIRM,IN_PRODUCTION,WAITING_QE_CHECK,WAITING_MGM_CHECK,FINISHED,OUTSTANDING,CLOSED',
            'actual_completion_date' => 'nullable|date',
            'production_notes' => 'nullable|string|max:500',
        ]);

        $updateData = ['status' => $request->status];

        if ($request->status === 'WAITING_QE_CHECK') {
            if ($request->filled('actual_completion_date')) {
                $updateData['actual_completion_date'] = $request->actual_completion_date;
            }
            if ($request->filled('production_notes')) {
                $updateData['production_notes'] = $request->production_notes;
            }
        }

        $part->update($updateData);

        return back()->with('success', 'Part Status successfully updated.');
    }
    public function holdProcess(\Illuminate\Http\Request $request, \App\Models\NpcPart $part)
    {
        $request->validate([
            'process_id'  => 'required',
            'hold_reason' => 'required|string|max:500',
        ]);

        $processId = $request->process_id;
        if (!is_numeric($processId)) {
            $hashids = new \Hashids\Hashids(env('APP_KEY'), 10);
            $decodedIds = $hashids->decode($processId);
            $processId = $decodedIds[0] ?? null;
        }

        $process = \App\Models\NpcPartProcess::with('department')
            ->where('id', $processId)
            ->where('npc_part_id', $part->id)
            ->firstOrFail();

        if (!auth()->check() || !auth()->user()->belongsToNpcDepartment($process->department)) {
            $deptName = optional($process->department)->name ?? 'assigned department';
            return back()->with('error', "Unauthorized: only users from department '{$deptName}' can hold this process.");
        }

        $process->update([
            'status' => 'HOLD',
            'hold_reason' => $request->hold_reason,
        ]);

        return back()->with('success', 'Process has been successfully held.');
    }

    public function resumeProcess(\Illuminate\Http\Request $request, \App\Models\NpcPart $part)
    {
        $request->validate([
            'process_id' => 'required',
        ]);

        $processId = $request->process_id;
        if (!is_numeric($processId)) {
            $hashids = new \Hashids\Hashids(env('APP_KEY'), 10);
            $decodedIds = $hashids->decode($processId);
            $processId = $decodedIds[0] ?? null;
        }

        $process = \App\Models\NpcPartProcess::with('department')
            ->where('id', $processId)
            ->where('npc_part_id', $part->id)
            ->firstOrFail();

        if (!auth()->check() || !auth()->user()->belongsToNpcDepartment($process->department)) {
            $deptName = optional($process->department)->name ?? 'assigned department';
            return back()->with('error', "Unauthorized: only users from department '{$deptName}' can resume this process.");
        }

        $process->update([
            'status' => 'WAITING',
            'hold_reason' => null,
        ]);

        return back()->with('success', 'Process has been successfully resumed.');
    }


    public function completeProcess(\Illuminate\Http\Request $request, \App\Models\NpcPart $part)
    {
        $rules = [
            'process_id'              => 'required',
            'actual_completion_date'  => 'required|date',
            'actual_qty'              => 'required|integer|min:' . $part->qty,
            'production_notes'        => 'nullable|string|max:500',
        ];

        if ($request->hasFile('photo')) {
            $rules['photo'] = 'required|mimes:jpeg,png,jpg,gif,pdf|max:30720';
        } elseif ($request->filled('photo_base64')) {
            // Will accept base64 payload instead
        } else {
            // Trigger required rule if neither provided
            $rules['photo'] = 'required|mimes:jpeg,png,jpg,gif,pdf|max:30720';
        }

        $request->validate($rules, [
            'process_id.required'             => 'Process ID is missing.',
            'actual_completion_date.required' => 'Actual Completion Date is required.',
            'actual_completion_date.date'     => 'Actual Completion Date must be a valid date.',
            'actual_qty.required'             => 'Total Qty Completed is required.',
            'actual_qty.integer'              => 'Total Qty Completed must be a number.',
            'actual_qty.min'                  => 'Total Qty Completed cannot be less than Planning PO (' . $part->qty . ' PCS).',
            'photo.required'                  => 'Photo evidence is required.',
            'photo.mimes'                     => 'The file must be a file of type: jpeg, png, jpg, gif, pdf.',
            'photo.max'                       => 'The file cannot be larger than 30MB.'
        ]);

        // Decode process_id (handles both numeric ID and hashed ID)
        $processId = $request->process_id;
        if (!is_numeric($processId)) {
            $hashids = new \Hashids\Hashids(env('APP_KEY'), 10);
            $decodedIds = $hashids->decode($processId);
            $processId = $decodedIds[0] ?? null;
        }

        $process = \App\Models\NpcPartProcess::with('department')
            ->where('id', $processId)
            ->where('npc_part_id', $part->id)
            ->firstOrFail();

        if (!auth()->check() || !auth()->user()->belongsToNpcDepartment($process->department)) {
            $deptName = optional($process->department)->name ?? 'assigned department';
            $msg = "Unauthorized: only users from department '{$deptName}' can complete this process.";
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 403);
            }
            return back()->with('error', $msg);
        }

        $photoPath = null;
        if ($request->hasFile('photo')) {
            $photoPath = $request->file('photo')->store('production_proofs', 'public');
        } elseif ($request->filled('photo_base64')) {
            $base64 = $request->photo_base64;
            $decoded = base64_decode($base64);
            
            $ext = 'png';
            $fileName = $request->input('photo_name', 'photo.png');
            $pathInfo = pathinfo($fileName);
            if (isset($pathInfo['extension'])) {
                $ext = strtolower($pathInfo['extension']);
            }
            
            $newFileName = 'production_proofs/' . \Illuminate\Support\Str::random(40) . '.' . $ext;
            \Illuminate\Support\Facades\Storage::disk('public')->put($newFileName, $decoded);
            $photoPath = $newFileName;
        }

        // Tandai proses ini selesai
        $process->update([
            'status' => 'FINISHED',
            'actual_completion_date' => $request->actual_completion_date,
            'actual_qty' => $request->actual_qty,
            'photo_proof' => $photoPath,
            'production_notes' => $request->production_notes,
        ]);

        // Kirim Notifikasi Email Thread PO ke Penerima di Process Selanjutnya
        $nextProcess = \App\Models\NpcPartProcess::where('npc_part_id', $part->id)
            ->where('sequence_order', '>', $process->sequence_order)
            ->orderBy('sequence_order', 'asc')
            ->first();

        try {
            $recipients = \App\Services\NotificationRecipientService::getRecipientsForNextProcess($nextProcess);
            if (!empty($recipients)) {
                \Illuminate\Support\Facades\Mail::to($recipients)
                    ->queue(new \App\Mail\PoProcessNotificationMail($process, $nextProcess));
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Failed sending PO process email notification: ' . $e->getMessage());
        }

        // Cek apakah part ini masih punya proses yang belum selesai berdasar urutan
        $remainingProcesses = \App\Models\NpcPartProcess::where('npc_part_id', $part->id)
            ->where('status', 'WAITING')
            ->count();

        // Jika tidak ada sisa proses, barulah lempar part ke divisi QC
        if ($remainingProcesses === 0) {
            $part->update([
                'status' => 'WAITING_QE_CHECK',
                'actual_completion_date' => $request->actual_completion_date,
                'production_notes' => $request->production_notes,
            ]);
            
            $msg = 'Production sequence complete. Goods successfully submitted to QC!';
            if ($request->expectsJson()) {
                session()->flash('success', $msg);
                return response()->json(['success' => true, 'message' => $msg]);
            }
            return back()->with('success', $msg);
        }

        $msg = 'Process marked as finished.';
        if ($request->expectsJson()) {
            session()->flash('success', $msg);
            return response()->json(['success' => true, 'message' => $msg]);
        }

        return back()->with('success', $msg);
    }

    public function rollbackSetup(\Illuminate\Http\Request $request, \App\Models\NpcPart $part)
    {
        // Cek apakah part ada di WAITING_DEPT_CONFIRM
        if ($part->status !== 'WAITING_DEPT_CONFIRM') {
            return back()->with('error', 'Only can rollback parts that are waiting for production.');
        }

        // Cek apakah ada proses yang sudah selesai
        $hasFinishedProcess = \App\Models\NpcPartProcess::where('npc_part_id', $part->id)
            ->where('status', 'FINISHED')
            ->exists();
            
        if ($hasFinishedProcess) {
            return back()->with('error', 'Cannot rollback to Setup because there is already a department that has completed the production process.');
        }

        // Delete semua proses yang masih WAITING karena akan di-setup ulang
        $part->processes()->delete();

        // Kembalikan ke PO_REGISTERED
        $part->update([
            'status' => 'PO_REGISTERED',
            'qc_target_date' => null,
            'mgm_target_date' => null
        ]);

        $latestActivity = $part->activities()->latest()->first();
        if ($latestActivity && $latestActivity->event === 'updated') {
            $latestActivity->update([
                'event' => 'rollbacked',
                'description' => 'Rollback Setup Routing'
            ]);
        }

        return back()->with('success', 'Successfully canceled (rollback) setup routing. Part returns to the setup queue.');
    }

    public function rollbackProcess(\Illuminate\Http\Request $request, \App\Models\NpcPart $part)
    {
        // Temukan proses terakhir yang sudah FINISHED atau HOLD
        $lastFinishedProcess = \App\Models\NpcPartProcess::where('npc_part_id', $part->id)
            ->whereIn('status', ['FINISHED', 'HOLD'])
            ->orderBy('sequence_order', 'desc')
            ->first();

        if (!$lastFinishedProcess) {
            return back()->with('error', 'No processes can be rolled back.');
        }

        // Cek apakah sudah diproses oleh departemen selanjutnya (misal QC sudah isi checksheet)
        if (!in_array($part->status, ['WAITING_DEPT_CONFIRM', 'WAITING_QE_CHECK'])) {
             return back()->with('error', 'No rollback because it has been processed by the next stage (QC/MGM/Stock).');
        }
        
        if ($part->status === 'WAITING_QE_CHECK') {
            // Kita izinkan rollback meskipun checksheet sudah ada, checksheet akan dihapus otomatis di bawah
        }

        // Delete bukti foto jika ada
        if ($lastFinishedProcess->photo_proof) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($lastFinishedProcess->photo_proof);
        }

        // Kembalikan status proses
        $lastFinishedProcess->update([
            'status' => 'WAITING',
            'actual_completion_date' => null,
            'actual_qty' => null,
            'photo_proof' => null,
            'hold_reason' => null
        ]);

        $latestProcessActivity = $lastFinishedProcess->activities()->latest()->first();
        if ($latestProcessActivity && $latestProcessActivity->event === 'updated') {
            $latestProcessActivity->update([
                'event' => 'rollbacked',
                'description' => 'Rollback Process Production'
            ]);
        }

        // Kembalikan status part jika sebelumnya sudah dilempar ke QC
        if ($part->status === 'WAITING_QE_CHECK') {
            $part->update([
                'status' => 'WAITING_DEPT_CONFIRM',
                'actual_completion_date' => null,
                'production_notes' => null,
            ]);

            $latestPartActivity = $part->activities()->latest()->first();
            if ($latestPartActivity && $latestPartActivity->event === 'updated') {
                $latestPartActivity->update([
                    'event' => 'rollbacked',
                    'description' => 'Rollback Process Production'
                ]);
            }
            
            // Delete checksheet pending jika ada
            if ($part->checksheet) {
                $part->checksheet->details()->delete();
                $part->checksheet->delete();
            }
        }

        return back()->with('success', 'Success rollback process ' . optional($lastFinishedProcess->process)->process_name . '.');
    }

    public function rollbackQc(\Illuminate\Http\Request $request, \App\Models\NpcPart $part)
    {
        // Only allow rollback if the part is in WAITING_MGM_CHECK
        if ($part->status !== 'WAITING_MGM_CHECK') {
            return back()->with('error', 'Only parts waiting for MGM check can be rolled back to QC.');
        }

        // Check if MGM has started checking (signed the checksheet)
        if ($part->checksheet && $part->checksheet->mgm_checked_by) {
            return back()->with('error', 'No rollback because MGM has already signed the checksheet.');
        }
        
        $part->update([
            'status' => 'WAITING_QE_CHECK',
            'mgm_target_date' => null, // Reset MGM target date if any
        ]);

        $latestActivity = $part->activities()->latest()->first();
        if ($latestActivity && $latestActivity->event === 'updated') {
            $latestActivity->update([
                'event' => 'rollbacked',
                'description' => 'Rollback QC Check'
            ]);
        }

        return back()->with('success', 'Successfully rolled back part from MGM to QC Check stage.');
    }

    public function rollbackMgm(\Illuminate\Http\Request $request, \App\Models\NpcPart $part)
    {
        $user = auth()->user();
        $isAdmin = $user && $user->roles->filter(function($role) {
            $code = strtolower($role->code);
            $name = strtolower($role->role_name);
            return $code === 'administrator' || $code === 'npc_admin' || $name === 'administrator';
        })->isNotEmpty();

        $allowedStatuses = ['WAITING_APPROVAL', 'FINISHED'];
        if ($isAdmin) {
            $allowedStatuses = array_merge($allowedStatuses, ['OUTSTANDING', 'CLOSED']);
        }

        // Only allow rollback if the part is in WAITING_APPROVAL or FINISHED (or Admin)
        if (!in_array($part->status, $allowedStatuses)) {
            return back()->with('error', 'Only parts in Approval or Finished stock can be rolled back to MGM.');
        }

        // Check if Approval has already progressed (allow if just started or already fully approved)
        if ($part->checksheet && $part->checksheet->approval_status !== null && !in_array($part->checksheet->approval_status, ['WAITING_MGM_STAFF', 'APPROVED'])) {
            return back()->with('error', 'Cannot rollback because Checksheet Approval is currently in progress.');
        }

        // If it's FINISHED, check if it has already started being delivered
        if ($part->status === 'FINISHED' && $part->delivered_qty > 0 && !$isAdmin) {
            return back()->with('error', 'Cannot rollback because part has already started delivery.');
        }

        $request->validate([
            'rollback_reason' => 'required|string|max:500'
        ]);

        $partUpdateData = [
            'status' => 'WAITING_MGM_CHECK',
            'rollback_reason' => $request->rollback_reason,
        ];

        if ($isAdmin && in_array($part->status, ['OUTSTANDING', 'CLOSED']) || ($part->status === 'FINISHED' && $part->delivered_qty > 0)) {
            $partUpdateData['delivered_qty'] = 0;
        }

        $part->update($partUpdateData);

        if ($part->checksheet) {
            // Reset MGM and Approval fields but PRESERVE the checksheet and QC inputs
            $part->checksheet->update([
                'mgm_checked_by' => null,
                'mgm_check_date' => null,
                'approval_status' => 'WAITING_QE_STAFF',
                'mgm_staff_id' => null, 'mgm_staff_date' => null,
                'mgm_spv_id' => null, 'mgm_spv_date' => null,
                'mgm_assman_id' => null, 'mgm_assman_date' => null,
                'mgm_mgr_id' => null, 'mgm_mgr_date' => null,
                'qe_staff_id' => null, 'qe_staff_date' => null,
                'qe_spv_id' => null, 'qe_spv_date' => null,
                'qe_assman_id' => null, 'qe_assman_date' => null,
                'qe_mgr_id' => null, 'qe_mgr_date' => null,
            ]);
        }

        $latestActivity = $part->activities()->latest()->first();
        if ($latestActivity && $latestActivity->event === 'updated') {
            $latestActivity->update([
                'event' => 'rollbacked',
                'description' => 'Rollback Management Check'
            ]);
        }

        return back()->with('success', 'Successfully rolled back part to Management Check stage.');
    }

    public function deliver(\Illuminate\Http\Request $request, \App\Models\NpcPart $part)
    {
        $request->validate([
            'delivered_qty' => 'required|integer|min:1'
        ]);

        $maxQty = $part->qty - $part->delivered_qty;
        if ($request->delivered_qty > $maxQty) {
            return back()->with('error', 'The quantity to be sent exceeds the remaining quantity (' . $maxQty . ' PCS).');
        }

        $newDeliveredQty = $part->delivered_qty + $request->delivered_qty;
        $status = ($newDeliveredQty >= $part->qty) ? 'CLOSED' : 'OUTSTANDING';

        $part->update([
            'status' => $status,
            'delivered_qty' => $newDeliveredQty,
            'actual_delivery' => \Carbon\Carbon::now()
        ]);

        $msg = ($status === 'CLOSED') 
            ? 'Part successfully delivered in full to customer and closed.'
            : 'Partial delivery successfully recorded (' . $request->delivered_qty . ' PCS). The remaining quantity is still outstanding.';

        return back()->with('success', $msg);
    }

    /**
     * Bulk import process, QE, and MGM target dates from the exported Routing Template Excel.
     * Uses live masterRoutings from the database and transitions PO_REGISTERED -> WAITING_DEPT_CONFIRM.
     */
    public function importSetup(\Illuminate\Http\Request $request)
    {
        $request->validate([
            'file' => 'required|mimes:xlsx,xls,csv|max:10240',
        ]);

        try {
            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($request->file('file')->getRealPath());
            $rows = $spreadsheet->getActiveSheet()->toArray();
            $headers = array_shift($rows) ?? [];

            $processesByName = \App\Models\NpcProcess::all()->keyBy(function ($proc) {
                return strtolower(trim($proc->process_name));
            });

            $partIdColIndex = null;
            $processColumns = []; // [colIndex => NpcProcess]
            $qcColIndex = null;
            $mgmColIndex = null;

            foreach ($headers as $colIndex => $headerVal) {
                $rawHeader = strtolower(trim((string) $headerVal));
                if ($rawHeader === '') {
                    continue;
                }

                if (in_array($rawHeader, ['part id', 'npc part id'], true)) {
                    $partIdColIndex = $colIndex;
                    continue;
                }

                $normalized = preg_replace('/\s*\(yyyy-mm-dd\)\s*$/i', '', $rawHeader);
                $normalized = preg_replace('/\s*#\d+\s*$/', '', $normalized);
                $normalized = preg_replace('/^target\s+/i', '', $normalized);
                $normalized = trim($normalized);

                if (in_array($normalized, ['qe', 'qc', 'qe target', 'qc target', 'qe target date', 'qc target date', 'quality check (qe)'], true)) {
                    $qcColIndex = $colIndex;
                } elseif (in_array($normalized, ['mgm', 'mgm target', 'mgm target date', 'management check (mgm)'], true)) {
                    $mgmColIndex = $colIndex;
                } elseif (isset($processesByName[$normalized])) {
                    $processColumns[$colIndex] = $processesByName[$normalized];
                }
            }

            if ($partIdColIndex === null) {
                return back()->with('error', 'Format file tidak sesuai: kolom "PART ID" tidak ditemukan. Gunakan template hasil Export dari kolom Action di halaman Event/PO.');
            }

            if (empty($processColumns) && $qcColIndex === null && $mgmColIndex === null) {
                return back()->with('error', 'Tidak ditemukan kolom proses, QE TARGET, atau MGM TARGET di file Excel.');
            }

            \Illuminate\Support\Facades\DB::beginTransaction();

            $updatedCount = 0;
            $skippedCount = 0;
            $rowErrors = [];

            foreach ($rows as $index => $row) {
                $actualRowNumber = $index + 2;
                $rawPartId = trim((string) ($row[$partIdColIndex] ?? ''));
                if ($rawPartId === '') {
                    continue; // Skip blank rows
                }

                // Collect dates; if the entire row has no dates filled, skip it cleanly
                $datesByProcessId = [];
                $hasAnyDate = false;
                $dateParseFailed = false;

                foreach ($processColumns as $colIndex => $procModel) {
                    $rawVal = $row[$colIndex] ?? null;
                    if ($rawVal !== null && trim((string) $rawVal) !== '') {
                        $hasAnyDate = true;
                        $rawStr = trim((string) $rawVal);
                        $parts = (!is_numeric($rawVal) && preg_match('/[,;]/', $rawStr))
                            ? preg_split('/\s*[,;]\s*/', $rawStr, -1, PREG_SPLIT_NO_EMPTY)
                            : [$rawVal];

                        foreach ($parts as $datePart) {
                            $parsed = $this->parseExcelDate($datePart);
                            if ($parsed === false) {
                                $rowErrors[] = "Row {$actualRowNumber}: Format tanggal tidak valid pada kolom '{$procModel->process_name}'.";
                                $dateParseFailed = true;
                                break 2;
                            }
                            if ($parsed !== null) {
                                $datesByProcessId[$procModel->id][] = $parsed;
                            }
                        }
                    }
                }
                if ($dateParseFailed) {
                    continue;
                }

                $qcTargetDate = null;
                if ($qcColIndex !== null && isset($row[$qcColIndex]) && trim((string) $row[$qcColIndex]) !== '') {
                    $hasAnyDate = true;
                    $qcTargetDate = $this->parseExcelDate($row[$qcColIndex]);
                    if ($qcTargetDate === false) {
                        $rowErrors[] = "Row {$actualRowNumber}: Format tanggal tidak valid pada kolom QE TARGET.";
                        continue;
                    }
                }

                $mgmTargetDate = null;
                if ($mgmColIndex !== null && isset($row[$mgmColIndex]) && trim((string) $row[$mgmColIndex]) !== '') {
                    $hasAnyDate = true;
                    $mgmTargetDate = $this->parseExcelDate($row[$mgmColIndex]);
                    if ($mgmTargetDate === false) {
                        $rowErrors[] = "Row {$actualRowNumber}: Format tanggal tidak valid pada kolom MGM TARGET.";
                        continue;
                    }
                }

                if (!$hasAnyDate) {
                    $skippedCount++;
                    continue;
                }

                if (!ctype_digit($rawPartId)) {
                    $rowErrors[] = "Row {$actualRowNumber}: PART ID '{$rawPartId}' tidak valid.";
                    continue;
                }

                $part = \App\Models\NpcPart::with([
                    'product.masterRoutings.process.departments',
                    'product.masterRoutings.department',
                    'event',
                ])->find((int) $rawPartId);

                if (!$part) {
                    $rowErrors[] = "Row {$actualRowNumber}: Part dengan ID '{$rawPartId}' tidak ditemukan di database.";
                    continue;
                }

                $partNo = optional($part->product)->part_no ?? "ID {$part->id}";

                if (!$part->product || $part->product->masterRoutings->isEmpty()) {
                    $rowErrors[] = "Row {$actualRowNumber} (Part '{$partNo}'): Part belum memiliki Master Routing di database.";
                    continue;
                }

                if ($part->status !== 'PO_REGISTERED' && $part->status !== 'WAITING_DEPT_CONFIRM') {
                    $rowErrors[] = "Row {$actualRowNumber} (Part '{$partNo}'): Status saat ini '{$part->status}', tidak dapat diubah lewat Import Setup.";
                    continue;
                }

                $deliveryDate = $part->delivery_date
                    ? \Carbon\Carbon::parse($part->delivery_date)->format('Y-m-d')
                    : now()->format('Y-m-d');

                $built = \App\Services\PartRoutingService::buildRoutingFromProduct($part->product, $datesByProcessId);
                if (!empty($built['missing_departments'])) {
                    $rowErrors[] = "Row {$actualRowNumber} (Part '{$partNo}'): Belum ada departemen default untuk proses: " . implode(', ', $built['missing_departments']) . '.';
                    continue;
                }
                if (!empty($built['missing_processes'])) {
                    $rowErrors[] = "Row {$actualRowNumber} (Part '{$partNo}'): Tanggal proses belum lengkap: " . implode(', ', $built['missing_processes']) . '.';
                    continue;
                }

                $scheduleError = \App\Services\PartRoutingService::validateSchedule(
                    $deliveryDate,
                    $built['routing'],
                    $qcTargetDate,
                    $mgmTargetDate
                );
                if ($scheduleError) {
                    $rowErrors[] = "Row {$actualRowNumber} (Part '{$partNo}'): {$scheduleError}";
                    continue;
                }

                \App\Services\PartRoutingService::applyScheduleToPart(
                    $part,
                    $built['routing'],
                    $qcTargetDate,
                    $mgmTargetDate
                );
                $updatedCount++;
            }

            if (!empty($rowErrors)) {
                \Illuminate\Support\Facades\DB::rollBack();
                $errorList = "<ul class='list-disc pl-5 mt-2 space-y-1'>";
                foreach (array_slice($rowErrors, 0, 10) as $err) {
                    $errorList .= "<li>{$err}</li>";
                }
                if (count($rowErrors) > 10) {
                    $errorList .= "<li>...dan " . (count($rowErrors) - 10) . " error lainnya.</li>";
                }
                $errorList .= "</ul>";

                return back()->with('error_details', "<strong>Import Setup Jadwal gagal:</strong>" . $errorList)
                             ->with('error', 'Import Setup Jadwal gagal. Silakan periksa detail error di halaman.');
            }

            if ($updatedCount === 0) {
                \Illuminate\Support\Facades\DB::rollBack();
                return back()->with('error', 'Tidak ada baris yang diisi tanggalnya. Silakan isi tanggal pada sel kuning/hijau terlebih dahulu.');
            }

            \Illuminate\Support\Facades\DB::commit();
            $skipMsg = $skippedCount > 0 ? " ({$skippedCount} baris kosong dilewati)" : '';
            return back()->with('success', "Berhasil! {$updatedCount} part berhasil di-setup jadwalnya dan dikirim ke proses produksi.{$skipMsg}");

        } catch (\Exception $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            return back()->with('error', 'Gagal memproses file Excel: ' . $e->getMessage());
        }
    }

    private function parseExcelDate($raw)
    {
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }

        try {
            if (is_numeric($raw)) {
                return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($raw)->format('Y-m-d');
            }
            return \Carbon\Carbon::parse(trim((string) $raw))->format('Y-m-d');
        } catch (\Exception $e) {
            return false;
        }
    }
}
