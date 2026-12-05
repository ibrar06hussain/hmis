<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\AiAssistant;

use App\Models\User;
use App\Modules\Emr\Models\Encounter;
use App\Modules\Iam\Models\StaffProfile;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Facility;
use App\Modules\Patient\Models\Patient;
use Database\Seeders\HospitalOrganizationSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ClinicianAiDraftEndpointTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

    private User $receptionist;

    private Patient $patient;

    private Encounter $encounter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(HospitalOrganizationSeeder::class);

        $facility = Facility::query()->firstOrFail();
        $opdDept = Department::query()->where('code', 'CARD-OPD')->firstOrFail();

        $this->consultant = User::query()->create([
            'name' => 'Dr. Point Of Care',
            'username' => 'poc_doc',
            'email' => 'poc.doc@chg.test',
            'password' => Hash::make('Password123!'),
            'is_active' => true,
        ]);
        $this->consultant->assignRole('consultant');
        StaffProfile::query()->create([
            'user_id' => $this->consultant->id,
            'facility_id' => $facility->id,
            'department_id' => $opdDept->id,
            'employee_code' => 'POC-DOC-1',
            'designation' => 'Consultant Cardiologist',
        ]);

        $this->receptionist = User::query()->create([
            'name' => 'Front Desk',
            'username' => 'poc_rec',
            'email' => 'poc.rec@chg.test',
            'password' => Hash::make('Password123!'),
            'is_active' => true,
        ]);
        $this->receptionist->assignRole('receptionist');

        $this->patient = Patient::query()->create([
            'mrn' => 'CHG-2026-007788',
            'status' => Patient::STATUS_ACTIVE,
            'full_name' => 'Amina Bibi',
            'sex' => 'female',
            'date_of_birth' => '1970-03-10',
            'cnic_normalized' => '71501-7654321-2',
        ]);

        $this->encounter = Encounter::query()->create([
            'encounter_number' => 'ENC-2026-007788',
            'patient_id' => $this->patient->id,
            'department_id' => $opdDept->id,
            'class' => 'AMB',
            'status' => 'in_progress',
            'started_at' => Carbon::now('UTC'),
        ]);
    }

    public function test_consultant_can_generate_draft_from_encounter_endpoint_and_unauthorized_user_is_blocked(): void
    {
        config()->set('hmis.ai.enabled', true);
        config()->set('hmis.ai.provider', 'lingsante');
        config()->set('hmis.ai.lingsante.base_url', 'https://api.lingsante.example/v1');

        Http::fake([
            'https://api.lingsante.example/v1/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['content' => 'Summary: Adult female with active cardiac follow-up.']],
                ],
            ], 200),
        ]);

        // Receptionist is blocked (403)
        $this->actingAs($this->receptionist)
            ->postJson(route('encounters.ai-draft', $this->encounter), [
                'tool_name' => 'summarize_patient_history',
            ])
            ->assertStatus(403)
            ->assertJson(['allowed' => false, 'status' => 'blocked_unauthorized']);

        // Prohibited autonomous action is blocked (422)
        $this->actingAs($this->consultant)
            ->postJson(route('encounters.ai-draft', $this->encounter), [
                'tool_name' => 'prescribe_medication',
            ])
            ->assertStatus(422)
            ->assertJson(['allowed' => false, 'status' => 'blocked_prohibited_action']);

        // Authorized consultant receives watermarked draft
        $response = $this->actingAs($this->consultant)
            ->postJson(route('encounters.ai-draft', $this->encounter), [
                'tool_name' => 'summarize_patient_history',
                'additional_prompt' => 'Summarize for Amina Bibi',
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'allowed' => true,
                'status' => 'draft_generated',
                'provider' => 'lingsante_api',
            ]);

        $this->assertStringStartsWith(
            '[DRAFT — REQUIRES AUTHORIZED CLINICIAN REVIEW]',
            (string) $response->json('draft')
        );
    }

    public function test_clinician_ai_assistant_panel_renders_in_encounter_and_rapid_consult_when_enabled(): void
    {
        config()->set('hmis.ai.enabled', false);
        $this->actingAs($this->consultant)
            ->get(route('encounters.show', $this->encounter))
            ->assertOk()
            ->assertDontSee('id="lingsante-ai-assistant"', false);

        config()->set('hmis.ai.enabled', true);
        $this->actingAs($this->consultant)
            ->get(route('encounters.show', $this->encounter))
            ->assertOk()
            ->assertSee('id="lingsante-ai-assistant"', false)
            ->assertSee('Zero-PHI Protected');

        $this->actingAs($this->consultant)
            ->get(route('encounters.rapid.show', $this->encounter))
            ->assertOk()
            ->assertSee('id="lingsante-ai-assistant"', false);
    }
}
