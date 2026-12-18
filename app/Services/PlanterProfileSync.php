<?php

namespace App\Services;

use App\Models\CashAdvance;
use App\Models\ConsolidatedUpload;
use App\Models\Loan;
use App\Models\PlanterDeduction;
use App\Models\PlanterProfile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Adds a Planter Profile for each planter in the Consolidated report that has none yet.
 * Used by Sync Planters and, after each Consolidated upload, for the uploaded week.
 *
 * A planter is never added twice: codes are compared ignoring spacing, case and leading
 * zeros ("00123" = "123", "ab 12" = "AB12"), and one sync runs at a time so two uploads at
 * once cannot both add the same planter.
 *
 * The uploaded name is the planter's real name: a profile registered by hand with the same code
 * but another spelling (middle initial vs full middle name, …) takes the uploaded name, and so do
 * that planter's cash advances, loans and fuel / others deductions. Only the name changes.
 */
class PlanterProfileSync
{
    /**
     * @return array{planters: int, imported: int, skipped: int, errors: string[]}
     */
    public function sync(?string $cropYear = null, ?string $weekNo = null): array
    {
        return Cache::lock('planter-profile-sync', 60)->block(30, fn () => $this->run($cropYear, $weekNo));
    }

    /** Planter code as compared: no spaces, upper case, no leading zeros */
    public static function key($code): string
    {
        $code = strtoupper(preg_replace('/\s+/', '', trim((string) $code)));
        $stripped = ltrim($code, '0');

        return $stripped === '' ? $code : $stripped;
    }

    private function run(?string $cropYear, ?string $weekNo): array
    {
        // key => [profile ids and names] (a code may be on more than one older profile)
        $existing = PlanterProfile::get(['id', 'planter_code', 'planter_name'])
            ->groupBy(fn ($p) => self::key($p->planter_code))
            ->all();
        $renamed = [];

        // Latest upload first, so a new planter gets the name from their most recent record
        $query = ConsolidatedUpload::select('planter_code', 'planter_name', 'crop_year')
            ->orderByDesc('crop_year')
            ->orderByRaw('CAST(week_no AS UNSIGNED) DESC')
            ->orderByDesc('id');
        if ($cropYear !== null) {
            $query->where('crop_year', $cropYear);
        }
        if ($weekNo !== null) {
            $query->whereIn('week_no', array_values(array_unique([$weekNo, ltrim($weekNo, '0') ?: '0', str_pad(ltrim($weekNo, '0'), 2, '0', STR_PAD_LEFT)])));
        }
        $rows = $query->get();

        $imported = 0;
        $skipped = 0;
        $errors = [];
        $seen = [];

        DB::transaction(function () use ($rows, &$existing, &$seen, &$imported, &$skipped, &$errors, &$renamed) {
            foreach ($rows as $row) {
                $code = trim((string) $row->planter_code);
                $name = trim((string) $row->planter_name);

                if ($code === '' || $name === '') {
                    $errors[] = "Empty data: code={$code}, name={$name}";
                    continue;
                }

                $key = self::key($code);
                // Same planter appears once per week in the upload; count each planter once
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                if (isset($existing[$key])) {
                    $skipped++;
                    if ($existing[$key]->contains(fn ($p) => self::sameName($p->planter_name, $name) === false)) {
                        $renamed[$key] = $name;
                    }
                    continue;
                }

                try {
                    PlanterProfile::create([
                        'planter_code' => $code,
                        'planter_name' => $name,
                        'status' => 'active',
                        'crop_year' => $row->crop_year,
                    ]);
                    $existing[$key] = collect();
                    $imported++;
                } catch (\Exception $e) {
                    $errors[] = "Error on {$code}: " . $e->getMessage();
                }
            }
            $this->rename($renamed);
        });

        return ['planters' => count($seen), 'imported' => $imported, 'skipped' => $skipped, 'errors' => $errors,
            'renamed' => $renamed];
    }

    /** Same name apart from case and spacing */
    private static function sameName($a, $b): bool
    {
        $norm = fn ($v) => mb_strtoupper(preg_replace('/\s+/', ' ', trim((string) $v)));

        return $norm($a) === $norm($b);
    }

    /**
     * Give the planters' profiles, cash advances, loans and fuel / others deductions the uploaded name
     * ($renamed: code key => uploaded name). Codes are matched like everywhere else (key()).
     */
    private function rename(array $renamed): void
    {
        if (!$renamed) {
            return;
        }

        foreach ([PlanterProfile::class, CashAdvance::class, Loan::class, PlanterDeduction::class] as $model) {
            // The stored spellings of the codes ("00123", "123", …) whose key was renamed
            $codes = $model::query()->distinct()->pluck('planter_code')
                ->filter(fn ($code) => isset($renamed[self::key($code)]));
            foreach ($codes as $code) {
                $name = $renamed[self::key($code)];
                $model::where('planter_code', $code)
                    ->where('planter_name', '!=', $name)
                    ->update(['planter_name' => $name]);
            }
        }
    }
}
