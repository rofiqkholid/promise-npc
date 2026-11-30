@extends('layouts.app')

@section('title', 'Add Part')
@section('page_title', 'Master Data / Event / Add Part')

@section('content')
<div class="max-w-4xl mx-auto">
    <div class="bg-white dark:bg-gray-800 shadow-sm border border-gray-200 dark:border-gray-700 overflow-hidden">
        <div class="px-4 py-2 border-b border-gray-200 dark:border-gray-700 bg-gray-50/50 dark:bg-gray-800/50 flex justify-between items-center">
            <h2 class="text-lg font-semibold text-gray-800 dark:text-white flex items-center gap-2">
                <i class="fa-solid fa-cube text-blue-500"></i> Form Add Part Output
            </h2>
            <span class="text-sm font-medium bg-blue-100 text-blue-800 py-1 px-3">{{ optional($event->customerCategory)->name ?? 'Event' }}</span>
        </div>

        <form action="{{ route('events.parts.store', $event->hashed_id) }}" method="POST" class="p-6 space-y-6">
            @csrf
            
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <!-- Search Data -->
                <div class="col-span-1 md:col-span-2 space-y-1 relative">
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                        Search Part No / Name of DB Drawing (Optional)
                    </label>
                    <div class="relative">
                        <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-gray-400">
                            <i class="fa-solid fa-search text-xs"></i>
                        </div>
                        <input type="text" id="part_search" autocomplete="off"
                            class="w-full border-gray-300 dark:border-gray-600 shadow-sm focus:border-blue-500 focus:ring-blue-500 sm:text-sm dark:bg-gray-700 dark:text-white"
                            style="padding-left: 2.5rem;"
                            placeholder="Type Part No or Part Name to search...">
                        
                        <!-- Search Results Dropdown -->
                        <div id="search_results" class="hidden absolute z-30 w-full mt-1 bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 shadow-lg max-h-60 overflow-y-auto">
                            <!-- Items go here -->
                        </div>
                    </div>
                    <p class="text-xs text-gray-500 italic mt-1">*If part is not found, type manually in the field below.</p>
                </div>

                <div class="space-y-1">
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                        PO No
                    </label>
                    <input type="text" name="po_no" value="{{ $event->po_no }}" readonly
                        class="w-full border-gray-300 dark:border-gray-600 shadow-sm sm:text-sm dark:bg-gray-800 dark:text-gray-400 bg-gray-100 text-gray-500 cursor-not-allowed focus:ring-0 focus:border-gray-300">
                </div>

                <div class="space-y-1">
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                        Part No <span class="text-red-500">*</span>
                    </label>
                    <input type="text" id="part_no_input" name="part_no" required value="{{ old('part_no') }}" readonly
                        class="w-full border-gray-300 dark:border-gray-600 shadow-sm sm:text-sm dark:bg-gray-800 dark:text-gray-400 bg-gray-100 text-gray-500 cursor-not-allowed focus:ring-0 focus:border-gray-300"
                        placeholder="Select from search above...">
                    @error('part_no') <span class="text-xs text-red-500">{{ $message }}</span> @enderror
                    <input type="hidden" id="product_id_input" name="product_id">
                </div>

                <div class="space-y-1">
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                        Part Name <span class="text-red-500">*</span>
                    </label>
                    <input type="text" id="part_name_input" name="part_name" required value="{{ old('part_name') }}" readonly
                        class="w-full border-gray-300 dark:border-gray-600 shadow-sm sm:text-sm dark:bg-gray-800 dark:text-gray-400 bg-gray-100 text-gray-500 cursor-not-allowed focus:ring-0 focus:border-gray-300"
                        placeholder="Auto-filled from search...">
                    @error('part_name') <span class="text-xs text-red-500">{{ $message }}</span> @enderror
                </div>

                <div class="space-y-1">
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                        Qty <span class="text-red-500">*</span>
                    </label>
                    <input type="number" name="qty" required min="1" value="{{ old('qty', 1) }}"
                        class="w-full border-gray-300 dark:border-gray-600 shadow-sm focus:border-blue-500 focus:ring-blue-500 sm:text-sm dark:bg-gray-700 dark:text-white"
                        placeholder="Jumlah order">
                </div>

                <div class="space-y-1">
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                        Delivery Date <span class="text-red-500">*</span>
                    </label>
                    <input type="date" id="delivery_date_input" name="delivery_date" required value="{{ old('delivery_date') }}"
                        class="w-full border-gray-300 dark:border-gray-600 shadow-sm focus:border-blue-500 focus:ring-blue-500 sm:text-sm dark:bg-gray-700 dark:text-white">
                </div>

                <div id="part_schedule_container" class="col-span-1 md:col-span-2 pt-4 border-t border-gray-200 dark:border-gray-700">
                    <div class="text-xs font-semibold text-indigo-700 dark:text-indigo-300 uppercase tracking-wider mb-1.5 flex items-center gap-1.5">
                        <i class="fa-solid fa-route"></i> Process &amp; Quality Schedule
                    </div>
                    <div class="text-xs text-gray-500 dark:text-gray-400 italic bg-gray-50 dark:bg-gray-800 border border-dashed border-slate-300 dark:border-gray-600 px-3 py-2.5">
                        Select a <strong>Part Number</strong> above to display its process list, QE target, and MGM target.
                    </div>
                </div>



            </div>

            <div class="pt-4 border-t border-gray-200 dark:border-gray-700 flex justify-end gap-3">
                <a href="{{ route('events.parts.index', $event->hashed_id) }}" class="px-4 py-2 bg-white dark:bg-gray-700 border border-gray-300 dark:border-gray-600 shadow-sm text-[13px] font-medium text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-600 transition">
                    Cancel
                </a>
                <button type="submit" class="px-4 py-2 bg-gradient-to-r from-blue-600 to-cyan-600 text-white shadow-md shadow-blue-500/20 text-[13px] font-medium hover:from-blue-700 hover:to-cyan-700 transition">
                    <i class="fa-solid fa-floppy-disk mr-1"></i> Save Part
                </button>
            </div>
        </form>
    </div>
