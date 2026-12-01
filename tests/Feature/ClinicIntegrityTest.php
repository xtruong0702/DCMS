<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\ContactInquiry;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Invoice;
use App\Models\MedicalRecord;
use App\Models\Medicine;
use App\Models\Patient;
use App\Models\Role;
use App\Models\Service;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ClinicIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_does_not_create_demo_accounts_or_change_admin_password(): void
    {
        $this->get('/login')->assertOk();
        $this->assertDatabaseCount('users', 0);

        $admin = $this->account('Admin', ['email' => 'admin@smile.com']);
        $patient = $this->account('Patient');
        $this->patient($patient);
        $hash = Hash::make('unique-test-password');
        $admin->update(['password' => $hash]);

        $this->get('/patient/login')->assertOk();
        $this->assertSame($hash, $admin->fresh()->password);
    }

    public function test_disabled_session_loses_access_to_notifications(): void
    {
        $staff = $this->account('Receptionist');
        $this->actingAs($staff)->get('/notifications')->assertOk();
        $staff->update(['is_active' => false]);

        $this->get('/notifications')->assertRedirect(route('patient.login'));
        $this->assertGuest();
    }

    public function test_admin_stock_failure_rolls_back_invoice_payment_and_all_stock_deductions(): void
    {
        $admin = $this->account('Admin');
        $patient = $this->patient($this->account('Patient'));
        $available = Medicine::create(['name' => 'Fixture available', 'unit' => 'unit', 'price' => 1000, 'stock_quantity' => 2]);
        $empty = Medicine::create(['name' => 'Fixture empty', 'unit' => 'unit', 'price' => 1000, 'stock_quantity' => 0]);

        $this->actingAs($admin)->post('/admin/invoices', [
            'patient_id' => $patient->id, 'status' => 'paid',
            'items' => [['medicine_id' => $available->id, 'quantity' => 1], ['medicine_id' => $empty->id, 'quantity' => 1]],
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(2, (int) $available->fresh()->stock_quantity);
    }

    public function test_reception_cannot_reduce_invoice_below_money_collected(): void
    {
        $staff = $this->account('Receptionist');
        $patient = $this->patient($this->account('Patient'));
        $service = $this->service();
        $invoice = $this->invoice($patient);

        $this->actingAs($staff)->post("/receptionist/invoices/{$invoice->id}/pay", [
            'payment_method' => 'cash', 'amount' => 40000,
        ])->assertSessionHas('success');

        $this->patch("/receptionist/invoices/{$invoice->id}", [
            'items' => [['service_id' => $service->id, 'quantity' => 1]], 'discount' => 100000,
        ])->assertSessionHas('error');

        $this->assertSame(100000, (int) $invoice->fresh()->final_amount);
    }

    public function test_doctor_completion_settles_a_free_invoice_without_a_receipt(): void
    {
        $user = $this->account('Doctor');
        $doctor = Doctor::create(['user_id' => $user->id]);
        $patient = $this->patient($this->account('Patient'));
        $service = $this->service();
        $service->update(['price' => 0]);
        $visit = Appointment::create([
            'doctor_id' => $doctor->id, 'patient_id' => $patient->id, 'service_id' => $service->id,
            'appointment_time' => now(), 'status' => 'in_progress',
        ]);

        $this->actingAs($user)->post(route('doctor.consultations.complete', $visit))->assertSessionHas('success');
        $this->post(route('doctor.consultations.complete', $visit))->assertSessionHas('success');

        $invoice = Invoice::where('appointment_id', $visit->id)->sole();
        $this->assertSame('completed', $visit->fresh()->status);
        $this->assertSame('paid', $invoice->status);
        $this->assertEquals(0, $invoice->final_amount);
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame($service->id, $invoice->details()->sole()->service_id);
    }

    public function test_restoring_doctor_items_preserves_partial_receipts_and_can_settle_the_balance(): void
    {
        $staff = $this->account('Receptionist');
        $patient = $this->patient($this->account('Patient'));
        $service = $this->service();
        $service->update(['price' => 20000]);
        $bookedService = Service::create([
            'service_code' => 'BOOKED', 'name' => 'Booked service', 'price' => 10000, 'duration_minutes' => 30,
        ]);
        SystemSetting::create(['setting_key' => 'vat_percentage', 'setting_value' => '0']);
        $visit = Appointment::create([
            'patient_id' => $patient->id, 'service_id' => $bookedService->id,
            'appointment_time' => now(), 'status' => 'completed',
        ]);
        $record = MedicalRecord::create(['appointment_id' => $visit->id, 'patient_id' => $patient->id]);
        $record->details()->create(['service_id' => $service->id, 'quantity' => 1]);
        $invoice = $this->invoice($patient);
        $invoice->update(['appointment_id' => $visit->id]);
        $original = $invoice->details()->create([
            'item_name' => 'Original fixture', 'unit_price' => 100000, 'quantity' => 1, 'total_price' => 100000,
        ]);
        $this->actingAs($staff)->post(route('receptionist.invoices.pay', $invoice), [
            'payment_method' => 'cash', 'amount' => 40000,
        ])->assertSessionHas('success');

        $url = route('receptionist.invoices.reset-from-doctor', $invoice);
        $this->post($url)->assertSessionHas('error');
        $this->assertEquals(100000, $invoice->fresh()->final_amount);
        $this->assertSame($original->id, $invoice->details()->sole()->id);

        $service->update(['price' => 30000]);
        $this->post($url)->assertRedirect(route('receptionist.invoices.show', $invoice))->assertSessionHas('success');
        $this->assertEquals(40000, $invoice->fresh()->final_amount);
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertEqualsCanonicalizing([$bookedService->id, $service->id], $invoice->details()->pluck('service_id')->all());
        $this->assertEquals(40000, $invoice->payments()->sole()->amount);
    }

    public function test_admin_can_settle_an_unpaid_invoice_without_creating_a_duplicate_receipt(): void
    {
        $admin = $this->account('Admin');
        $invoice = $this->invoice($this->patient($this->account('Patient')));
        $service = $this->service();
        $payload = ['status' => 'paid', 'items' => [['service_id' => $service->id, 'quantity' => 1]]];

        $this->actingAs($admin)->patch("/admin/invoices/{$invoice->id}", $payload)->assertSessionHas('success');
        $this->patch("/admin/invoices/{$invoice->id}", $payload)->assertSessionHas('error');
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame(1, $invoice->payments()->count());
    }

    public function test_opening_legacy_invoice_pages_does_not_reprice_or_seed_the_invoice(): void
    {
        $admin = $this->account('Admin');
        $staff = $this->account('Receptionist');
        $patient = $this->patient($this->account('Patient'));
        $service = $this->service();
        $service->update(['price' => 20000]);
        $visit = Appointment::create([
            'patient_id' => $patient->id, 'appointment_time' => now(), 'status' => 'completed',
        ]);
        $record = MedicalRecord::create(['appointment_id' => $visit->id, 'patient_id' => $patient->id]);
        $record->details()->create(['service_id' => $service->id, 'quantity' => 1]);
        $invoice = $this->invoice($patient);
        $invoice->update(['appointment_id' => $visit->id]);
        $invoice->payments()->create(['payment_method' => 'cash', 'amount' => 40000, 'status' => 'completed']);
        $serviceCount = Service::count();
        $medicineCount = Medicine::count();

        $this->actingAs($staff)->get(route('receptionist.invoices.show', $invoice))->assertOk();
        $this->assertEquals(100000, $invoice->fresh()->final_amount);
        $this->assertDatabaseCount('invoice_details', 0);

        $this->actingAs($admin)->get(route('admin.invoices.edit', $invoice))->assertOk();
        $this->assertEquals(100000, $invoice->fresh()->final_amount);
        $this->assertDatabaseCount('invoice_details', 0);
        $this->assertDatabaseCount('services', $serviceCount);
        $this->assertDatabaseCount('medicines', $medicineCount);
        $this->assertEquals(40000, $invoice->payments()->sole()->amount);
    }

    public function test_doctor_cannot_remove_a_service_if_it_would_drop_the_invoice_below_collections(): void
    {
        $user = $this->account('Doctor');
        $doctor = Doctor::create(['user_id' => $user->id]);
        $staff = $this->account('Receptionist');
        $patient = $this->patient($this->account('Patient'));
        $service = $this->service();
        $visit = Appointment::create([
            'doctor_id' => $doctor->id, 'patient_id' => $patient->id,
            'appointment_time' => now(), 'status' => 'completed',
        ]);
        $record = MedicalRecord::create([
            'appointment_id' => $visit->id, 'doctor_id' => $doctor->id, 'patient_id' => $patient->id,
        ]);
        $detail = $record->details()->create(['service_id' => $service->id, 'quantity' => 1]);
        $invoice = $this->invoice($patient);
        $invoice->update(['appointment_id' => $visit->id]);
        $line = $invoice->details()->create([
            'service_id' => $service->id, 'item_name' => 'Dịch vụ/Thủ thuật: Fixture service',
            'unit_price' => 100000, 'quantity' => 1, 'total_price' => 100000,
        ]);
        $this->actingAs($staff)->post(route('receptionist.invoices.pay', $invoice), [
            'payment_method' => 'cash', 'amount' => 40000,
        ])->assertSessionHas('success');

        $this->actingAs($user)->delete(route('doctor.medical-records.services.destroy', $detail))->assertSessionHas('error');
        $this->assertDatabaseHas('medical_record_details', ['id' => $detail->id]);
        $this->assertSame($line->id, $invoice->details()->sole()->id);
        $this->assertEquals(100000, $invoice->fresh()->final_amount);
        $this->assertEquals(40000, $invoice->payments()->sole()->amount);
    }

    public function test_removing_a_prescription_item_settles_an_invoice_when_its_remaining_cost_is_covered(): void
    {
        $user = $this->account('Doctor');
        $doctor = Doctor::create(['user_id' => $user->id]);
        $staff = $this->account('Receptionist');
        $patient = $this->patient($this->account('Patient'));
        $medicine = Medicine::create(['name' => 'Fixture medicine', 'unit' => 'unit', 'price' => 60000, 'stock_quantity' => 5]);
        SystemSetting::create(['setting_key' => 'vat_percentage', 'setting_value' => '0']);
        $visit = Appointment::create([
            'doctor_id' => $doctor->id, 'patient_id' => $patient->id,
            'appointment_time' => now(), 'status' => 'completed',
        ]);
        $record = MedicalRecord::create([
            'appointment_id' => $visit->id, 'doctor_id' => $doctor->id, 'patient_id' => $patient->id,
        ]);
        $prescription = $record->prescription()->create();
        $invoice = $this->invoice($patient);
        $invoice->update(['appointment_id' => $visit->id, 'total_amount' => 40000, 'final_amount' => 40000]);
        $invoice->details()->create(['item_name' => 'Consultation', 'unit_price' => 40000, 'quantity' => 1, 'total_price' => 40000]);
        $this->actingAs($user)->post(route('doctor.prescriptions.store'), [
            'prescription_id' => $prescription->id, 'medicine_id' => $medicine->id,
            'medicine_name' => $medicine->name, 'quantity' => 1,
        ])->assertSessionHas('success');
        $this->assertEquals(4, $medicine->fresh()->stock_quantity);
        $this->actingAs($staff)->post(route('receptionist.invoices.pay', $invoice), [
            'payment_method' => 'cash', 'amount' => 40000,
        ])->assertSessionHas('success');

        $this->actingAs($user)->delete(route('doctor.prescriptions.destroy', $prescription->details()->sole()))
            ->assertSessionHas('success');
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertEquals(40000, $invoice->fresh()->final_amount);
        $this->assertEquals(40000, $invoice->payments()->sole()->amount);
        $this->assertEquals(5, $medicine->fresh()->stock_quantity);
        $this->assertDatabaseCount('prescription_details', 0);
    }

    public function test_sepay_retry_over_alias_does_not_duplicate_a_partial_receipt(): void
    {
        config(['services.sepay.api_key' => 'fixture-token-only']);
        $invoice = $this->invoice($this->patient($this->account('Patient')));
        $payload = ['content' => $invoice->invoice_code, 'transferAmount' => 50000, 'referenceCode' => 'fixture-receipt'];
        $headers = ['X-Api-Key' => 'fixture-token-only'];

        $this->postJson('/api/webhooks/sepay', $payload, $headers)->assertOk();
        $this->postJson('/api/payment/webhook', $payload, $headers)->assertOk()->assertJsonPath('status', 'unpaid');
        $this->assertSame(1, $invoice->payments()->count());
    }

    public function test_synthetic_payos_signature_and_provider_result_are_checked(): void
    {
        $key = 'local-checksum-fixture';
        config(['services.payos.checksum_key' => $key]);
        $invoice = $this->invoice($this->patient($this->account('Patient')));
        $data = ['amount' => 100000, 'code' => '01', 'description' => $invoice->invoice_code, 'reference' => 'local-provider-fixture'];
        $fields = fn (array $values) => collect($values)->map(fn ($value, $field) => "$field=$value")->implode('&');

        $this->postJson('/api/webhooks/payos', [
            'success' => false, 'code' => '01', 'data' => $data, 'signature' => hash_hmac('sha256', $fields($data), $key),
        ])->assertOk();
        $this->assertSame(0, $invoice->payments()->count());

        $data['code'] = '00';
        $this->postJson('/api/webhooks/payos', [
            'success' => true, 'code' => '00', 'data' => $data, 'signature' => hash_hmac('sha256', $fields($data), $key),
        ])->assertOk()->assertJsonPath('status', 'paid');
        $this->assertSame(1, $invoice->payments()->count());
    }

    public function test_a_second_contact_resolution_keeps_the_first_staff_attribution(): void
    {
        $first = $this->account('Receptionist', ['name' => 'First staff fixture']);
        $second = $this->account('Receptionist', ['name' => 'Second staff fixture']);
        $inquiry = ContactInquiry::create([
            'id' => 'fixture-inquiry', 'name' => 'Fixture contact', 'phone' => '0900000111',
            'message' => 'Fixture message', 'status' => 'pending',
        ]);
        $url = "/contact-inquiries/{$inquiry->id}/resolve";

        $this->actingAs($first)->patch($url)->assertSessionHas('success');
        $this->actingAs($second)->patch($url)->assertSessionHas('error');
        $this->assertSame($first->name, $inquiry->fresh()->resolved_by);
    }

    public function test_booking_rejects_time_off_and_preserves_a_booked_duration_after_catalog_edit(): void
    {
        $doctor = Doctor::create(['user_id' => $this->account('Doctor')->id]);
        $user = $this->account('Patient');
        $patient = $this->patient($user);
        $service = $this->service();
        $day = today()->addDays(2);
        DoctorSchedule::create([
            'doctor_id' => $doctor->id, 'date' => $day->toDateString(), 'shift' => 'morning', 'start_time' => '08:00:00',
            'end_time' => '12:00:00', 'status' => 'time_off',
        ]);

        $payload = ['name' => $patient->name, 'phone' => $patient->phone, 'doctor_id' => $doctor->id, 'service_id' => $service->id];
        $this->actingAs($user)->post('/dat-lich', $payload + [
            'appointment_time' => $day->copy()->setTime(10, 0)->toDateTimeString(),
        ])->assertSessionHas('errors');
        $this->post('/dat-lich', $payload + [
            'appointment_time' => $day->copy()->setTime(13, 0)->toDateTimeString(),
        ])->assertSessionHas('success');

        $service->update(['duration_minutes' => 90]);
        $this->assertSame(30, Appointment::firstOrFail()->scheduledDuration());
        $this->assertSame('13:30', Appointment::getDoctorBusySlots($doctor->id, $day->toDateString())[1]['end']);
    }

    public function test_chat_directions_follow_the_configured_clinic_address(): void
    {
        config(['services.gemini.api_key' => '']);
        SystemSetting::create(['setting_key' => 'clinic_address', 'setting_value' => '123 Fixture Street']);

        $response = $this->postJson('/api/ai-assistant/chat', ['message' => 'dia chi'])
            ->assertOk()->assertJsonPath('engine', 'clinic-ai');

        $this->assertStringContainsString('123 Fixture Street', urldecode($response->json('actions.0.url')));
    }

    public function test_chat_preserves_the_requested_schedule_date_in_both_formats(): void
    {
        config(['services.gemini.api_key' => 'fixture-key']);
        Http::preventStrayRequests();
        $doctor = Doctor::create(['user_id' => $this->account('Doctor', ['name' => 'Bác sĩ Quang'])->id]);

        foreach (['17/12/2032', '2032-12-17'] as $date) {
            $response = $this->postJson('/api/ai-assistant/chat', ['message' => "Lịch trống bác sĩ Quang ngày {$date}"])
                ->assertOk()->assertJsonPath('engine', 'clinic-ai')
                ->assertJsonPath('actions.0.url', route('public.booking', ['doctor_id' => $doctor->id, 'date' => '2032-12-17']));
            $this->assertStringContainsString('17/12/2032', $response->json('reply'));
        }

        $this->postJson('/api/ai-assistant/chat', ['message' => 'Lịch trống ngày 7/12/2032'])
            ->assertOk()->assertJsonPath('actions.0.url', route('public.booking', ['date' => '2032-12-07']));
        $this->postJson('/api/ai-assistant/chat', ['message' => 'Lịch trống ngày 31/02/2032'])
            ->assertOk()->assertJsonPath('actions', []);
    }

    public function test_chat_reports_no_availability_when_time_off_covers_the_clinic_day(): void
    {
        config(['services.gemini.api_key' => '']);
        $doctor = Doctor::create(['user_id' => $this->account('Doctor', ['name' => 'Bác sĩ Quang'])->id]);
        foreach ([['morning', '08:00:00', '12:00:00'], ['afternoon', '12:00:00', '20:00:00']] as [$shift, $start, $end]) {
            DoctorSchedule::create([
                'doctor_id' => $doctor->id, 'date' => '2032-12-17', 'shift' => $shift,
                'start_time' => $start, 'end_time' => $end, 'status' => 'time_off',
            ]);
        }

        $response = $this->postJson('/api/ai-assistant/chat', ['message' => 'Lịch trống bác sĩ Quang ngày 17/12/2032'])
            ->assertOk()->assertJsonPath('actions.0.url', route('public.booking', ['date' => '2032-12-17']));
        $this->assertStringContainsString('không còn khung giờ đặt lịch', $response->json('reply'));
    }

    public function test_cash_report_uses_receipt_date_and_subtracts_partial_payments_from_debt(): void
    {
        $admin = $this->account('Admin');
        $patient = $this->patient($this->account('Patient'));
        $old = $this->invoice($patient);
        $old->update(['created_at' => '2032-01-30 12:00:00']);
        $old->payments()->create(['payment_method' => 'cash', 'amount' => 100000, 'created_at' => '2032-02-01 12:00:00']);
        $old->update(['status' => 'paid']);
        $current = Invoice::create([
            'patient_id' => $patient->id, 'invoice_code' => 'HDPARTIAL', 'total_amount' => 100000,
            'final_amount' => 100000, 'status' => 'unpaid', 'created_at' => '2032-02-15 12:00:00',
        ]);
        $current->payments()->create(['payment_method' => 'cash', 'amount' => 40000, 'created_at' => '2032-02-15 12:00:00']);

        $this->actingAs($admin)->get('/admin/reports?month=2&year=2032')->assertOk()
            ->assertViewHas('totalRevenue', fn ($amount) => (int) $amount === 140000)
            ->assertViewHas('unpaidAmount', fn ($amount) => (int) $amount === 60000);
        $csv = $this->get('/admin/reports/export?month=2&year=2032')->assertOk()->streamedContent();
        $this->assertStringContainsString('01/02/2032', $csv);
        $this->assertStringContainsString('15/02/2032', $csv);
    }

    public function test_invoice_shows_recorded_vat_without_showing_a_default_bank_account(): void
    {
        $user = $this->account('Patient');
        $invoice = $this->invoice($this->patient($user));
        $invoice->update(['vat_amount' => 8000, 'final_amount' => 108000]);
        SystemSetting::create(['setting_key' => 'vat_percentage', 'setting_value' => '10']);
        SystemSetting::create(['setting_key' => 'bank_id', 'setting_value' => 'VCB']);

        $this->actingAs($user)->get("/patient/invoices/{$invoice->id}")->assertOk()
            ->assertSee('VAT (8%)')->assertDontSee('img.vietqr.io/image/');
    }

    public function test_patient_record_links_to_its_prescription_instead_of_the_record_id(): void
    {
        $user = $this->account('Patient');
        $patient = $this->patient($user);
        $record = new MedicalRecord(['patient_id' => $patient->id, 'treatment_plan' => 'Fixture treatment plan']);
        $record->forceFill(['id' => 1001])->save();
        $prescription = $record->prescription()->create();
        $prescription->details()->create(['medicine_name' => 'Fixture item', 'quantity' => 1]);

        $this->actingAs($user)->get("/patient/medical-records/{$record->id}")->assertOk()
            ->assertSee('Fixture treatment plan')->assertSee(route('patient.prescriptions.show', $prescription->id));
    }

    private function account(string $role, array $attributes = []): User
    {
        return User::factory()->create($attributes + [
            'role_id' => Role::firstOrCreate(['name' => $role])->id,
        ]);
    }

    private function patient(User $user): Patient
    {
        return $user->patient()->create([
            'patient_code' => 'BN-FIXTURE-' . $user->id, 'name' => $user->name, 'phone' => '0900000000',
        ]);
    }

    private function service(): Service
    {
        return Service::create([
            'service_code' => 'FIXTURE', 'name' => 'Fixture service', 'price' => 100000, 'duration_minutes' => 30,
        ]);
    }

    private function invoice(Patient $patient): Invoice
    {
        return Invoice::create([
            'patient_id' => $patient->id, 'invoice_code' => 'HDFIXTURE', 'total_amount' => 100000,
            'final_amount' => 100000, 'status' => 'unpaid',
        ]);
    }
}
