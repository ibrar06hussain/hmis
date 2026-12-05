<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Billing\Models\BillingCategory;
use App\Modules\Billing\Models\ServiceTariff;
use App\Modules\Billing\Models\ServiceTariffCategoryRate;
use App\Modules\Billing\Services\TariffManagementService;
use App\Modules\Pharmacy\Models\Medication;
use Illuminate\Database\Seeder;

class PharmacyAndBillingCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $medications = [
            ['ASP-75', 'Aspirin', 'Loprin', 'Antiplatelet / Salicylate', 'tablet', '75 mg', 5.00, 1000, 100, false],
            ['CLOP-75', 'Clopidogrel', 'Lowplat', 'Antiplatelet / P2Y12 Inhibitor', 'tablet', '75 mg', 25.00, 800, 100, false],
            ['ATOR-40', 'Atorvastatin', 'Lipiget', 'Statin', 'tablet', '40 mg', 35.00, 600, 80, false],
            ['BISO-5', 'Bisoprolol', 'Concor', 'Beta-Blocker', 'tablet', '5 mg', 20.00, 500, 80, false],
            ['GTN-05', 'Glyceryl Trinitrate', 'Angised', 'Nitrate', 'sublingual', '0.5 mg', 10.00, 400, 50, false],
            ['RAMI-5', 'Ramipril', 'Tritace', 'ACE Inhibitor', 'capsule', '5 mg', 22.00, 500, 60, false],
            ['FURO-40', 'Furosemide', 'Lasix', 'Loop Diuretic', 'tablet', '40 mg', 8.00, 700, 100, false],
            ['HEP-5K', 'Unfractionated Heparin', 'Heparin', 'Anticoagulant', 'injection', '5000 IU/mL', 250.00, 200, 40, true],
            ['WARF-5', 'Warfarin', 'Coumadin', 'Vitamin K Antagonist Anticoagulant', 'tablet', '5 mg', 15.00, 300, 50, true],
            ['AMIO-200', 'Amiodarone', 'Cordarone', 'Class III Antiarrhythmic', 'tablet', '200 mg', 45.00, 250, 40, true],
        ];

        foreach ($medications as [$code, $generic, $brand, $class, $form, $strength, $price, $stock, $reorder, $highAlert]) {
            Medication::query()->firstOrCreate(
                ['code' => $code],
                [
                    'generic_name' => $generic,
                    'brand_name' => $brand,
                    'drug_class' => $class,
                    'dosage_form' => $form,
                    'strength' => $strength,
                    'unit_price_pkr' => $price,
                    'stock_quantity' => $stock,
                    'reorder_level' => $reorder,
                    'is_high_alert' => $highAlert,
                    'is_active' => true,
                ]
            );
        }

        // Seed government hospital patient billing categories
        $categories = [
            ['code' => 'public', 'name' => 'Public / General Patient', 'waiver' => 0.00, 'ref' => false, 'order' => 1],
            ['code' => 'private', 'name' => 'Private / Executive Patient', 'waiver' => 0.00, 'ref' => false, 'order' => 2],
            ['code' => 'govt_employee', 'name' => 'Government Employee', 'waiver' => 50.00, 'ref' => true, 'order' => 3],
            ['code' => 'poor', 'name' => 'Poor / Indigent Patient', 'waiver' => 100.00, 'ref' => true, 'order' => 4],
            ['code' => 'zakat', 'name' => 'Zakat Fund', 'waiver' => 100.00, 'ref' => true, 'order' => 5],
            ['code' => 'sehat_card', 'name' => 'Sehat Sahulat Card', 'waiver' => 100.00, 'ref' => true, 'order' => 6],
        ];

        $categoryMap = [];
        foreach ($categories as $cat) {
            $categoryMap[$cat['code']] = BillingCategory::query()->updateOrCreate(
                ['code' => $cat['code']],
                [
                    'name' => $cat['name'],
                    'default_waiver_percent' => $cat['waiver'],
                    'requires_reference' => $cat['ref'],
                    'is_active' => true,
                    'display_order' => $cat['order'],
                ]
            );
        }

        // Seed core service tariffs (Registration, Admission, Consultations, Operations, Procedures, Imaging, Labs, Other)
        $tariffs = [
            ['REG-OPD', 'Patient Registration Fee (OPD)', 'registration', 50.00, 'none', 0.00],
            ['REG-ER', 'Emergency Registration Fee', 'registration', 0.00, 'none', 0.00],
            ['ADM-IPD', 'IPD Patient Admission Fee', 'admission', 500.00, 'none', 0.00],
            ['OPD-CARD', 'Cardiology OPD Consultation', 'consultation', 200.00, 'none', 0.00],
            ['ER-TRIAGE', 'Cardiac Emergency Triage & Stabilization', 'consultation', 0.00, 'none', 0.00],
            ['LAB-TROP', 'High-Sensitivity Troponin I', 'lab', 1500.00, 'none', 0.00],
            ['LAB-LIPID', 'Fasting Lipid Profile', 'lab', 900.00, 'none', 0.00],
            ['IMG-ECG', '12-Lead Electrocardiogram (ECG)', 'imaging', 300.00, 'none', 0.00],
            ['IMG-TTE', 'Transthoracic Echocardiogram (TTE)', 'imaging', 2500.00, 'none', 0.00],
            ['IMG-CTCA', 'CT Coronary Angiography', 'imaging', 18000.00, 'none', 0.00],
            ['BED-CCU', 'Coronary Care Unit (CCU) Bed — Per Day', 'bed_day', 3000.00, 'none', 0.00],
            ['BED-GEN', 'Cardiology Ward Bed — Per Day', 'bed_day', 800.00, 'none', 0.00],
            ['PROC-CATH', 'Diagnostic Coronary Angiography', 'procedure', 25000.00, 'none', 0.00],
            ['PROC-PCI', 'Coronary Angioplasty / Stenting (PCI)', 'procedure', 85000.00, 'none', 0.00],
            ['PROC-DIAL', 'Hemodialysis Session', 'procedure', 3500.00, 'none', 0.00],
            ['OP-CABG', 'Coronary Artery Bypass Grafting (CABG Operation)', 'operation', 250000.00, 'none', 0.00],
            ['OP-VALVE', 'Cardiac Valve Replacement Surgery', 'operation', 220000.00, 'none', 0.00],
            ['OTH-AMB', 'Hospital Ambulance Service', 'other', 1500.00, 'none', 0.00],
            ['OTH-CERT', 'Medical Certificate / Fitness Report', 'other', 300.00, 'none', 0.00],
        ];

        $tariffMap = [];
        foreach ($tariffs as [$code, $name, $category, $price, $shareType, $shareValue]) {
            $tariffMap[$code] = ServiceTariff::query()->updateOrCreate(
                ['code' => $code],
                [
                    'name' => $name,
                    'category' => $category,
                    'unit_price_pkr' => $price,
                    'doctor_share_type' => $shareType,
                    'doctor_share_value' => $shareValue,
                    'is_active' => true,
                ]
            );
        }

        // Sync all active Wards (14 wards), Lab Tests, and Medications into unified tariffs
        app(TariffManagementService::class)->syncCatalogTariffs();

        // Seed representative Private-category overrides with Doctor's Share splits (Public/Zakat stay at 0% share)
        $privateCat = $categoryMap['private'] ?? null;
        if ($privateCat !== null) {
            $privateOverrides = [
                'OPD-CARD' => [1500.00, 'percentage', 40.00],
                'PROC-CATH' => [45000.00, 'percentage', 30.00],
                'OP-CABG' => [400000.00, 'percentage', 30.00],
            ];

            foreach ($privateOverrides as $tariffCode => [$overridePrice, $shareType, $shareVal]) {
                $tariff = $tariffMap[$tariffCode] ?? ServiceTariff::query()->where('code', $tariffCode)->first();
                if ($tariff !== null) {
                    ServiceTariffCategoryRate::query()->firstOrCreate(
                        [
                            'service_tariff_id' => $tariff->id,
                            'billing_category_id' => $privateCat->id,
                        ],
                        [
                            'override_price_pkr' => $overridePrice,
                            'doctor_share_type' => $shareType,
                            'doctor_share_value' => $shareVal,
                        ]
                    );
                }
            }
        }
    }
}
