<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\CropYear;
use App\Models\DeductionRate;
use App\Models\WeekNo;
use Illuminate\Http\Request;

/**
 * Deduction Rates: the service charge, insurance / handling and withholding tax rates the Check Vouchers
 * and the Consolidated Proceeds & Deductions are computed with. A rate set applies from its crop year
 * and week until the next set, so vouchers of earlier weeks keep their rates.
 */
class DeductionRateController extends Controller
{
    public function index()
    {
        $rows = DeductionRate::with('updater:id,fname,lname')
            ->orderByDesc('crop_year')->orderByDesc('effective_week')->get();
        $cropYears = CropYear::orderByDesc('crop_year')->pluck('crop_year');
        $weeks = WeekNo::orderBy('week_no')->get(['crop_year', 'week_no'])
            ->groupBy('crop_year')
            ->map(fn ($w) => $w->pluck('week_no')->map(fn ($n) => (int) $n)->unique()->sortDesc()->values());

        $currentCropYear = (string) ($cropYears->first() ?? '');
        $currentWeek = $weeks->get($currentCropYear)?->first();

        return view('deduction-rates.index', [
            'rows' => $rows,
            'cropYears' => $cropYears,
            'weeks' => $weeks,
            'fields' => DeductionRate::FIELDS,
            'currentCropYear' => $currentCropYear,
            'currentWeek' => $currentWeek,
            'current' => $currentCropYear !== '' ? DeductionRate::for($currentCropYear, $currentWeek) : DeductionRate::latest(),
        ]);
    }

    /** Set the rates from a crop year and week on (replaces a set already saved for that week) */
    public function store(Request $request)
    {
        $rules = [
            'crop_year' => 'required|string|max:8|exists:crop_year,crop_year',
            'effective_week' => 'required|integer|min:1|max:60',
            'notes' => 'nullable|string|max:255',
        ];
        foreach (array_keys(DeductionRate::FIELDS) as $field) {
            $rules[$field] = str_ends_with($field, '_percent')
                ? 'required|numeric|min:0|max:100'
                : 'required|numeric|min:0|max:100000';
        }
        $data = $request->validate($rules);

        $before = DeductionRate::for($data['crop_year'], $data['effective_week']);
        $rate = DeductionRate::updateOrCreate(
            ['crop_year' => $data['crop_year'], 'effective_week' => (int) $data['effective_week']],
            collect($data)->except(['crop_year', 'effective_week'])->all() + ['updated_by' => $request->user()->id]
        );

        AuditLog::log('update', 'deduction-rates', 'Set voucher deduction rates from crop year '
            . $rate->crop_year . ' week ' . $rate->effective_week, [
                'before' => $before,
                'after' => $rate->rates(),
            ]);

        return redirect()->route('deduction-rates.index')
            ->with('success', 'Rates saved. Vouchers and the Consolidated Proceeds & Deductions of crop year '
                . $rate->crop_year . ' from week ' . $rate->effective_week . ' on now use them.');
    }

    public function destroy(DeductionRate $deductionRate)
    {
        AuditLog::log('delete', 'deduction-rates', 'Removed voucher deduction rates of crop year '
            . $deductionRate->crop_year . ' week ' . $deductionRate->effective_week, $deductionRate->rates());
        $deductionRate->delete();

        return redirect()->route('deduction-rates.index')
            ->with('success', 'Rate set removed. Those weeks now use the previous rates.');
    }
}
