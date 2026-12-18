<?php

namespace Tests\Feature;

use App\Models\PlanterProfile;
use App\Models\User;
use App\Services\PlanterDuplicates;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A planter added by hand under a mistyped code (586280 AMAD, NARIA A.) is flagged against the uploaded
 * planter (58628 AMAD, NARIA), and merging moves its accounts to the uploaded code so they are deducted
 */
class PlanterDuplicatesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([\App\Http\Middleware\VerifyCsrfToken::class, \App\Http\Middleware\SystemLockMiddleware::class,
            \App\Http\Middleware\EnsureSingleSession::class]);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        Schema::create('planter_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('planter_code')->unique();
            $table->string('planter_name');
            foreach (['authorized_person', 'contact_number', 'address', 'area_location', 'notes', 'crop_year'] as $c) {
                $table->string($c)->nullable();
            }
            $table->decimal('total_area', 10, 2)->nullable();
            $table->date('membership_date')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        foreach (['consolidated_uploads', 'quedans', 'molasses', 'trucking_allowance', 'cash_advances', 'loans', 'planter_deductions'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->string('planter_code');
                $table->string('planter_name');
                $table->timestamps();
            });
        }
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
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

        // 58628 is in the mill uploads; 586280 was added by hand with a cash advance under it
        DB::table('quedans')->insert(['planter_code' => '58628', 'planter_name' => 'AMAD, NARIA']);
        DB::table('planter_profiles')->insert([
            ['planter_code' => '58628', 'planter_name' => 'AMAD, NARIA', 'contact_number' => null],
            ['planter_code' => '586280', 'planter_name' => 'AMAD, NARIA A.', 'contact_number' => '0917'],
        ]);
        DB::table('cash_advances')->insert(['planter_code' => '586280', 'planter_name' => 'AMAD, NARIA A.']);
        DB::table('planter_deductions')->insert(['planter_code' => '586280', 'planter_name' => 'AMAD, NARIA A.']);

        $this->actingAs(new User(['fname' => 'Demo', 'role' => 'Administrator']));
    }

    public function test_names_match_ignoring_middle_initials_and_punctuation(): void
    {
        $this->assertTrue(PlanterDuplicates::similar('AMAD, NARIA', 'AMAD, NARIA A.'));
        $this->assertTrue(PlanterDuplicates::similar('ABATAYO, LOVE JOY U.', 'abatayo, love joy uy'));
        $this->assertTrue(PlanterDuplicates::similar('EMEJAS, PACIANO JR. G.', 'EMEJAS, PACIANO G.'));
        $this->assertFalse(PlanterDuplicates::similar('AMAD, NARIA', 'AMAD, MARIA'));
        $this->assertFalse(PlanterDuplicates::similar('AMAD, NARIA A.', 'AMAD, NARIA B.'));
        $this->assertFalse(PlanterDuplicates::similar('AMAD, NARIA', 'AMADO, NARIA'));
    }

    public function test_the_hand_added_profile_is_flagged_against_the_uploaded_planter(): void
    {
        $suspects = PlanterDuplicates::suspects();

        $this->assertCount(1, $suspects);
        $this->assertSame('586280', $suspects[0]['profile']->planter_code);
        $this->assertSame(['58628'], $suspects[0]['matches']->pluck('planter_code')->all());
        $this->assertSame(['cash_advances' => 1, 'loans' => 0, 'deductions' => 1], $suspects[0]['accounts']);
    }

    public function test_merging_moves_the_accounts_to_the_uploaded_code_and_removes_the_duplicate(): void
    {
        $from = PlanterProfile::where('planter_code', '586280')->first();
        $into = PlanterProfile::where('planter_code', '58628')->first();

        $this->postJson(route('planter-profiles.merge', $from), ['into' => $into->id])
            ->assertOk()->assertJsonPath('moved', ['cash_advances' => 1, 'loans' => 0, 'deductions' => 1]);

        $this->assertSame([['58628', 'AMAD, NARIA']], DB::table('cash_advances')->get()->map(fn ($r) => [$r->planter_code, $r->planter_name])->all());
        $this->assertSame([['58628', 'AMAD, NARIA']], DB::table('planter_deductions')->get()->map(fn ($r) => [$r->planter_code, $r->planter_name])->all());
        $this->assertSame(['58628'], DB::table('planter_profiles')->pluck('planter_code')->all());
        // The contact number entered on the duplicate is kept
        $this->assertSame('0917', DB::table('planter_profiles')->value('contact_number'));
        $this->assertCount(0, PlanterDuplicates::suspects());
    }

    public function test_adding_a_planter_like_an_uploaded_one_asks_first(): void
    {
        DB::table('planter_profiles')->where('planter_code', '586280')->delete();
        $form = ['planter_code' => '586281', 'planter_name' => 'AMAD, NARIA A.', 'status' => 'active'];

        $this->postJson(route('planter-profiles.store'), $form)
            ->assertStatus(409)->assertJsonPath('similar.0.planter_code', '58628');
        $this->assertSame(1, DB::table('planter_profiles')->count());

        $this->postJson(route('planter-profiles.store'), $form + ['confirm_similar' => true])->assertOk();
        $this->assertSame(2, DB::table('planter_profiles')->count());

        // A name like no uploaded planter is added straight away
        $this->postJson(route('planter-profiles.store'), ['planter_code' => '70001', 'planter_name' => 'REYES, LEA', 'status' => 'active'])->assertOk();
    }
}
