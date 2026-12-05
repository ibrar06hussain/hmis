<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\AiAssistant;

use App\Models\User;
use App\Modules\AiAssistant\Contracts\AiGatewayInterface;
use App\Modules\AiAssistant\Services\AiGovernanceService;
use App\Modules\AiAssistant\Services\LingSanteAiGateway;
use App\Modules\AiAssistant\Services\PhiRedactionService;
use App\Modules\Emr\Models\ClinicalNote;
use App\Modules\Emr\Models\Encounter;
use App\Modules\Iam\Models\StaffProfile;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Facility;
use App\Modules\Patient\Models\Patient;
use Database\Seeders\HospitalOrganizationSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LingSanteAndPhiRedactionTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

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
            'name' => 'Dr. LingSante Tester',
            'username' => 'lingsante_doc',
            'email' => 'lingsante.doc@chg.test',
            'password' => Hash::make('Password123!'),
            'is_active' => true,
        ]);
        $this->consultant->assignRole('consultant');
        StaffProfile::query()->create([
            'user_id' => $this->consultant->id,
            'facility_id' => $facility->id,
            'department_id' => $opdDept->id,
            'employee_code' => 'LS-DOC-1',
            'designation' => 'Consultant Cardiologist',
        ]);

        // Patient > 89 years old with full PII populated
        $this->patient = Patient::query()->create([
            'mrn' => 'CHG-2026-009911',
            'status' => Patient::STATUS_ACTIVE,
            'full_name' => 'Zulfiqar Ali Khan',
            'father_or_spouse_name' => 'Sherbaz Khan',
            'sex' => 'male',
            'date_of_birth' => Carbon::now('UTC')->subYears(93)->format('Y-m-d'),
            'cnic_normalized' => '71501-1234567-9',
            'phone_primary' => '0345-9876543',
            'email' => 'zulfiqar@example.com',
            'address_line' => 'House 12, Jutial Road, Gilgit',
        ]);

        $this->encounter = Encounter::query()->create([
            'encounter_number' => 'ENC-2026-009911',
            'patient_id' => $this->patient->id,
            'department_id' => $opdDept->id,
            'class' => 'AMB',
            'status' => 'in_progress',
            'started_at' => Carbon::now('UTC'),
        ]);

        ClinicalNote::query()->create([
            'encounter_id' => $this->encounter->id,
            'patient_id' => $this->patient->id,
            'author_user_id' => $this->consultant->id,
            'note_type' => 'progress',
            'status' => 'draft',
            'history_of_present_illness' => 'Zulfiqar Ali Khan presented on 2026-11-01. Contact 0345-9876543, CNIC 71501-1234567-9. Chest pain on exertion.',
        ]);
    }

    public function test_phi_redaction_strips_all_safe_harbor_identifiers_and_generalizes_age(): void
    {
        $redactor = app(PhiRedactionService::class);
        $context = $redactor->buildDeidentifiedContext(
            $this->patient,
            'Summarize for Zulfiqar Ali Khan (MRN CHG-2026-009911, email zulfiqar@example.com)'
        );

        $serialized = json_encode($context) ?: '';

        $this->assertSame('90+', $context['age_years']);
        $this->assertStringStartsWith('PAT-', (string) $context['patient_session_token']);
        $this->assertArrayNotHasKey('mrn', $context);

        foreach ([
            'Zulfiqar',
            'Sherbaz',
            'CHG-2026-009911',
            '71501-1234567-9',
            '0345-9876543',
            'zulfiqar@example.com',
            'Jutial Road',
            '2026-11-01',
        ] as $forbiddenPhi) {
            $this->assertStringNotContainsString($forbiddenPhi, $serialized, "PHI leaked: {$forbiddenPhi}");
        }

        $this->assertStringContainsString('Chest pain on exertion.', $serialized);
    }

    public function test_lingsante_gateway_resolves_and_sends_zero_phi_to_external_endpoint(): void
    {
        config()->set('hmis.ai.enabled', true);
        config()->set('hmis.ai.provider', 'lingsante');
        config()->set('hmis.ai.lingsante.base_url', 'https://api.lingsante.example/v1');
        config()->set('hmis.ai.lingsante.api_key', 'test-secret-key');
        config()->set('hmis.ai.lingsante.text_model', 'LingSante-3.1-flash');
        config()->set('hmis.ai.lingsante.zero_retention', true);

        $this->assertInstanceOf(LingSanteAiGateway::class, app(AiGatewayInterface::class));

        Http::fake([
            'https://api.lingsante.example/v1/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => 'Elderly male (90+) with exertional chest pain. Recommend ECG & troponin review.',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $result = app(AiGovernanceService::class)->invokeDraftTool(
            actor: $this->consultant,
            toolName: 'summarize_patient_history',
            patient: $this->patient,
            additionalPrompt: 'Summarize cardiac history for Zulfiqar Ali Khan',
        );

        $this->assertTrue($result['allowed']);
        $this->assertSame('draft_generated', $result['status']);
        $this->assertStringStartsWith('[DRAFT — REQUIRES AUTHORIZED CLINICIAN REVIEW]', (string) $result['draft']);
        $this->assertStringContainsString('exertional chest pain', (string) $result['draft']);

        Http::assertSent(function (HttpRequest $request): bool {
            $body = $request->body();

            return $request->url() === 'https://api.lingsante.example/v1/chat/completions'
                && $request->hasHeader('X-Zero-Retention', 'true')
                && $request->hasHeader('Cache-Control', 'no-store')
                && ! str_contains($body, 'Zulfiqar')
                && ! str_contains($body, 'CHG-2026-009911')
                && ! str_contains($body, '71501-1234567-9')
                && ! str_contains($body, '0345-9876543');
        });
    }

    public function test_lingsante_gateway_handles_external_api_failure_gracefully(): void
    {
        config()->set('hmis.ai.enabled', true);
        config()->set('hmis.ai.provider', 'lingsante');
        config()->set('hmis.ai.lingsante.base_url', 'https://api.lingsante.example/v1');

        Http::fake([
            'https://api.lingsante.example/v1/chat/completions' => Http::response(['error' => 'Server error'], 503),
        ]);

        $result = app(AiGovernanceService::class)->invokeDraftTool(
            actor: $this->consultant,
            toolName: 'summarize_patient_history',
            patient: $this->patient,
        );

        $this->assertTrue($result['allowed']);
        $this->assertStringStartsWith('[DRAFT — REQUIRES AUTHORIZED CLINICIAN REVIEW]', (string) $result['draft']);
        $this->assertStringContainsString('HTTP 503', (string) $result['draft']);
    }
}
