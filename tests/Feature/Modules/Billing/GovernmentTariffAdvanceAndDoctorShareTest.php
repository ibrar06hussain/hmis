<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Billing;

use App\Models\User;
use App\Modules\Billing\Models\BillingCategory;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\PatientAdvance;
use App\Modules\Billing\Models\ServiceTariff;
use App\Modules\Billing\Services\PatientAdvanceService;
use App\Modules\Lis\Models\LabTestCatalog;
use App\Modules\Patient\Models\Patient;
use App\Modules\Pharmacy\Models\Medication;
use Database\Seeders\HospitalOrganizationSeeder;
use Database\Seeders\LabAndImagingCatalogSeeder;
use Database\Seeders\PharmacyAndBillingCatalogSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class GovernmentTariffAdvanceAndDoctorShareTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $billingOfficer;

    private User $consultant;

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(HospitalOrganizationSeeder::class);
        $this->seed(LabAndImagingCatalogSeeder::class);
        $this->seed(PharmacyAndBillingCatalogSeeder::class);

        $this->admin = User::query()->create([
            'name' => 'Hospital Admin',
            'username' => 'tariff_admin',
            'email' => 'tariff.admin@gch.test',
            'password' => Hash::make('Password123!'),
            'is_active' => true,
        ]);
        $this->admin->assignRole('administrator');

        $this->billingOfficer = User::query()->create([
            'name' => 'Billing Cashier',
            'username' => 'tariff_cashier',
            'email' => 'tariff.cashier@gch.test',
            'password' => Hash::make('Password123!'),
            'is_active' => true,
        ]);
        $this->billingOfficer->assignRole('billing_officer');

        $this->consultant = User::query()->create([
            'name' => 'Dr. Senior Cardiologist',
            'username' => 'tariff_doc',
            'email' => 'tariff.doc@gch.test',
            'password' => Hash::make('Password123!'),
            'is_active' => true,
        ]);
        $this->consultant->assignRole('consultant');

        $this->patient = Patient::query()->create([
            'mrn' => 'CHG-2026-008811',
            'status' => Patient::STATUS_ACTIVE,
            'full_name' => 'Tariq Mehmood',
            'sex' => 'male',
            'date_of_birth' => '1975-06-15',
        ]);
    }

    public function test_only_admin_can_manage_tariffs_and_sync_catalog_prices(): void
    {
        // Billing officer cannot access Admin Rate Master (strict role separation)
        $this->actingAs($this->billingOfficer)
            ->get(route('billing.tariffs.index'))
            ->assertForbidden();

        // Admin can access Rate Master and see synced 14 ward rents
        $this->actingAs($this->admin)
            ->get(route('billing.tariffs.index'))
            ->assertOk()
            ->assertSee('Admin Tariff')
            ->assertSee('Private Rooms');

        // Updating a lab-linked tariff syncs back to lab_test_catalog.price_pkr
        $labTariff = ServiceTariff::query()->whereNotNull('lab_test_catalog_id')->firstOrFail();
        $this->actingAs($this->admin)
            ->post(route('billing.tariffs.store'), [
                'id' => $labTariff->id,
                'code' => $labTariff->code,
                'name' => $labTariff->name,
                'category' => 'lab',
                'unit_price_pkr' => 1750,
                'doctor_share_type' => 'none',
                'doctor_share_value' => 0,
            ])
            ->assertRedirect();

        $this->assertEquals(1750.0, (float) LabTestCatalog::query()->findOrFail($labTariff->lab_test_catalog_id)->price_pkr);

        // Updating a medication-linked tariff syncs back to medications.unit_price_pkr
        $medTariff = ServiceTariff::query()->whereNotNull('medication_id')->firstOrFail();
        $this->actingAs($this->admin)
            ->post(route('billing.tariffs.store'), [
                'id' => $medTariff->id,
                'code' => $medTariff->code,
                'name' => $medTariff->name,
                'category' => 'pharmacy',
                'unit_price_pkr' => 88.50,
                'doctor_share_type' => 'none',
                'doctor_share_value' => 0,
            ])
            ->assertRedirect();

        $this->assertEquals(88.5, (float) Medication::query()->findOrFail($medTariff->medication_id)->unit_price_pkr);
    }

    public function test_hybrid_category_pricing_reference_enforcement_and_doctor_share_report(): void
    {
        $opdTariff = ServiceTariff::query()->where('code', 'OPD-CARD')->firstOrFail(); // Base 200; Private override 1500 (40% doctor share)
        $ecgTariff = ServiceTariff::query()->where('code', 'IMG-ECG')->firstOrFail(); // Base 300; no override

        // 1. Government employee category requires reference note
        $this->actingAs($this->billingOfficer)
            ->post(route('billing.invoices.store'), [
                'patient_id' => $this->patient->id,
                'billing_category' => 'govt_employee',
                'items' => [
                    ['tariff_id' => $ecgTariff->id, 'quantity' => 1],
                ],
            ])
            ->assertSessionHasErrors('invoice');

        // 2. With Employee ID reference -> automatic 50% Govt Employee waiver applies (300 -> 150)
        $this->actingAs($this->billingOfficer)
            ->post(route('billing.invoices.store'), [
                'patient_id' => $this->patient->id,
                'billing_category' => 'govt_employee',
                'exemption_reason' => 'GB Govt Emp ID #GB-4421',
                'items' => [
                    ['tariff_id' => $ecgTariff->id, 'quantity' => 1],
                ],
            ])
            ->assertRedirect(route('billing.index'));

        $govtInvoice = Invoice::query()->latest('id')->firstOrFail();
        $this->assertEquals(300.0, $govtInvoice->subtotal_pkr);
        $this->assertEquals(150.0, $govtInvoice->exemption_pkr);
        $this->assertEquals(150.0, $govtInvoice->net_payable_pkr);

        // 3. Private multi-item invoice uses Private override (1500) + snapshots 40% Doctor Share (600)
        $this->actingAs($this->billingOfficer)
            ->post(route('billing.invoices.store'), [
                'patient_id' => $this->patient->id,
                'billing_category' => 'private',
                'items' => [
                    [
                        'tariff_id' => $opdTariff->id,
                        'quantity' => 1,
                        'performing_doctor_user_id' => $this->consultant->id,
                    ],
                    [
                        'tariff_id' => $ecgTariff->id,
                        'quantity' => 2,
                    ],
                ],
            ])
            ->assertRedirect(route('billing.index'));

        $privateInvoice = Invoice::query()->latest('id')->firstOrFail();
        $this->assertEquals(2100.0, $privateInvoice->subtotal_pkr); // 1500 + (300*2)
        $this->assertEquals(0.0, $privateInvoice->exemption_pkr);
        $this->assertEquals(2100.0, $privateInvoice->net_payable_pkr);

        $opdItem = $privateInvoice->items()->where('service_tariff_id', $opdTariff->id)->firstOrFail();
        $this->assertEquals(1500.0, $opdItem->unit_price_pkr);
        $this->assertEquals(600.0, $opdItem->doctor_share_pkr); // 40% of 1500
        $this->assertEquals(900.0, $opdItem->hospital_share_pkr);

        // Pay invoice -> Doctor Share Payable Report reflects PKR 600 for consultant
        $this->actingAs($this->billingOfficer)
            ->post(route('billing.invoices.pay', $privateInvoice), [
                'amount_pkr' => 2100,
                'payment_method' => 'cash',
            ])
            ->assertRedirect(route('billing.index'));

        $this->actingAs($this->billingOfficer)
            ->get(route('billing.doctor-shares.index'))
            ->assertOk()
            ->assertSee('Dr. Senior Cardiologist')
            ->assertSee('600.00');

        // Official bilingual receipt renders with offline QR SVG
        $this->actingAs($this->billingOfficer)
            ->get(route('billing.invoices.receipt', $privateInvoice))
            ->assertOk()
            ->assertSee($privateInvoice->invoice_number)
            ->assertSee('<svg', false);

        // 4. Zakat category auto-waives 100% when reference is supplied
        $zakatCategory = BillingCategory::resolveByCode('zakat');
        $this->assertNotNull($zakatCategory);
        $this->actingAs($this->billingOfficer)
            ->post(route('billing.invoices.store'), [
                'patient_id' => $this->patient->id,
                'billing_category' => 'zakat',
                'exemption_reason' => 'District Zakat Committee Slip #ZK-991',
                'items' => [
                    ['tariff_id' => $opdTariff->id, 'quantity' => 1, 'performing_doctor_user_id' => $this->consultant->id],
                ],
            ])
            ->assertRedirect(route('billing.index'));

        $zakatInvoice = Invoice::query()->latest('id')->firstOrFail();
        $this->assertSame(Invoice::STATUS_PAID, $zakatInvoice->status);
        $this->assertEquals(0.0, $zakatInvoice->net_payable_pkr);
        $this->assertEquals(0.0, (float) $zakatInvoice->items()->firstOrFail()->doctor_share_pkr);
    }

    public function test_patient_advance_deposit_apply_refund_and_immutability(): void
    {
        $ecgTariff = ServiceTariff::query()->where('code', 'IMG-ECG')->firstOrFail(); // 300
        $advanceService = app(PatientAdvanceService::class);

        // 1. Collect PKR 5000 advance deposit
        $this->actingAs($this->billingOfficer)
            ->post(route('billing.advances.store'), [
                'patient_id' => $this->patient->id,
                'amount_pkr' => 5000,
                'payment_method' => 'cash',
                'reference_note' => 'IPD admission deposit',
            ])
            ->assertRedirect(route('billing.index'));

        $this->assertEquals(5000.0, $advanceService->getPatientBalance($this->patient));

        // 2. Pending charges JSON endpoint returns advance balance
        $this->actingAs($this->billingOfficer)
            ->getJson(route('billing.patients.pending-charges', $this->patient))
            ->assertOk()
            ->assertJson(['advance_balance_pkr' => 5000]);

        // 3. Issue invoice for 2x ECG (600) and apply PKR 600 from advance immediately
        $this->actingAs($this->billingOfficer)
            ->post(route('billing.invoices.store'), [
                'patient_id' => $this->patient->id,
                'billing_category' => 'public',
                'apply_advance_pkr' => 600,
                'items' => [
                    ['tariff_id' => $ecgTariff->id, 'quantity' => 2],
                ],
            ])
            ->assertRedirect(route('billing.index'));

        $invoice = Invoice::query()->latest('id')->firstOrFail();
        $this->assertSame(Invoice::STATUS_PAID, $invoice->status);
        $this->assertEquals(600.0, $invoice->paid_pkr);
        $this->assertEquals(0.0, $invoice->balance_pkr);
        $this->assertEquals(4400.0, $advanceService->getPatientBalance($this->patient));

        // 4. Refund PKR 2000 -> remaining balance PKR 2400
        $this->actingAs($this->billingOfficer)
            ->post(route('billing.advances.refund'), [
                'patient_id' => $this->patient->id,
                'amount_pkr' => 2000,
                'payment_method' => 'cash',
                'reason' => 'Excess advance refunded on discharge',
            ])
            ->assertRedirect(route('billing.index'));

        $this->assertEquals(2400.0, $advanceService->getPatientBalance($this->patient));

        // 5. Over-refund (> 2400) MUST be blocked
        $this->actingAs($this->billingOfficer)
            ->post(route('billing.advances.refund'), [
                'patient_id' => $this->patient->id,
                'amount_pkr' => 3000,
                'payment_method' => 'cash',
                'reason' => 'Attempted over-refund',
            ])
            ->assertSessionHasErrors('advance');

        // 6. PatientAdvance rows are strictly immutable
        $entry = PatientAdvance::query()->firstOrFail();
        try {
            $entry->amount_pkr = 1.0;
            $entry->save();
            $this->fail('Expected LogicException when mutating PatientAdvance.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }
    }
}
