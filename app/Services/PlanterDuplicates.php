<?php

namespace App\Services;

use App\Models\CashAdvance;
use App\Models\ConsolidatedUpload;
use App\Models\Loan;
use App\Models\Molass;
use App\Models\PlanterDeduction;
use App\Models\PlanterProfile;
use App\Models\Quedan;
use App\Models\TruckingAllowance;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Planter profiles registered by hand for a planter the mill uploads already have under another code,
 * e.g. "586280 AMAD, NARIA A." for the uploaded "58628 AMAD, NARIA". A cash advance, loan or fuel / others
 * deduction under the hand-typed code matches no voucher, so it is never deducted.
 *
 * Such a profile is only flagged (names alike, code in no upload): merging it into the uploaded planter is
 * the user's call, since two planters can have similar names.
 */
class PlanterDuplicates
{
    /** Records that carry the planter's code and name and are deducted on the voucher */
    public const ACCOUNT_MODELS = ['cash_advances' => CashAdvance::class, 'loans' => Loan::class,
        'deductions' => PlanterDeduction::class];

    private const SUFFIXES = ['JR', 'SR', 'II', 'III', 'IV', 'V'];

    /** Code keys (PlanterProfileSync::key) found in any upload */
    public static function uploadedCodes(): array
    {
        $keys = [];
        foreach ([ConsolidatedUpload::class, Quedan::class, Molass::class, TruckingAllowance::class] as $model) {
            if (!self::hasTable($model)) {
                continue;
            }
            foreach ($model::query()->distinct()->pluck('planter_code') as $code) {
                $keys[PlanterProfileSync::key($code)] = true;
            }
        }

        return $keys;
    }

    /**
     * Same planter by name: same surname, and each given name equal or one an initial of the other
     * ("NARIA" = "NARIA A.", "LOVE JOY U." = "LOVE JOY UY"); Jr. / Sr. and punctuation are ignored
     */
    public static function similar(string $a, string $b): bool
    {
        [$surnameA, $givenA] = self::parts($a);
        [$surnameB, $givenB] = self::parts($b);
        if ($surnameA === '' || $surnameA !== $surnameB) {
            return false;
        }
        if (!$givenA || !$givenB) {
            return !$givenA && !$givenB;
        }
        // The first given name must be spelled out alike; later ones may be initials or left off
        if ($givenA[0] !== $givenB[0]) {
            return false;
        }
        for ($i = 1, $n = min(count($givenA), count($givenB)); $i < $n; $i++) {
            $x = $givenA[$i];
            $y = $givenB[$i];
            if ($x !== $y && !(mb_strlen($x) === 1 && str_starts_with($y, $x)) && !(mb_strlen($y) === 1 && str_starts_with($x, $y))) {
                return false;
            }
        }

        return true;
    }

    /** [surname, given name words] in capitals, without punctuation or Jr. / Sr. */
    private static function parts(string $name): array
    {
        $name = mb_strtoupper($name);
        [$surname, $given] = array_pad(explode(',', $name, 2), 2, '');
        $words = fn ($s) => array_values(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', $s) ?: [],
            fn ($w) => $w !== '' && !in_array($w, self::SUFFIXES, true)
        ));

        return [implode(' ', $words($surname)), $words($given)];
    }

    /**
     * Hand-registered profiles whose code is in no upload but whose name matches an uploaded planter:
     * [['profile' => ..., 'matches' => [uploaded profiles], 'accounts' => ['cash_advances' => n, …]], …]
     */
    public static function suspects(): Collection
    {
        $uploaded = self::uploadedCodes();
        [$fromUploads, $handMade] = PlanterProfile::get(['id', 'planter_code', 'planter_name'])
            ->partition(fn ($p) => isset($uploaded[PlanterProfileSync::key($p->planter_code)]));
        $bySurname = $fromUploads->groupBy(fn ($p) => self::parts($p->planter_name)[0]);

        return $handMade
            ->map(function ($profile) use ($bySurname) {
                $matches = ($bySurname[self::parts($profile->planter_name)[0]] ?? collect())
                    ->filter(fn ($u) => self::similar($profile->planter_name, $u->planter_name))
                    ->values();

                return $matches->isEmpty() ? null : [
                    'profile' => $profile,
                    'matches' => $matches,
                    'accounts' => self::accountCounts($profile->planter_code),
                ];
            })
            ->filter()
            ->sortBy(fn ($s) => $s['profile']->planter_name)
            ->values();
    }

    /** Uploaded planters a new hand-registered name may duplicate */
    public static function uploadedLike(string $name): Collection
    {
        $uploaded = self::uploadedCodes();

        return PlanterProfile::get(['id', 'planter_code', 'planter_name'])
            ->filter(fn ($p) => isset($uploaded[PlanterProfileSync::key($p->planter_code)])
                && self::similar($name, $p->planter_name))
            ->values();
    }

    /** Cash advances, loans and fuel / others deductions under a code (any spelling of it) */
    public static function accountCounts(string $code): array
    {
        return collect(self::ACCOUNT_MODELS)
            ->map(fn ($model) => !self::hasTable($model) ? 0 : self::storedCodes($model, $code)
                ->sum(fn ($stored) => $model::where('planter_code', $stored)->count()))
            ->all();
    }

    /**
     * Move the duplicate's cash advances, loans and fuel / others deductions to the uploaded planter (its code
     * and name), keep the duplicate's contact details where the uploaded profile has none, then delete the
     * duplicate. Returns the number of records moved per kind.
     */
    public static function merge(PlanterProfile $duplicate, PlanterProfile $into): array
    {
        return DB::transaction(function () use ($duplicate, $into) {
            $moved = [];
            foreach (self::ACCOUNT_MODELS as $kind => $model) {
                $moved[$kind] = 0;
                if (!self::hasTable($model)) {
                    continue;
                }
                foreach (self::storedCodes($model, $duplicate->planter_code) as $stored) {
                    $moved[$kind] += $model::where('planter_code', $stored)
                        ->update(['planter_code' => $into->planter_code, 'planter_name' => $into->planter_name]);
                }
            }

            foreach (['authorized_person', 'contact_number', 'address', 'area_location', 'total_area',
                'membership_date', 'notes'] as $field) {
                if (blank($into->{$field}) && filled($duplicate->{$field})) {
                    $into->{$field} = $duplicate->{$field};
                }
            }
            $into->save();
            $duplicate->delete();

            return $moved;
        });
    }

    private static function hasTable(string $model): bool
    {
        return Schema::hasTable((new $model)->getTable());
    }

    /** The stored spellings of a code in a table ("00123", "123", …) */
    private static function storedCodes(string $model, string $code): Collection
    {
        $key = PlanterProfileSync::key($code);

        return $model::query()->distinct()->pluck('planter_code')
            ->filter(fn ($stored) => PlanterProfileSync::key($stored) === $key)
            ->values();
    }
}
