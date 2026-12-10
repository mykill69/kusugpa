<!-- resources/views/deduction-rates/index.blade.php -->
@extends('layouts.main')

@section('title', 'Deduction Rates')

@php
    $groups = [
        'Sugar (Quedan)' => ['sugar_b_service_per_lkg', 'sugar_d_service_per_lkg', 'sugar_insurance_per_lkg', 'sugar_tax_percent'],
        'Molasses' => ['molasses_service_per_mt', 'molasses_handling_per_mt', 'molasses_doc_stamp', 'molasses_tax_percent'],
        'Trucking' => ['transloading_per_ton'],
    ];
    $fmt = fn ($v, $field) => number_format((float) $v, 2) . (str_ends_with($field, '_percent') ? '%' : '');
    $form = old() ?: ['crop_year' => $currentCropYear, 'effective_week' => $currentWeek] + $current;
@endphp

@section('content')
    <div x-data="{
            cropYear: @js((string) ($form['crop_year'] ?? '')),
            week: @js((string) ($form['effective_week'] ?? '')),
            weeks: @js($weeks),
            init() {
                // Another crop year: its latest week
                this.$watch('cropYear', cy => { this.week = String((this.weeks[cy] || [])[0] ?? ''); });
            }
        }" class="space-y-6 kp-fade-in">
        <header>
            <div class="kp-page-header">
                <div>
                    <p class="kp-eyebrow">Weekly Settings</p>
                    <h1 class="kp-page-title mt-1">Deduction Rates</h1>
                    <p class="kp-page-sub">Service charge, insurance / handling fee and withholding tax used on the Check Vouchers and the Consolidated Proceeds &amp; Deductions.</p>
                </div>
            </div>
            <div class="kp-nodes kp-nodes--light" aria-hidden="true"></div>
        </header>

        @if ($errors->any())
            <div class="kp-alert kp-alert-error" role="alert">
                <i class="fas fa-exclamation-circle mt-0.5" aria-hidden="true"></i>
                <ul class="list-disc pl-4">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="grid gap-6 lg:grid-cols-5">
            <!-- Set rates -->
            <section class="kp-card lg:col-span-3" aria-labelledby="set-rates-title">
                <div class="kp-card-head">
                    <div>
                        <h2 id="set-rates-title" class="kp-card-title">Set rates</h2>
                        <p class="kp-card-sub">Applies from the chosen week on, until rates are set for a later week. Vouchers of earlier weeks keep their rates.</p>
                    </div>
                </div>
                <form method="POST" action="{{ route('deduction-rates.store') }}" class="p-5 space-y-5" data-confirm="save">
                    @csrf
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label for="crop_year" class="kp-label">Crop year</label>
                            <select id="crop_year" name="crop_year" x-model="cropYear" required class="kp-input w-full">
                                @foreach ($cropYears as $cy)
                                    <option value="{{ $cy }}">{{ $cy }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="effective_week" class="kp-label">Effective from week</label>
                            {{-- Weeks of the crop year, latest first --}}
                            <select id="effective_week" name="effective_week" x-model="week" required class="kp-input w-full">
                                <option value="" disabled x-show="!(weeks[cropYear] || []).length">No weeks set for this crop year</option>
                                <template x-for="w in (weeks[cropYear] || [])" :key="w">
                                    <option :value="String(w)" x-text="'Week ' + w" :selected="String(w) === week"></option>
                                </template>
                            </select>
                        </div>
                    </div>

                    @foreach ($groups as $groupLabel => $groupFields)
                        <fieldset>
                            <legend class="text-xs font-bold uppercase tracking-wider text-[#52705F] dark:text-[#8AA895] mb-3">{{ $groupLabel }}</legend>
                            <div class="grid gap-4 sm:grid-cols-2">
                                @foreach ($groupFields as $field)
                                    @php [$label, $unit] = $fields[$field]; @endphp
                                    <div>
                                        <label for="{{ $field }}" class="kp-label">{{ $label }} <span class="font-normal text-[#52705F] dark:text-[#8AA895]">({{ $unit }})</span></label>
                                        <input id="{{ $field }}" name="{{ $field }}" type="number" step="0.0001" min="0"
                                            {{ str_ends_with($field, '_percent') ? 'max=100' : '' }} required
                                            value="{{ $form[$field] ?? '' }}" class="kp-input w-full kp-num">
                                    </div>
                                @endforeach
                            </div>
                        </fieldset>
                    @endforeach

                    <div>
                        <label for="notes" class="kp-label">Notes <span class="font-normal text-[#52705F] dark:text-[#8AA895]">(optional)</span></label>
                        <input id="notes" name="notes" type="text" maxlength="255" value="{{ $form['notes'] ?? '' }}"
                            placeholder="e.g., Per mill memo dated …" class="kp-input w-full">
                    </div>

                    <div class="flex justify-end pt-3 border-t border-[#E3EBE5] dark:border-[#203A2B]">
                        <button type="submit" class="kp-btn kp-btn-primary">
                            <i class="fas fa-save mr-1.5" aria-hidden="true"></i> Save rates
                        </button>
                    </div>
                </form>
            </section>

            <!-- Rates in use now -->
            <section class="kp-card lg:col-span-2 self-start" aria-labelledby="current-title">
                <div class="kp-card-head">
                    <div>
                        <h2 id="current-title" class="kp-card-title">In use now</h2>
                        <p class="kp-card-sub">
                            @if ($currentCropYear)
                                Crop year {{ $currentCropYear }}{{ $currentWeek ? ', week ' . $currentWeek : '' }}
                            @else
                                Default rates
                            @endif
                        </p>
                    </div>
                </div>
                <dl class="divide-y divide-[#E3EBE5] dark:divide-[#203A2B]">
                    @foreach ($fields as $field => [$label, $unit])
                        <div class="flex items-center justify-between gap-4 px-5 py-2.5 text-sm">
                            <dt class="text-[#52705F] dark:text-[#8AA895]">{{ $label }} <span class="text-xs">({{ $unit }})</span></dt>
                            <dd class="font-semibold kp-num">{{ $fmt($current[$field], $field) }}</dd>
                        </div>
                    @endforeach
                </dl>
            </section>
        </div>

        <!-- History -->
        <section class="kp-card overflow-hidden" aria-labelledby="history-title">
            <div class="kp-card-head">
                <div>
                    <h2 id="history-title" class="kp-card-title">Rate history</h2>
                    <p class="kp-card-sub">Weeks before the first set use the default rates ({{ $fmt(\App\Models\DeductionRate::DEFAULTS['sugar_b_service_per_lkg'], 'x') }}/LKG service charge, {{ $fmt(\App\Models\DeductionRate::DEFAULTS['sugar_insurance_per_lkg'], 'x') }}/LKG insurance, {{ $fmt(\App\Models\DeductionRate::DEFAULTS['sugar_tax_percent'], 'sugar_tax_percent') }} tax, …).</p>
                </div>
            </div>
            <div class="kp-table-wrap">
                <table class="kp-table">
                    <thead>
                        <tr>
                            <th>From</th>
                            <th class="text-right">Svc B /LKG</th>
                            <th class="text-right">Svc D /LKG</th>
                            <th class="text-right">Ins. /LKG</th>
                            <th class="text-right">W/Tax sugar</th>
                            <th class="text-right">Svc mol. /MT</th>
                            <th class="text-right">Handling /MT</th>
                            <th class="text-right">Doc stamp</th>
                            <th class="text-right">W/Tax mol.</th>
                            <th class="text-right">TLS /ton</th>
                            <th>Set by</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $row)
                            <tr>
                                <td class="whitespace-nowrap">
                                    <span class="font-semibold">{{ $row->crop_year }}</span> · Wk {{ $row->effective_week }}
                                    @if ($row->notes)
                                        <div class="text-xs text-[#52705F] dark:text-[#8AA895]">{{ $row->notes }}</div>
                                    @endif
                                </td>
                                @foreach (array_keys($fields) as $field)
                                    <td class="text-right kp-num">{{ $fmt($row->{$field}, $field) }}</td>
                                @endforeach
                                <td class="whitespace-nowrap text-xs">
                                    {{ $row->updater ? trim($row->updater->fname . ' ' . $row->updater->lname) : '—' }}
                                    <div class="text-[#52705F] dark:text-[#8AA895]">{{ $row->updated_at?->format('M d, Y h:i A') }}</div>
                                </td>
                                <td class="text-right">
                                    <form method="POST" action="{{ route('deduction-rates.destroy', $row) }}" data-confirm="delete"
                                        data-label="{{ $row->crop_year }} week {{ $row->effective_week }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="kp-btn kp-btn-secondary text-xs" aria-label="Remove rates of {{ $row->crop_year }} week {{ $row->effective_week }}">
                                            <i class="fas fa-trash-alt" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="12" class="text-center py-8 text-sm text-[#52705F] dark:text-[#8AA895]">
                                    No rates set yet. Every voucher uses the default rates shown under "In use now".
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', () => {
        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

        document.querySelectorAll('form[data-confirm]').forEach(form => {
            form.addEventListener('submit', async (e) => {
                if (form.dataset.confirmed) return;
                e.preventDefault();
                const res = await Swal.fire(form.dataset.confirm === 'save' ? {
                    icon: 'question',
                    title: 'Save these rates?',
                    html: 'Vouchers and the Consolidated Proceeds &amp; Deductions of crop year <b>' + esc(form.crop_year.value)
                        + '</b> from <b>week ' + esc(form.effective_week.value) + '</b> on will be computed with them.',
                    showCancelButton: true,
                    confirmButtonText: 'Save rates',
                    cancelButtonText: 'Cancel'
                } : {
                    icon: 'warning',
                    title: 'Remove these rates?',
                    html: 'The rates of <b>' + esc(form.dataset.label) + '</b> will be removed. Those weeks will use the previous rates.',
                    showCancelButton: true,
                    confirmButtonText: 'Remove',
                    confirmButtonColor: '#dc2626',
                    cancelButtonText: 'Cancel',
                    focusCancel: true
                });
                if (!res.isConfirmed) return;
                form.dataset.confirmed = '1';
                form.submit();
            });
        });

        @if (session('success'))
            Swal.fire({ icon: 'success', title: 'Saved!', text: @js(session('success')) });
        @endif
    });
</script>
@endpush
