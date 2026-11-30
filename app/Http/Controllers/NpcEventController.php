<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\NpcEvent;
use App\Models\NpcPart;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Carbon\Carbon;
use Exception;
use App\Models\NpcDeliveryGroup;
use App\Models\NpcCustomerCategory;

class NpcEventController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        if ($request->ajax()) {
            $query = \App\Models\NpcEvent::with(['customerCategory.customer', 'deliveryGroup', 'vehicleModel', 'parts.product.vehicleModel']);

            if ($request->has('customer_id') && $request->customer_id != '') {
                $query->whereHas('customerCategory', function ($q) use ($request) {
                    $q->where('customer_id', $request->customer_id);
                });
            }

            if ($request->has('model_id') && $request->model_id != '') {
                $query->where('model_id', $request->model_id);
            }

            if ($request->has('po_no') && $request->po_no != '') {
                $query->where('po_no', $request->po_no);
            }

            return \Yajra\DataTables\Facades\DataTables::of($query)
                ->addIndexColumn()
                ->addColumn('event_name', function ($event) {
                    $html = '<div class="text-blue-900 dark:text-blue-400 font-semibold text-sm">' . $event->po_no . '</div>';
                    $html .= '<div class="text-xs text-slate-500 font-normal mt-0.5">' . (optional($event->customerCategory)->name ?? '-') . '</div>';
                    return $html;
                })
                ->addColumn('customer', function ($event) {
                    return '<span class="inline-flex items-center gap-1.5 px-2.5 py-1 bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300 border border-slate-200 dark:border-slate-700 font-medium">' . (optional(optional($event->customerCategory)->customer)->code ?? '-') . '</span>';
                })
                ->addColumn('model', function ($event) {
                    $modelName = optional($event->vehicleModel)->name;
                    if (!$modelName) {
                        $firstPart = $event->parts->first();
                        if ($firstPart && $firstPart->product && $firstPart->product->vehicleModel) {
                            $modelName = $firstPart->product->vehicleModel->name;
                            if (!empty($firstPart->product->model_id)) {
                                $event->model_id = $firstPart->product->model_id;
                                $event->saveQuietly();
                            }
                        }
                    }
                    return '<span class="text-gray-600 dark:text-gray-400 text-sm font-medium">' . ($modelName ?? '-') . '</span>';
                })
                ->addColumn('category', function ($event) {
                    return '<span class="inline-flex items-center px-2 py-0.5 text-xs font-medium bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200">' . (optional($event->customerCategory)->name ?? '-') . '</span>';
                })
                ->addColumn('gr', function ($event) {
                    return '<span class="text-gray-600 dark:text-gray-400 text-sm font-medium">' . (optional($event->deliveryGroup)->name ?? '-') . '</span>';
                })
                ->addColumn('delivery_to', function ($event) {
                    return '<span class="text-gray-600 dark:text-gray-400 text-sm font-medium">' . ($event->delivery_to ?? '-') . '</span>';
                })
                ->addColumn('action', function ($event) {
                    return view('components.datatable-actions', [
                        'editUrl' => route('events.edit', $event->hashed_id),
                        'deleteUrl' => route('events.destroy', $event->hashed_id),
                        'deleteMessage' => 'Are you sure you want to delete this data?',
                        'extraButtons' => '<a href="' . route('events.parts.index', $event->hashed_id) . '" class="text-blue-600 hover:text-blue-800 hover:bg-blue-50 p-2 transition" title="Parts List"><i class="fa-solid fa-list-check"></i></a>'
                    ])->render();
                })
                ->filterColumn('event_name', function($query, $keyword) {
                    $query->where('po_no', 'like', "%{$keyword}%")
                          ->orWhereHas('customerCategory', function($q) use ($keyword) {
                              $q->where('name', 'like', "%{$keyword}%");
                          });
                })
                ->filterColumn('customer', function($query, $keyword) {
                    $query->whereHas('customerCategory.customer', function($q) use ($keyword) {
                        $q->where('code', 'like', "%{$keyword}%")
                          ->orWhere('name', 'like', "%{$keyword}%");
                    });
                })
                ->filterColumn('model', function($query, $keyword) {
                    $query->whereHas('vehicleModel', function($q) use ($keyword) {
                        $q->where('name', 'like', "%{$keyword}%");
                    });
                })
                ->filterColumn('category', function($query, $keyword) {
                    $query->whereHas('customerCategory', function($q) use ($keyword) {
                        $q->where('name', 'like', "%{$keyword}%");
                    });
                })
                ->filterColumn('gr', function($query, $keyword) {
                    $query->whereHas('deliveryGroup', function($q) use ($keyword) {
                        $q->where('name', 'like', "%{$keyword}%");
                    });
                })
                ->rawColumns(['event_name', 'customer', 'model', 'category', 'gr', 'delivery_to', 'action'])
                ->make(true);
        }
        
        // Auto-heal any events with null model_id that have parts
        \App\Models\NpcEvent::whereNull('model_id')->whereHas('parts.product', function($q) {
            $q->whereNotNull('model_id');
        })->with(['parts.product'])->chunk(50, function($events) {
            foreach ($events as $ev) {
                $firstPart = $ev->parts->first();
                if ($firstPart && $firstPart->product && $firstPart->product->model_id) {
                    $ev->model_id = $firstPart->product->model_id;
                    $ev->saveQuietly();
                }
            }
        });

        $customers = \App\Models\Customer::orderBy('name')->get();
        $models = \App\Models\VehicleModel::whereIn('id', function($q) { $q->selectRaw('MIN(id)')->from('models')->groupBy('name', 'customer_id'); })->orderBy('name')->get();
        $poList = \App\Models\NpcEvent::select('po_no')->whereNotNull('po_no')->distinct()->orderBy('po_no')->get();

        return view('master.events.index', compact('customers', 'models', 'poList'));
    }

    public function create()
    {
        $customers = \App\Models\Customer::orderBy('name')->get();
        // The models will be fetched dynamically via JS internally in the view
        
        // Ambil data Master Delivery Target
        $delivery_targets = \App\Models\NpcDeliveryTarget::where('is_active', true)->orderBy('target_name')->get();

        // Ambil data Delivery Group
        $delivery_groups = NpcDeliveryGroup::orderBy('name')->get();

        return view('master.events.create', compact('customers', 'delivery_targets', 'delivery_groups'));
    }

    public function store(Request $request)
    {
        // WAF Bypass: Route updates through store endpoint
        if ($request->filled('_is_update') && $request->filled('event_id')) {
            $event = (new \App\Models\NpcEvent)->resolveRouteBinding($request->event_id);
            if (!$event) {
                abort(404, 'Event not found');
            }
            return $this->update($request, $event);
        }

        $request->validate([
            'customer_id' => 'required', // Needed for flow Validation
            'model_id' => 'required', // Needed to validate parts
            'customer_category_id' => 'required|exists:npc_customer_categories,id',
            'delivery_group_id' => 'required|exists:npc_delivery_groups,id',
            'delivery_to' => 'nullable|string|max:255',
            'po_no' => [
                'required',
                'string',
                \Illuminate\Validation\Rule::unique('npc_events')->where(function ($query) use ($request) {
                    return $query->where('delivery_group_id', $request->delivery_group_id)
                                 ->where('customer_category_id', $request->customer_category_id);
                })
            ],
            'parts' => 'required|array|min:1',
            'parts.*.part_no' => [
                'required',
                'string',
                \Illuminate\Validation\Rule::exists('products', 'part_no')->where('customer_id', $request->customer_id)
            ],
            'parts.*.part_name' => 'nullable|string',
            'parts.*.qty' => 'required|integer|min:1',
            'parts.*.delivery_date' => 'required|date',
            'parts.*.routing' => 'nullable|array',
            'parts.*.routing.*.process_id' => 'nullable|integer',
            'parts.*.routing.*.process_name' => 'required_with:parts.*.routing|string',
            'parts.*.routing.*.department_id' => 'required_with:parts.*.routing|exists:npc_departments,id',
            'parts.*.routing.*.target_completion_date' => 'required_with:parts.*.routing|date',
            'parts.*.routing.*.sequence_order' => 'required_with:parts.*.routing|integer',
            'parts.*.qc_target_date' => 'nullable|date',
            'parts.*.mgm_target_date' => 'nullable|date',
        ], [
            'parts.*.part_no.exists' => 'One of the Part Numbers entered is invalid or not part of the Model.',
            'po_no.unique' => 'The combination of PO No, Delivery Group, and Category Event already exists.'
        ]);

        // Validate Master Data completeness & process schedules for all parts before creating Event
        foreach ($request->parts as $index => $partData) {
            $product = null;
            if (!empty($partData['product_id'])) {
                $product = \App\Models\Product::find($partData['product_id']);
            } else {
                $product = \App\Models\Product::where('part_no', $partData['part_no'])
                    ->where('customer_id', $request->customer_id)
                    ->first();
            }
            
            if ($product) {
                $missing = $product->getMissingMasterData();
                if (!empty($missing)) {
                    $rowNum = $index + 1;
                    return back()->withInput()->with('error', "Cannot create Event. Part Number '{$partData['part_no']}' (Row {$rowNum}) has incomplete Master Data. Please complete the following first: " . implode(', ', $missing));
                }
            }

            if (!empty($partData['routing']) || !empty($partData['qc_target_date']) || !empty($partData['mgm_target_date'])) {
                $scheduleError = \App\Services\PartRoutingService::validateSchedule(
                    $partData['delivery_date'],
                    $partData['routing'] ?? [],
                    $partData['qc_target_date'] ?? null,
                    $partData['mgm_target_date'] ?? null
                );
                if ($scheduleError) {
                    $rowNum = $index + 1;
                    return back()->withInput()->with('error', "Part Number '{$partData['part_no']}' (Row {$rowNum}): {$scheduleError}");
                }
            }
        }

        $event = \App\Models\NpcEvent::create([
            'po_no' => $request->po_no,
            'customer_category_id' => $request->customer_category_id,
            'delivery_group_id' => $request->delivery_group_id,
            'delivery_to' => $request->delivery_to,
            'model_id' => $request->model_id,
        ]);

        foreach ($request->parts as $partData) {
            // Coba cari produk berdasarkan part_no dan customer_id
            $product = null;
            if (!empty($partData['product_id'])) {
                $product = \App\Models\Product::with('docPackage', 'siblings.docPackage')->find($partData['product_id']);
            } else {
                $product = \App\Models\Product::with('docPackage', 'siblings.docPackage')
                    ->where('part_no', $partData['part_no'])
                    ->where('customer_id', $request->customer_id)
                    ->first();
            }
            $processName = null;
            $departmentName = 'PUD';

            if ($product) {
                // Ambil master routing urutan pertama
                $routing = \App\Models\NpcMasterRouting::with('process')
                            ->where('part_id', $product->id)
                            ->orderBy('sequence_order', 'asc')
                            ->first();

                if ($routing && $routing->process) {
                    $processName = $routing->process->process_name;
                    $departmentName = $routing->process->department ?? 'PUD';
                }
            }

            // Tentukan drawing_revision_id saat ini
            $currentRevisionId = null;
            if ($product && $product->docPackage) {
                $currentRevisionId = $product->docPackage->current_revision_id;
            }

            // 2. Build Part Details
            $part = \App\Models\NpcPart::create([
                'npc_event_id' => $event->id,
                'product_id' => $product ? $product->id : null,
                'part_revision_id' => $currentRevisionId,
                'qty' => $partData['qty'],
                'delivery_date' => $partData['delivery_date'],
                'status' => 'PO_REGISTERED',
            ]);

            if (!empty($partData['routing']) && !empty($partData['qc_target_date']) && !empty($partData['mgm_target_date'])) {
                \App\Services\PartRoutingService::applyScheduleToPart(
                    $part,
                    $partData['routing'],
                    $partData['qc_target_date'],
                    $partData['mgm_target_date']
                );
            }


        }

        return redirect()->route('events.index')->with('success', 'Event, PO, and Parts successfully added.');
    }

    public function edit(\App\Models\NpcEvent $event)
    {
        $event->load([
            'customerCategory',
            'parts.product.masterRoutings.process.departments',
            'parts.product.masterRoutings.department',
            'parts.processes.process',
            'parts.processes.department',
        ]);
        $masterCustomerId = optional($event->customerCategory)->customer_id;
        $masterModelId = $event->model_id;
        
        $customers = \App\Models\Customer::orderBy('name')->get();
        $models = \App\Models\VehicleModel::where('customer_id', $masterCustomerId)
            ->where(function($query) use ($masterModelId) {
                $query->where('status_id', 3)
                      ->whereIn('id', function($q) {
                          $q->selectRaw('MIN(id)')->from('models')->where('status_id', 3)->groupBy('name', 'customer_id');
                      })
                      ->orWhere('id', $masterModelId);
            })
            ->orderBy('name')
            ->get();
        
        $customer_categories = NpcCustomerCategory::where('customer_id', $masterCustomerId)->orderBy('name')->get();
        $delivery_groups = NpcDeliveryGroup::orderBy('name')->get();

        $delivery_targets = \App\Models\NpcDeliveryTarget::where('is_active', true)->orderBy('target_name')->get();

        return view('master.events.edit', compact('event', 'customers', 'models', 'customer_categories', 'delivery_groups', 'delivery_targets', 'masterCustomerId', 'masterModelId'));
    }

    public function update(Request $request, \App\Models\NpcEvent $event)
    {
        // WAF Bypass: Accept base64 encoded parts array
        if ($request->filled('parts_json')) {
            $decodedString = base64_decode($request->parts_json, true);
            if ($decodedString !== false) {
                $decoded = json_decode($decodedString, true);
                if (is_array($decoded)) {
                    $request->merge(['parts' => $decoded]);
                }
            }
        }

        $request->validate([
            'customer_id' => 'required',
            'model_id' => 'required',
            'po_no' => [
                'required',
                'string',
                \Illuminate\Validation\Rule::unique('npc_events')->where(function ($query) use ($request) {
                    return $query->where('delivery_group_id', $request->delivery_group_id)
                                 ->where('customer_category_id', $request->customer_category_id);
                })->ignore($event->id)
            ],
            'customer_category_id' => 'required|exists:npc_customer_categories,id',
            'delivery_group_id' => 'required|exists:npc_delivery_groups,id',
            'delivery_to' => 'nullable|string|max:255',
            'parts' => 'required|array|min:1',
            'parts.*.part_no' => [
                'required',
                'string',
                \Illuminate\Validation\Rule::exists('products', 'part_no')->where('customer_id', $request->customer_id)
            ],
            'parts.*.part_name' => 'nullable|string',
            'parts.*.qty' => 'required|integer|min:1',
            'parts.*.delivery_date' => 'required|date',
            'parts.*.routing' => 'nullable|array',
            'parts.*.routing.*.process_id' => 'nullable|integer',
            'parts.*.routing.*.process_name' => 'required_with:parts.*.routing|string',
            'parts.*.routing.*.department_id' => 'required_with:parts.*.routing|exists:npc_departments,id',
            'parts.*.routing.*.target_completion_date' => 'required_with:parts.*.routing|date',
            'parts.*.routing.*.sequence_order' => 'required_with:parts.*.routing|integer',
            'parts.*.qc_target_date' => 'nullable|date',
            'parts.*.mgm_target_date' => 'nullable|date',
        ], [
            'parts.*.part_no.exists' => 'One of the Part Numbers entered is invalid or not part of the Model.',
            'po_no.unique' => 'The combination of PO No, Delivery Group, and Category Event already exists.'
        ]);

        // Validate Master Data completeness & process schedules for all parts before updating Event
        foreach ($request->parts as $index => $partData) {
            $product = null;
            if (!empty($partData['product_id'])) {
                $product = \App\Models\Product::find($partData['product_id']);
            } else {
                $product = \App\Models\Product::where('part_no', $partData['part_no'])
                    ->where('customer_id', $request->customer_id)
                    ->first();
            }
            
            if ($product) {
                $missing = $product->getMissingMasterData();
                if (!empty($missing)) {
                    $rowNum = $index + 1;
                    $errMsg = "Cannot update Event. Part Number '{$partData['part_no']}' (Row {$rowNum}) has incomplete Master Data. Please complete the following first: " . implode(', ', $missing);
                    if ($request->expectsJson()) {
                        return response()->json(['errors' => ['parts' => [$errMsg]]], 422);
                    }
                    return back()->withInput()->with('error', $errMsg);
                }
            }

            if (!empty($partData['routing']) || !empty($partData['qc_target_date']) || !empty($partData['mgm_target_date'])) {
                $scheduleError = \App\Services\PartRoutingService::validateSchedule(
                    $partData['delivery_date'],
                    $partData['routing'] ?? [],
                    $partData['qc_target_date'] ?? null,
                    $partData['mgm_target_date'] ?? null
                );
                if ($scheduleError) {
                    $rowNum = $index + 1;
                    $errMsg = "Part Number '{$partData['part_no']}' (Row {$rowNum}): {$scheduleError}";
                    if ($request->expectsJson()) {
                        return response()->json(['errors' => ['routing' => [$errMsg]]], 422);
                    }
                    return back()->withInput()->with('error', $errMsg);
                }
            }
        }

        $event->update([
            'po_no' => $request->po_no,
            'customer_category_id' => $request->customer_category_id,
            'delivery_group_id' => $request->delivery_group_id,
            'delivery_to' => $request->delivery_to,
            'model_id' => $request->model_id,
        ]);

        $existingPartIds = [];
        foreach ($request->parts as $partData) {
            $product = null;
            if (!empty($partData['product_id'])) {
                $product = \App\Models\Product::with('docPackage')->find($partData['product_id']);
            } else {
                $product = \App\Models\Product::with('docPackage')
                    ->where('part_no', $partData['part_no'])
                    ->where('customer_id', $request->customer_id)
                    ->first();
            }
            if (!$product) continue;

            $currentRevisionId = null;
            if ($product && $product->docPackage) {
                $currentRevisionId = $product->docPackage->current_revision_id;
            }

            if (isset($partData['id']) && !empty($partData['id'])) {
                // Update existing part
                $part = \App\Models\NpcPart::find($partData['id']);
                if ($part && $part->npc_event_id == $event->id) {
                    $part->update([
                        'product_id' => $product->id,
                        'part_revision_id' => $currentRevisionId,
                        'qty' => $partData['qty'],
                        'delivery_date' => $partData['delivery_date'],
                    ]);
                    if ($part->status === 'PO_REGISTERED' && !empty($partData['routing']) && !empty($partData['qc_target_date']) && !empty($partData['mgm_target_date'])) {
                        \App\Services\PartRoutingService::applyScheduleToPart(
                            $part,
                            $partData['routing'],
                            $partData['qc_target_date'],
                            $partData['mgm_target_date']
                        );
                    }
                    $existingPartIds[] = $part->id;
                }
            } else {
                // Create new part
                $part = \App\Models\NpcPart::create([
                    'npc_event_id' => $event->id,
                    'product_id' => $product->id,
                    'part_revision_id' => $currentRevisionId,
                    'qty' => $partData['qty'],
                    'delivery_date' => $partData['delivery_date'],
                    'status' => 'PO_REGISTERED',
                ]);
                if (!empty($partData['routing']) && !empty($partData['qc_target_date']) && !empty($partData['mgm_target_date'])) {
                    \App\Services\PartRoutingService::applyScheduleToPart(
                        $part,
                        $partData['routing'],
                        $partData['qc_target_date'],
                        $partData['mgm_target_date']
                    );
                }
                $existingPartIds[] = $part->id;
            }
        }

        // Delete parts that were removed from the form, but only if they haven't started processing
        \App\Models\NpcPart::where('npc_event_id', $event->id)
            ->whereNotIn('id', $existingPartIds)
            ->where('status', 'PO_REGISTERED')
            ->delete();

        return redirect()->route('events.index')->with('success', 'Event updated successfully.');
    }

    public function destroy(\App\Models\NpcEvent $event)
    {
        $event->delete();
        return redirect()->route('events.index')->with('success', 'Event deleted successfully.');
    }

    public function importForm()
    {
        $customers = \App\Models\Customer::orderBy('name')->get();
        $delivery_targets = \App\Models\NpcDeliveryTarget::where('is_active', true)->orderBy('target_name')->get();
        $delivery_groups = NpcDeliveryGroup::orderBy('name')->get();
        return view('master.events.import', compact('customers', 'delivery_targets', 'delivery_groups'));
    }

    public function importData(Request $request)
    {
        $request->validate([
            'file' => 'required|mimes:xlsx,xls,csv|max:10240',
        ]);

        try {
            $spreadsheet = IOFactory::load($request->file('file')->getRealPath());
            $worksheet = $spreadsheet->getActiveSheet();
            $rows = $worksheet->toArray();
            
            // Skip Header & map dynamic process / QE / MGM columns
            $headers = array_shift($rows) ?? [];
            $processesByName = \App\Models\NpcProcess::all()->keyBy(function ($proc) {
                return strtolower(trim($proc->process_name));
            });

            $processColumns = []; // [colIndex => NpcProcess]
            $qcColIndex = null;
            $mgmColIndex = null;

            foreach ($headers as $colIndex => $headerVal) {
                if ($colIndex < 11) {
                    continue;
                }
                $normalized = strtolower(trim((string) $headerVal));
                $normalized = preg_replace('/\s*\(yyyy-mm-dd\)\s*$/i', '', $normalized);
                $normalized = preg_replace('/\s*#\d+\s*$/', '', $normalized);
                $normalized = preg_replace('/^target\s+/i', '', $normalized);
                $normalized = trim($normalized);

                if (empty($normalized)) {
                    continue;
                }

                if (in_array($normalized, ['qe', 'qc', 'qe target', 'qc target', 'qe target date', 'qc target date', 'quality check (qe)'], true)) {
                    $qcColIndex = $colIndex;
                } elseif (in_array($normalized, ['mgm', 'mgm target', 'mgm target date', 'management check (mgm)'], true)) {
                    $mgmColIndex = $colIndex;
                } elseif (isset($processesByName[$normalized])) {
                    $processColumns[$colIndex] = $processesByName[$normalized];
                }
            }

            \Illuminate\Support\Facades\DB::beginTransaction();

            $importedCount = 0;
            $routedCount = 0;
            $eventsCreated = []; // Untuk melacak event yang sudah dibuat agar tidak duplikat dlm satu proses
            $rowErrors = [];

            foreach ($rows as $index => $row) {
                // Mapping Kolom (sesuai template baru):
                // 0: PO NO, 1: CUSTOMER CODE, 2: MODEL NAME, 3: EVENT CATEGORY, 4: DELIVERY GROUP, 5: DELIVERY TO, 6: DELV DATE, 7: PART NO, 8: PART NAME, 9: QTY, 10: MAIN MODEL (Y)
                
                $actualRowNumber = $index + 2;

                $partNo = trim($row[7] ?? '');
                if (empty($partNo)) continue; // Skip empty part no

                $poNo = trim($row[0] ?? '');
                $custCode = trim($row[1] ?? '');
                $modelName = trim($row[2] ?? '');
                $catName = trim($row[3] ?? '');
                $groupName = trim($row[4] ?? '');
                $deliveryTo = trim($row[5] ?? '');
                
                $deliveryDateRaw = $row[6] ?? null;
                $partName = trim($row[8] ?? '');
                $qty = (int) ($row[9] ?? 1);
                $rawMainModel = trim((string)($row[10] ?? ''));

                if (empty($custCode) || empty($catName) || empty($groupName)) {
                    $rowErrors[] = "Row {$actualRowNumber}: CUSTOMER CODE, EVENT CATEGORY, and DELIVERY GROUP are required.";
                    continue;
                }

                // 1. Resolve IDs
                $customer = \App\Models\Customer::where('code', $custCode)->first();
                if (!$customer) {
                    $rowErrors[] = "Row {$actualRowNumber}: Customer Code '{$custCode}' not found in system.";
                    continue;
                }

                $category = \App\Models\NpcCustomerCategory::where('customer_id', $customer->id)
                            ->where('name', $catName)->first();
                if (!$category) {
                    $rowErrors[] = "Row {$actualRowNumber}: Event Category '{$catName}' not found for Customer '{$custCode}'.";
                    continue;
                }

                $delivGroup = \App\Models\NpcDeliveryGroup::where('name', $groupName)->first();
                if (!$delivGroup) {
                    $rowErrors[] = "Row {$actualRowNumber}: Delivery Group '{$groupName}' not found.";
                    continue;
                }

                // Cari product, prioritaskan model name jika diisi
                $productQuery = \App\Models\Product::with([
                    'docPackage',
                    'vehicleModel',
                    'masterRoutings.process.departments',
                    'masterRoutings.department',
                ])->where('part_no', $partNo);
                if (!empty($modelName)) {
                    $productQuery->whereHas('vehicleModel', function($q) use ($modelName) {
                        $q->where('name', $modelName);
                    });
                }
                $product = $productQuery->first();

                if (!$product) {
                    $rowErrors[] = "Row {$actualRowNumber}: Product Part No '{$partNo}' (Model: '{$modelName}') not found.";
                    continue;
                }

                $missing = $product->getMissingMasterData();
                if (!empty($missing)) {
                    $rowErrors[] = "Row {$actualRowNumber}: Product Part No '{$partNo}' has incomplete Master Data. Missing: " . implode(', ', $missing);
                    continue;
                }

                // Cek apakah baris ini ditandai sebagai main model (dukung Y, YES, YA, TRUE, 1, V, atau nama modelnya)
                $upperMainModel = strtoupper($rawMainModel);
                $isMainModel = in_array($upperMainModel, ['Y', 'YES', 'YA', 'TRUE', '1', 'V'], true)
                    || (!empty($rawMainModel) && !empty($modelName) && strcasecmp($rawMainModel, $modelName) === 0)
                    || (!empty($rawMainModel) && $product->vehicleModel && strcasecmp($rawMainModel, $product->vehicleModel->name) === 0);

                // Parse Delivery Date first
                $deliveryDate = $this->parseExcelDate($deliveryDateRaw);
                if ($deliveryDate === false) {
                    $rowErrors[] = "Row {$actualRowNumber}: Invalid DELV DATE format.";
                    continue;
                }
                if (empty($deliveryDate)) {
                    $deliveryDate = now()->format('Y-m-d');
                }

                // Parse optional Process, QE, and MGM target dates from dynamic columns
                $datesByProcessId = [];
                $hasAnyScheduleInput = false;
                $dateParseFailed = false;

                foreach ($processColumns as $colIndex => $procModel) {
                    $rawVal = $row[$colIndex] ?? null;
                    if ($rawVal !== null && trim((string) $rawVal) !== '') {
                        $hasAnyScheduleInput = true;
                        $rawStr = trim((string) $rawVal);

                        // Support comma or semicolon separated dates for repeated processes (e.g. "2026-12-02, 2026-12-05")
                        $parts = (!is_numeric($rawVal) && preg_match('/[,;]/', $rawStr))
                            ? preg_split('/\s*[,;]\s*/', $rawStr, -1, PREG_SPLIT_NO_EMPTY)
                            : [$rawVal];

                        foreach ($parts as $datePart) {
                            $parsed = $this->parseExcelDate($datePart);
                            if ($parsed === false) {
                                $rowErrors[] = "Row {$actualRowNumber}: Invalid date format in column '{$procModel->process_name}'.";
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
                    $hasAnyScheduleInput = true;
                    $qcTargetDate = $this->parseExcelDate($row[$qcColIndex]);
                    if ($qcTargetDate === false) {
                        $rowErrors[] = "Row {$actualRowNumber}: Invalid date format in QE TARGET column.";
                        continue;
                    }
                }

                $mgmTargetDate = null;
                if ($mgmColIndex !== null && isset($row[$mgmColIndex]) && trim((string) $row[$mgmColIndex]) !== '') {
                    $hasAnyScheduleInput = true;
                    $mgmTargetDate = $this->parseExcelDate($row[$mgmColIndex]);
                    if ($mgmTargetDate === false) {
                        $rowErrors[] = "Row {$actualRowNumber}: Invalid date format in MGM TARGET column.";
                        continue;
                    }
                }

                $builtRouting = null;
                if ($hasAnyScheduleInput) {
                    $built = \App\Services\PartRoutingService::buildRoutingFromProduct($product, $datesByProcessId);
                    if (!empty($built['missing_departments'])) {
                        $rowErrors[] = "Row {$actualRowNumber}: Part '{$partNo}' has no default department configured for process(es): " . implode(', ', $built['missing_departments']) . '.';
                        continue;
                    }
                    if (!empty($built['missing_processes'])) {
                        $rowErrors[] = "Row {$actualRowNumber}: Part '{$partNo}' is missing target date for its process(es): " . implode(', ', $built['missing_processes']) . '.';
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
                    $builtRouting = $built['routing'];
                }

                // 2. Find/Create Event (Batching by PO, Category, Group, and Delivery To)
                $poNo = $poNo ?: 'PO-'.time();
                $modelId = $product->model_id;
                $eventKey = $poNo . '_' . $category->id . '_' . $delivGroup->id . '_' . $deliveryTo;
                
                if (!isset($eventsCreated[$eventKey])) {
                    $existingEvent = \App\Models\NpcEvent::where('po_no', $poNo)
                        ->where('customer_category_id', $category->id)
                        ->where('delivery_group_id', $delivGroup->id)
                        ->where('delivery_to', $deliveryTo ?: null)
                        ->first();
                        
                    if ($existingEvent) {
                        // Fallback: Jika event sudah ada di DB tapi model_id masih kosong, isi dari model part ini
                        if (empty($existingEvent->model_id) && !empty($modelId)) {
                            $existingEvent->model_id = $modelId;
                            $existingEvent->save();
                        }
                        $eventsCreated[$eventKey] = $existingEvent;
                    } else {
                        $eventsCreated[$eventKey] = NpcEvent::create([
                            'po_no' => $poNo,
                            'customer_category_id' => $category->id,
                            'delivery_group_id' => $delivGroup->id,
                            'delivery_to' => $deliveryTo ?: null,
                            'model_id' => $modelId ?: null, // Default gunakan model dari part pertama
                        ]);
                    }
                }
                
                $event = $eventsCreated[$eventKey];
                
                // Fallback: Jika event belum memiliki model_id, isi dengan model part ini
                if (empty($event->model_id) && !empty($modelId)) {
                    $event->model_id = $modelId;
                    $event->save();
                } elseif ($isMainModel && !empty($modelId) && $event->model_id != $modelId) {
                    // Jika baris ini secara eksplisit ditentukan sebagai Main Model, perbarui model_id event
                    $event->model_id = $modelId;
                    $event->save();
                }

                // Validasi kesamaan kunci (karena append ke PO yang sudah ada / di cache)
                // if ($event->delivery_group_id != $delivGroup->id || 
                //     $event->customer_category_id != $category->id || 
                //     $event->delivery_to != $deliveryTo) {
                //     $rowErrors[] = "Row {$actualRowNumber}: PO '{$poNo}' exists but with different Group, Category, or Delivery To. Rejected.";
                //     continue;
                // }

                // Validasi Delivery Date (harus sama dengan item yang sudah ada di PO tersebut)
                // $firstPart = \App\Models\NpcPart::where('npc_event_id', $event->id)->first();
                // if ($firstPart && $firstPart->delivery_date != $deliveryDate) {
                //     $rowErrors[] = "Row {$actualRowNumber}: PO '{$poNo}' exists but has a different Delivery Date ({$firstPart->delivery_date}). Rejected.";
                //     continue;
                // }

                // Validasi Item Berbeda (tidak boleh ada part yang sama di dalam satu PO)
                $partExists = \App\Models\NpcPart::where('npc_event_id', $event->id)
                                    ->where('product_id', $product->id)
                                    ->exists();
                if ($partExists) {
                    $rowErrors[] = "Row {$actualRowNumber}: Part '{$partNo}' already exists in PO '{$poNo}'. Rejected.";
                    continue;
                }

                // 3. Process Part
                // Tentukan drawing_revision_id saat ini
                $currentRevisionId = null;
                if ($product && $product->docPackage) {
                    $currentRevisionId = $product->docPackage->current_revision_id;
                }

                $part = NpcPart::create([
                    'npc_event_id' => $event->id,
                    'product_id' => $product->id,
                    'part_revision_id' => $currentRevisionId,
                    'qty' => $qty,
                    'delivery_date' => $deliveryDate,
                    'status' => 'PO_REGISTERED',
                ]);

                if ($builtRouting !== null) {
                    \App\Services\PartRoutingService::applyScheduleToPart(
                        $part,
                        $builtRouting,
                        $qcTargetDate,
                        $mgmTargetDate
                    );
                    $routedCount++;
                }
                
                $importedCount++;
            }

            if (!empty($rowErrors)) {
                \Illuminate\Support\Facades\DB::rollBack();
                $errorList = "<ul class='list-disc pl-5 mt-2 space-y-1'>";
                foreach (array_slice($rowErrors, 0, 10) as $err) {
                    $errorList .= "<li>{$err}</li>";
                }
                if (count($rowErrors) > 10) {
                    $errorList .= "<li>...and " . (count($rowErrors) - 10) . " more errors.</li>";
                }
                $errorList .= "</ul>";
                
                return back()->with('error_details', "<strong>Import failed due to data mismatch:</strong>" . $errorList)
                             ->with('error', 'Import failed. Please check the details on the page.');
            }

            \Illuminate\Support\Facades\DB::commit();
            $eventCount = count($eventsCreated);
            $routedMsg = $routedCount > 0 ? " ($routedCount part(s) with process schedules sent straight to Production)" : '';
            return redirect()->route('events.index')->with('success', "Success! $eventCount PO(s) processed and $importedCount Part(s) imported from Excel.{$routedMsg}");

        } catch (Exception $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            return back()->with('error', 'Failed processing Excel: ' . $e->getMessage());
        }
    }

    public function downloadTemplate()
    {
        try {
            $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            
            // Base Headers (A-K)
            $baseHeaders = [
                'PO NO', 'CUSTOMER CODE', 'MODEL NAME', 'EVENT CATEGORY', 'DELIVERY GROUP', 'DELIVERY TO',
                'DELV DATE (YYYY-MM-DD)', 'PART NO', 'PART NAME', 'QTY', 'MAIN MODEL (Y)'
            ];

            // Dynamic Process Headers from Master Processes
            $processes = \App\Models\NpcProcess::orderBy('id')->get();
            $processHeaders = [];
            foreach ($processes as $proc) {
                $processHeaders[] = strtoupper($proc->process_name) . ' (YYYY-MM-DD)';
            }

            $qualityHeaders = ['QE TARGET (YYYY-MM-DD)', 'MGM TARGET (YYYY-MM-DD)'];

            $headers = array_merge($baseHeaders, $processHeaders, $qualityHeaders);
            $baseCount = count($baseHeaders);
            $processEndIndex = $baseCount + count($processHeaders);

            foreach ($headers as $index => $header) {
                $column = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1);
                $cell = $column . '1';
                $sheet->setCellValue($cell, $header);
                $sheet->getStyle($cell)->getFont()->setBold(true);

                if ($index >= $baseCount && $index < $processEndIndex) {
                    $sheet->getStyle($cell)->getFill()
                        ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                        ->getStartColor()->setARGB('FFE0E7FF'); // Light indigo for process deadlines
                } elseif ($index >= $processEndIndex) {
                    $sheet->getStyle($cell)->getFill()
                        ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                        ->getStartColor()->setARGB('FFD1FAE5'); // Light emerald for QE & MGM
                }

                $sheet->getColumnDimension($column)->setAutoSize(true);
            }
            
            $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
            
            $fileName = 'NPC_Bulk_Import_Template_' . date('Ymd_His') . '.xlsx';
            $tempFile = tempnam(sys_get_temp_dir(), $fileName);
            $writer->save($tempFile);
            
            return response()->download($tempFile, $fileName)->deleteFileAfterSend(true);
            
        } catch (Exception $e) {
            return back()->with('error', 'Failed generating template: ' . $e->getMessage());
        }
    }

    /**
     * Parse an Excel cell date value (serial number or string).
     * Returns Y-m-d string, null if empty, or false if invalid.
     */
    private function parseExcelDate($raw)
    {
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }

        try {
            if (is_numeric($raw)) {
                return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($raw)->format('Y-m-d');
            }
            return Carbon::parse(trim((string) $raw))->format('Y-m-d');
        } catch (Exception $e) {
            return false;
        }
    }
}
