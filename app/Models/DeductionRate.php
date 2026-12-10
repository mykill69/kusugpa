<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Voucher deduction rates from a crop year and week on (Deduction Rates page). The rates of a week are
 * the latest row at or before it; with no row, the rates the vouchers always used (DEFAULTS).
 */
class DeductionRate extends Model
{
    protected $fillable = [
        'crop_year', 'effective_week',
        'sugar_b_service_per_lkg', 'sugar_d_service_per_lkg', 'sugar_insurance_per_lkg', 'sugar_tax_percent',
        'molasses_service_per_mt', 'molasses_handling_per_mt', 'molasses_doc_stamp', 'molasses_tax_percent',
        'transloading_per_ton', 'notes', 'updated_by',
    ];

    /** The rates printed on the vouchers before they could be set */
    public const DEFAULTS = [
        'sugar_b_service_per_lkg' => 10.0,
        'sugar_d_service_per_lkg' => 8.0,
        'sugar_insurance_per_lkg' => 3.0,
        'sugar_tax_percent' => 1.0,
        'molasses_service_per_mt' => 20.0,
        'molasses_handling_per_mt' => 150.0,
        'molasses_doc_stamp' => 30.0,
        'molasses_tax_percent' => 1.0,
        'transloading_per_ton' => 7.0,
    ];

    /** Field => [label, unit] for the page and the audit log */
    public const FIELDS = [
        'sugar_b_service_per_lkg' => ['Sugar service charge (Quedan B)', 'per LKG'],
        'sugar_d_service_per_lkg' => ['Sugar service charge (Quedan D)', 'per LKG'],
        'sugar_insurance_per_lkg' => ['Sugar insurance', 'per LKG'],
        'sugar_tax_percent' => ['Sugar withholding tax', '% of gross'],
        'molasses_service_per_mt' => ['Molasses service charge', 'per MT'],
        'molasses_handling_per_mt' => ['Molasses handling fee', 'per MT'],
        'molasses_doc_stamp' => ['Molasses doc stamp', 'per voucher'],
        'molasses_tax_percent' => ['Molasses withholding tax', '% of gross'],
        'transloading_per_ton' => ['Transloading service charge', 'per net ton'],
    ];

    protected static function booted(): void
    {
        // Rates read in this request are read again after a change
        $forget = fn () => app()->forgetInstance('deduction_rates.rows');
        static::saved($forget);
        static::deleted($forget);
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** The rate values of this row, as floats */
    public function rates(): array
    {
        return collect(self::DEFAULTS)->map(fn ($default, $field) => (float) $this->{$field})->all();
    }

    /** Rates of a crop year and week: the latest row at or before it (an earlier crop year counts too) */
    public static function for($cropYear, $week = null): array
    {
        $cropYear = (string) $cropYear;
        $week = $week === null ? PHP_INT_MAX : (int) $week;

        $row = self::rows()->first(fn ($r) => $r->crop_year < $cropYear
            || ($r->crop_year === $cropYear && (int) $r->effective_week <= $week));

        return $row ? $row->rates() : self::DEFAULTS;
    }

    /** The latest rates set, for a record with no crop year */
    public static function latest(): array
    {
        $row = self::rows()->first();

        return $row ? $row->rates() : self::DEFAULTS;
    }

    /** Every row, latest first, read once per request */
    private static function rows()
    {
        // Outside the application (plain unit tests): no database, so the default rates
        if (!app()->bound('db')) {
            return collect();
        }
        if (!app()->bound('deduction_rates.rows')) {
            $rows = Schema::hasTable('deduction_rates')
                ? self::orderByDesc('crop_year')->orderByDesc('effective_week')->get()
                : collect();
            app()->instance('deduction_rates.rows', $rows);
        }

        return app('deduction_rates.rows');
    }
}
