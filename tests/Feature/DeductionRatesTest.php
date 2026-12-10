<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureSingleSession;
use App\Http\Middleware\SystemLockMiddleware;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\CropYear;
use App\Models\DeductionRate;
use App\Models\User;
use App\Services\PlanterProceeds;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DeductionRatesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        $this->withoutMiddleware([SystemLockMiddleware::class, EnsureSingleSession::class, VerifyCsrfToken::class]);

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('fname');
            $table->string('lname');
            $table->string('username');
            $table->string('password');
            $table->string('role');
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });
        Schema::create('permission_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->foreignId('permission_id');
            $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->string('user_role')->nullable();
            $table->string('action');
            $table->string('module');
            $table->string('description');
            $table->text('details')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamps();
        });
        Schema::create('crop_year', function (Blueprint $table) {
            $table->id();
            $table->string('crop_year');
            $table->timestamps();
        });
        Schema::create('week_no', function (Blueprint $table) {
            $table->id();
            $table->string('crop_year')->nullable();
            $table->string('week_no')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_12_10_000000_create_deduction_rates_table.php'))->up();

        CropYear::create(['crop_year' => '20262027']);
    }

    private function user(string $role): User
    {
        return User::create(['fname' => 'Test', 'lname' => 'User', 'username' => uniqid('u'), 'password' => 'x', 'role' => $role]);
    }

    private function setRates(string $cropYear, int $week, array $overrides = []): DeductionRate
    {
        return DeductionRate::create(['crop_year' => $cropYear, 'effective_week' => $week] + $overrides + DeductionRate::DEFAULTS);
    }

    public function test_with_no_rates_set_the_vouchers_keep_the_old_rates(): void
    {
        $this->assertSame(DeductionRate::DEFAULTS, DeductionRate::for('20262027', 5));
    }

    public function test_a_rate_set_applies_from_its_week_until_the_next_set(): void
    {
        $this->setRates('20262027', 3, ['sugar_insurance_per_lkg' => 4]);
        $this->setRates('20262027', 7, ['sugar_insurance_per_lkg' => 5]);

        $this->assertSame(3.0, DeductionRate::for('20262027', 2)['sugar_insurance_per_lkg']);
        $this->assertSame(4.0, DeductionRate::for('20262027', 3)['sugar_insurance_per_lkg']);
        $this->assertSame(4.0, DeductionRate::for('20262027', 6)['sugar_insurance_per_lkg']);
        $this->assertSame(5.0, DeductionRate::for('20262027', 9)['sugar_insurance_per_lkg']);
        // The next crop year carries the last rates until it gets its own
        $this->assertSame(5.0, DeductionRate::for('20272028', 1)['sugar_insurance_per_lkg']);
    }

    public function test_the_voucher_amounts_follow_the_rates_of_the_record(): void
    {
        $record = [
            'sugar_lkg' => 100, 'quedan_b_lkg' => 98, 'quedan_b_price' => 2000, 'quedan_b_amount' => 196000,
            'quedan_b_tax_base' => 200000, 'quedan_d_lkg' => 10, 'quedan_d_amount' => 20000,
            'mol_net' => 2, 'molasses_amount' => 38000, 'trucking_additional_charge' => 0,
        ];

        $old = PlanterProceeds::compute($record + ['rates' => DeductionRate::DEFAULTS]);
        $this->assertEqualsWithDelta(1000, $old['quedan_b_service'], 0.001);   // 100 x 10.00
        $this->assertEqualsWithDelta(300, $old['quedan_b_insurance'], 0.001);  // 100 x 3.00
        $this->assertEqualsWithDelta(2000, $old['quedan_b_tax'], 0.001);       // 1% of 200,000
        $this->assertEqualsWithDelta(80, $old['quedan_d_service'], 0.001);     // 10 x 8.00
        $this->assertEqualsWithDelta(40, $old['molasses_service'], 0.001);     // 2 x 20.00
        $this->assertEqualsWithDelta(330, $old['molasses_insurance'], 0.001);  // 2 x 150 + 30
        $this->assertEqualsWithDelta(380, $old['molasses_tax'], 0.001);        // 1% of 38,000

        $new = PlanterProceeds::compute($record + ['rates' => [
            'sugar_b_service_per_lkg' => 12, 'sugar_d_service_per_lkg' => 9, 'sugar_insurance_per_lkg' => 3.5,
            'sugar_tax_percent' => 2, 'molasses_service_per_mt' => 25, 'molasses_handling_per_mt' => 200,
            'molasses_doc_stamp' => 35, 'molasses_tax_percent' => 1.5, 'transloading_per_ton' => 8,
        ]]);
        $this->assertEqualsWithDelta(1200, $new['quedan_b_service'], 0.001);
        $this->assertEqualsWithDelta(350, $new['quedan_b_insurance'], 0.001);
        $this->assertEqualsWithDelta(4000, $new['quedan_b_tax'], 0.001);
        $this->assertEqualsWithDelta(90, $new['quedan_d_service'], 0.001);
        $this->assertEqualsWithDelta(50, $new['molasses_service'], 0.001);
        $this->assertEqualsWithDelta(435, $new['molasses_insurance'], 0.001);
        $this->assertEqualsWithDelta(570, $new['molasses_tax'], 0.001);
    }

    public function test_cashier_manager_and_disbursing_can_set_the_rates(): void
    {
        foreach (['cashier', 'manager', 'disbursing'] as $i => $role) {
            $this->actingAs($this->user($role));
            $this->get('/deduction-rates')->assertOk()->assertSee('Deduction Rates');
            $this->post('/deduction-rates', ['crop_year' => '20262027', 'effective_week' => 4 + $i, 'notes' => $role]
                + array_merge(DeductionRate::DEFAULTS, ['sugar_tax_percent' => 2]))
                ->assertRedirect('/deduction-rates')->assertSessionHasNoErrors();
            $this->assertStringContainsString('<span>Deduction Rates</span>', view('layouts.sidebar-items')->render());
        }

        // The history lists each set with who saved it
        $this->get('/deduction-rates')->assertOk()->assertSee('Test User')->assertSee('Wk 6');
        $this->assertSame(3, DeductionRate::count());
        $this->assertSame(2.0, DeductionRate::for('20262027', 6)['sugar_tax_percent']);
    }

    public function test_saving_the_same_week_again_replaces_its_rates(): void
    {
        $this->actingAs($this->user('cashier'));
        foreach ([2, 3] as $tax) {
            $this->post('/deduction-rates', ['crop_year' => '20262027', 'effective_week' => 4]
                + array_merge(DeductionRate::DEFAULTS, ['sugar_tax_percent' => $tax]))->assertRedirect();
        }

        $this->assertSame(1, DeductionRate::count());
        $this->assertSame(3.0, DeductionRate::for('20262027', 4)['sugar_tax_percent']);
    }

    public function test_other_roles_cannot_open_or_change_the_rates(): void
    {
        foreach (['User', 'Viewer', 'loan_officer'] as $role) {
            $this->actingAs($this->user($role));
            $this->get('/deduction-rates')->assertForbidden();
            $this->post('/deduction-rates', ['crop_year' => '20262027', 'effective_week' => 1] + DeductionRate::DEFAULTS)->assertForbidden();
            $this->assertStringNotContainsString('<span>Deduction Rates</span>', view('layouts.sidebar-items')->render());
        }
        $this->assertSame(0, DeductionRate::count());
    }
}