</div>
@endsection

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', function() {
        const searchInput = document.getElementById('part_search');
        const searchResults = document.getElementById('search_results');
        const partNoInput = document.getElementById('part_no_input');
        const partNameInput = document.getElementById('part_name_input');
        const deliveryDateInput = document.getElementById('delivery_date_input');
        const scheduleContainer = document.getElementById('part_schedule_container');
        const customerId = "{{ optional($event->customerCategory)->customer_id }}";
        
        let debounceTimer;

        function syncScheduleConstraints() {
            if (!scheduleContainer || scheduleContainer.classList.contains('hidden')) return;
            const maxDelv = deliveryDateInput ? deliveryDateInput.value : '';
            const procInputs = scheduleContainer.querySelectorAll('.proc-date-input');
            let minDate = '';
            procInputs.forEach(input => {
                if (minDate) input.setAttribute('min', minDate);
                else input.removeAttribute('min');
                if (maxDelv) input.setAttribute('max', maxDelv);
                else input.removeAttribute('max');
                if (input.value) minDate = input.value;
            });
            const qcInput = scheduleContainer.querySelector('.qc-date-input');
            const mgmInput = scheduleContainer.querySelector('.mgm-date-input');
            if (qcInput) {
                if (minDate) qcInput.setAttribute('min', minDate);
                else qcInput.removeAttribute('min');
                if (maxDelv) qcInput.setAttribute('max', maxDelv);
                else qcInput.removeAttribute('max');
            }
            if (mgmInput) {
                const mgmMin = (qcInput && qcInput.value) ? qcInput.value : minDate;
                if (mgmMin) mgmInput.setAttribute('min', mgmMin);
                else mgmInput.removeAttribute('min');
                if (maxDelv) mgmInput.setAttribute('max', maxDelv);
                else mgmInput.removeAttribute('max');
            }
        }

        function renderSchedule(routings) {
            if (!routings || routings.length === 0) {
                scheduleContainer.innerHTML = '';
                scheduleContainer.classList.add('hidden');
                return;
            }
            let rowsHtml = '';
            routings.forEach((r, rIdx) => {
                rowsHtml += `
                    <div class="grid grid-cols-12 gap-2 items-center py-1.5 border-b border-slate-100 dark:border-gray-700/60 last:border-0">
                        <div class="col-span-1 text-xs font-semibold text-gray-500 dark:text-gray-400">${rIdx + 1}</div>
                        <div class="col-span-5 text-xs font-medium text-gray-800 dark:text-gray-200">
                            ${r.process_name}
                            <input type="hidden" name="routing[${rIdx}][process_id]" value="${r.process_id || ''}">
                            <input type="hidden" name="routing[${rIdx}][process_name]" value="${r.process_name}">
                            <input type="hidden" name="routing[${rIdx}][department_id]" value="${r.department_id || ''}">
                            <input type="hidden" name="routing[${rIdx}][sequence_order]" value="${r.sequence_order || (rIdx + 1)}">
                        </div>
                        <div class="col-span-3">
                            <span class="inline-flex items-center px-2 py-0.5 text-[11px] font-semibold bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200 border border-gray-200 dark:border-gray-600">${r.department_name || '-'}</span>
                        </div>
                        <div class="col-span-3">
                            <input type="date" name="routing[${rIdx}][target_completion_date]" required class="proc-date-input w-full text-xs border-gray-300 dark:border-gray-600 shadow-sm focus:border-blue-500 focus:ring-blue-500 dark:bg-gray-700 dark:text-white">
                        </div>
                    </div>
                `;
            });
            scheduleContainer.innerHTML = `
                <div class="text-xs font-semibold text-indigo-700 dark:text-indigo-300 uppercase tracking-wider mb-2 flex items-center gap-1.5">
                    <i class="fa-solid fa-route"></i> Process &amp; Quality Schedule
                </div>
                <div class="bg-white dark:bg-gray-800 border border-slate-200 dark:border-gray-700 px-3 py-2 mb-3">
                    <div class="grid grid-cols-12 gap-2 text-[10px] font-bold uppercase text-gray-400 pb-1 border-b border-slate-200 dark:border-gray-700">
                        <div class="col-span-1">#</div>
                        <div class="col-span-5">Process</div>
                        <div class="col-span-3">Dept</div>
                        <div class="col-span-3">Target Date</div>
                    </div>
                    ${rowsHtml}
                </div>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3 bg-emerald-50/50 dark:bg-emerald-900/10 p-3 border border-emerald-200 dark:border-emerald-900/40">
                    <div>
                        <label class="block text-[11px] font-bold text-emerald-700 dark:text-emerald-300 uppercase">Target Quality Check (QE) <span class="text-red-500">*</span></label>
                        <input type="date" name="qc_target_date" required class="qc-date-input mt-1 w-full text-xs border-emerald-200 dark:border-emerald-800 shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:bg-gray-700 dark:text-white">
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold text-emerald-700 dark:text-emerald-300 uppercase">Target Management Check (MGM) <span class="text-red-500">*</span></label>
                        <input type="date" name="mgm_target_date" required class="mgm-date-input mt-1 w-full text-xs border-emerald-200 dark:border-emerald-800 shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:bg-gray-700 dark:text-white">
                    </div>
                </div>
            `;
            scheduleContainer.classList.remove('hidden');
            syncScheduleConstraints();
        }

        if (deliveryDateInput) {
            deliveryDateInput.addEventListener('change', syncScheduleConstraints);
        }
        scheduleContainer.addEventListener('change', function(e) {
            if (e.target && e.target.type === 'date') syncScheduleConstraints();
        });

        function fetchProducts(query) {
            fetch("{{ route('api.data.products') }}", {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({ search: query, customer_id: customerId })
            })
            .then(response => response.json())
            .then(data => {
                searchResults.innerHTML = '';
                if(data.results && data.results.length > 0) {
                    data.results.forEach(product => {
                        let div = document.createElement('div');
                        div.className = 'px-4 py-3 hover:bg-blue-50 dark:hover:bg-slate-700 cursor-pointer text-sm text-slate-700 dark:text-slate-200 border-b border-gray-100 dark:border-gray-700 last:border-0';
                        div.innerHTML = `<span class="font-bold font-mono text-blue-600 dark:text-blue-400">${product.part_no}</span> - ${product.part_name} <span class="text-orange-500 text-xs ml-1">(Model: ${product.model_name})</span>`;
                        div.addEventListener('click', function() {
                            partNoInput.value = product.part_no;
                            partNameInput.value = product.part_name;
                            searchInput.value = product.part_no;
                            if (document.getElementById('product_id_input')) {
                                document.getElementById('product_id_input').value = product.id;
                            }
                            searchResults.classList.add('hidden');
                            renderSchedule(product.routings || []);
                        });
                        searchResults.appendChild(div);
                    });
                    searchResults.classList.remove('hidden');
                } else {
                    searchResults.innerHTML = '<div class="px-4 py-3 text-sm text-slate-500 dark:text-slate-400 italic">No part found...</div>';
                    searchResults.classList.remove('hidden');
                }
            })
            .catch(error => console.error('Error fetching products:', error));
        }

        searchInput.addEventListener('focus', function() {
            if (this.value.length === 0) {
                fetchProducts('');
            } else {
                searchResults.classList.remove('hidden');
            }
        });

        searchInput.addEventListener('input', function() {
            clearTimeout(debounceTimer);
            const query = this.value;
            
            // Clear existing selection to force re-selection
            partNoInput.value = '';
            partNameInput.value = '';

            debounceTimer = setTimeout(() => {
                fetchProducts(query);
            }, 300);
        });

        // Close dropdown when clicking outside
        document.addEventListener('click', function(e) {
            if (!searchInput.contains(e.target) && !searchResults.contains(e.target)) {
                searchResults.classList.add('hidden');
            }
        });
    });
</script>
@endpush
