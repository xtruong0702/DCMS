<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Invoice;
use App\Models\MedicalRecord;
use App\Models\Medicine;
use App\Models\Patient;
use App\Models\Role;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ClinicWorkflowRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function account(string $role): User
    {
        return User::factory()->create(['role_id' => Role::firstOrCreate(['name' => $role])->id]);
    }

    private function scenario(): array
    {
        $patientUser = $this->account('Patient');
        $patient = $patientUser->patient()->create(['patient_code' => 'BN-AUDIT', 'name' => 'Audit Patient', 'phone' => '0900000999']);
        $doctorUser = $this->account('Doctor');
        $doctor = Doctor::create(['user_id' => $doctorUser->id]);
        $staff = $this->account('Receptionist');
        $admin = $this->account('Admin');
        $service = Service::create(['service_code' => 'AUDIT', 'name' => 'Audit visit', 'price' => 100000, 'duration_minutes' => 30, 'is_active' => true]);

        return [$patientUser, $patient, $doctorUser, $doctor, $staff, $admin, $service];
    }

    private function visit(Patient $patient, Doctor $doctor, Service $service, array $data = []): Appointment
    {
        return Appointment::create($data + ['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'service_id' => $service->id, 'status' => 'confirmed', 'appointment_time' => today()->addDay()->setTime(10, 0)]);
    }

    public function test_whole_journey(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $this->travelTo(today()->setTime(9, 0));
        $visitAt = today()->addDay()->setTime(10, 0);
        $this->actingAs($p)->get('/dat-lich')->assertOk();
        $this->post('/dat-lich', ['name' => $patient->name, 'phone' => $patient->phone, 'doctor_id' => $doctor->id, 'service_id' => $service->id, 'appointment_time' => $visitAt->toDateTimeString()])
            ->assertRedirect(route('public.booking') . '#booking-success');
        $visit = $patient->appointments()->sole();
        $this->assertSame('pending', $visit->status);
        $this->get(route('public.booking'))->assertOk()
            ->assertSee('Đặt lịch thành công!')
            ->assertSee('10:00 ngày ' . $visitAt->format('d/m/Y'))
            ->assertSee('đang chờ xác nhận')
            ->assertSee('Xem lịch hẹn của tôi');
        $this->actingAs($staff)->patch(route('receptionist.appointments.update', $visit), ['status' => 'confirmed'])->assertSessionHas('success');
        $this->travelTo($visitAt);
        $this->patch(route('receptionist.appointments.checkin', $visit))->assertSessionHas('success');
        $this->get(route('receptionist.queue.index'))->assertOk();
        $this->actingAs($d)->patch(route('doctor.consultations.update', $visit), ['status' => 'in_progress'])->assertRedirect(route('doctor.consultations.show', $visit));
        $this->get(route('doctor.consultations.show', $visit))->assertOk();
        $record = MedicalRecord::where('appointment_id', $visit->id)->sole();
        $this->patch(route('doctor.medical-records.update', $record), ['diagnosis' => 'Audit diagnosis'])->assertSessionHas('success');
        $rx = $record->prescription()->sole();
        $this->post(route('doctor.prescriptions.store'), ['prescription_id' => $rx->id, 'medicine_name' => 'Audit external item', 'quantity' => 1, 'instructions' => 'Audit instructions'])->assertSessionHas('success');
        $this->post(route('doctor.consultations.complete', $visit))->assertSessionHas('success');
        $invoice = Invoice::where('appointment_id', $visit->id)->sole();
        $this->assertEquals(126500, $invoice->final_amount);
        $this->actingAs($p)->get(route('patient.medical_records.show', $record))->assertOk()->assertSee('Audit diagnosis');
        $this->get(route('patient.prescriptions.show', $rx))->assertOk()->assertSee('Audit external item');
        $this->get(route('patient.invoices.show', $invoice))->assertOk();
        $this->actingAs($staff)->post(route('receptionist.invoices.pay', $invoice), ['payment_method' => 'cash', 'amount' => 50000])->assertSessionHas('success');
        $this->assertSame('unpaid', $invoice->fresh()->status);
        $this->post(route('receptionist.invoices.pay', $invoice), ['payment_method' => 'cash', 'amount' => 76501])->assertSessionHas('error');
        $this->post(route('receptionist.invoices.pay', $invoice), ['payment_method' => 'cash', 'amount' => 76500])->assertSessionHas('success');
        $this->get(route('receptionist.invoices.print', $invoice))->assertOk();
        $this->assertSame('paid', $invoice->fresh()->status);
        $query = ['month' => $visitAt->month, 'year' => $visitAt->year];
        $this->actingAs($admin)->get(route('admin.reports.index', $query))->assertOk()->assertViewHas('totalRevenue', fn ($sum) => (float) $sum === 126500.0);
        $this->get(route('admin.reports.export', $query))->assertOk();
        $this->post(route('admin.invoices.refund', $invoice))->assertSessionHas('success');
        $this->assertSame('cancelled', $invoice->fresh()->status);
        $this->assertSame(2, $invoice->payments()->where('status', 'refunded')->count());
        $this->post(route('admin.invoices.refund', $invoice))->assertSessionHas('error');
        $this->get(route('admin.reports.index', $query))->assertOk()->assertViewHas('totalRevenue', fn ($sum) => (float) $sum === 0.0);
    }

    public function test_reception_should_reject_visits_ending_after_closing(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $this->actingAs($staff)->post(route('receptionist.appointments.store'), ['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'service_id' => $service->id, 'status' => 'confirmed', 'appointment_time' => today()->addDay()->setTime(19, 45)->toDateTimeString()]);
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_reception_should_reject_checkin_days_early(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $visit = $this->visit($patient, $doctor, $service, ['appointment_time' => today()->addDay()->addDays(6)->setTime(10, 0)]);
        $this->actingAs($staff)->patch(route('receptionist.appointments.checkin', $visit))->assertSessionHas('error');
        $this->patch(route('receptionist.appointments.update', $visit), ['status' => 'waiting'])->assertSessionHasErrors('appointment_time');
        $this->assertSame('confirmed', $visit->fresh()->status, 'Reception checked in a visit seven days early.');
    }

    public function test_doctor_should_not_reopen_completed_visit_with_invoice(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $visit = $this->visit($patient, $doctor, $service, ['status' => 'in_progress']);
        $this->actingAs($d)->post(route('doctor.consultations.complete', $visit))->assertSessionHas('success');
        $this->patch(route('doctor.consultations.update', $visit), ['status' => 'in_progress']);
        $this->assertSame('completed', $visit->fresh()->status, 'Doctor reopened an already invoiced visit.');
    }

    public function test_doctor_should_not_start_cancelled_visit(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $visit = $this->visit($patient, $doctor, $service, ['status' => 'cancelled']);
        $this->actingAs($d)->patch(route('doctor.consultations.update', $visit), ['status' => 'in_progress']);
        $this->assertSame('cancelled', $visit->fresh()->status, 'Doctor started the cancelled visit.');
    }

    public function test_time_off_conflicting_with_booked_visit_should_require_resolution(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $visit = $this->visit($patient, $doctor, $service);
        $this->actingAs($admin)->post(route('admin.schedules.store'), ['doctor_id' => $doctor->id, 'date' => today()->addDay()->toDateString(), 'shift' => 'morning', 'start_time' => '09:00', 'end_time' => '12:00', 'status' => 'time_off']);
        $stillBooked = $visit->fresh()->status === 'confirmed';
        $this->assertFalse($stillBooked && DoctorSchedule::where('doctor_id', $doctor->id)->where('status', 'time_off')->exists(), 'Admin added time off over a confirmed appointment without resolving it.');
    }

    public function test_reception_should_not_assign_inactive_doctor(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $d->update(['is_active' => false]);
        $this->actingAs($staff)->post(route('receptionist.appointments.store'), ['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'service_id' => $service->id, 'status' => 'confirmed', 'appointment_time' => today()->addDay()->setTime(10, 0)->toDateTimeString()]);
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_admin_should_reject_visits_ending_after_closing(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $this->actingAs($admin)->post(route('admin.appointments.store'), [
            'patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'service_id' => $service->id, 'status' => 'confirmed',
            'appointment_date' => today()->addDay()->toDateString(), 'appointment_time' => '19:45',
        ]);
        $this->assertDatabaseCount('appointments', 0);
    }

    private function patientBooking(array $fixture, $date, ?Doctor $doctor): void
    {
        [$p,$patient,$d,$primary,$staff,$admin,$service] = $fixture;
        $this->actingAs($p)->post('/dat-lich', [
            'name' => $patient->name, 'phone' => $patient->phone, 'doctor_id' => $doctor?->id,
            'service_id' => $service->id, 'appointment_time' => $date->toDateTimeString(),
        ]);
    }

    public function test_patient_should_not_be_double_booked_across_doctors(): void
    {
        $f = $this->scenario();
        $other = Doctor::create(['user_id' => $this->account('Doctor')->id]);
        $time = today()->addDay()->setTime(10, 0);
        $this->patientBooking($f, $time, $f[3]);
        $this->assertDatabaseCount('appointments', 1);
        $this->patientBooking($f, $time->copy()->addMinutes(15), $other);
        $this->assertDatabaseCount('appointments', 1);
    }

    public function test_double_submit_without_selected_doctor_should_not_duplicate_appointment(): void
    {
        $f = $this->scenario();
        $time = today()->addDay()->setTime(10, 0);
        $this->patientBooking($f, $time, null);
        $this->assertDatabaseCount('appointments', 1);
        $this->patientBooking($f, $time, null);
        $this->assertDatabaseCount('appointments', 1);
    }

    public function test_patient_can_book_two_adjacent_appointments(): void
    {
        $f = $this->scenario();
        $time = today()->addDay()->setTime(10, 0);
        $this->patientBooking($f, $time, $f[3]);
        $this->patientBooking($f, $time->copy()->addMinutes(30), $f[3]);
        $this->assertDatabaseCount('appointments', 2);
    }

    public function test_reception_should_not_reschedule_future_visit_into_the_past(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $visit = $this->visit($patient, $doctor, $service);
        $this->actingAs($staff)->patch(route('receptionist.appointments.update', $visit), [
            'status' => 'confirmed', 'appointment_time' => today()->subDay()->setTime(10, 0)->toDateTimeString(),
        ]);
        $this->assertEquals(today()->addDay()->setTime(10, 0)->toDateTimeString(), $visit->fresh()->appointment_time);
    }

    public function test_admin_should_not_reschedule_future_visit_into_the_past(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $visit = $this->visit($patient, $doctor, $service);
        $this->actingAs($admin)->patch(route('admin.appointments.update', $visit), [
            'patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'service_id' => $service->id,
            'status' => 'confirmed', 'appointment_date' => today()->subDay()->toDateString(), 'appointment_time' => '10:00',
        ]);
        $this->assertEquals(today()->addDay()->setTime(10, 0)->toDateTimeString(), $visit->fresh()->appointment_time);
    }

    public function test_admin_should_not_cancel_completed_visit_while_invoice_remains_open(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $visit = $this->visit($patient, $doctor, $service, ['status' => 'in_progress']);
        $this->actingAs($d)->post(route('doctor.consultations.complete', $visit))->assertSessionHas('success');
        $this->actingAs($admin)->patch(route('admin.appointments.update', $visit), [
            'patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'service_id' => $service->id,
            'status' => 'cancelled', 'appointment_date' => today()->addDay()->toDateString(), 'appointment_time' => '10:00',
        ]);
        $this->assertSame('completed', $visit->fresh()->status);
    }

    private function medicine(): Medicine
    {
        return Medicine::create(['name' => 'Fixture medicine', 'unit' => 'unit', 'price' => 20000, 'stock_quantity' => 5]);
    }

    private function inventoryInvoice(Patient $patient): Invoice
    {
        return Invoice::create(['patient_id' => $patient->id, 'invoice_code' => 'HD-INVENTORY-AUDIT', 'total_amount' => 20000, 'final_amount' => 20000, 'status' => 'unpaid']);
    }

    public function test_admin_should_not_delete_medicine_waiting_to_be_dispensed_on_an_invoice(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $medicine = $this->medicine();
        $invoice = $this->inventoryInvoice($patient);
        $line = $invoice->details()->create(['medicine_id' => $medicine->id, 'item_name' => $medicine->name, 'unit_price' => 20000, 'quantity' => 1, 'total_price' => 20000]);
        $this->actingAs($admin)->delete(route('admin.medicines.destroy', $medicine));
        $this->assertEquals($medicine->id, $line->fresh()->medicine_id);
    }

    public function test_admin_should_not_delete_prescribed_medicine_before_prescription_correction(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $medicine = $this->medicine();
        $visit = $this->visit($patient, $doctor, $service, ['status' => 'in_progress']);
        $record = MedicalRecord::create(['appointment_id' => $visit->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id]);
        $rx = $record->prescription()->create();
        $this->actingAs($d)->post(route('doctor.prescriptions.store'), ['prescription_id' => $rx->id, 'medicine_id' => $medicine->id, 'medicine_name' => $medicine->name, 'quantity' => 2])->assertSessionHas('success');
        $this->assertEquals(3, $medicine->fresh()->stock_quantity);
        $line = $rx->details()->sole();
        $this->actingAs($admin)->delete(route('admin.medicines.destroy', $medicine));
        $this->assertEquals($medicine->id, $line->fresh()->medicine_id);
    }

    public function test_admin_should_not_save_non_numeric_bank_account(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $this->actingAs($admin)->post(route('admin.settings.update'), ['bank_id' => 'MB', 'bank_account_no' => 'invalid-account', 'bank_account_name' => 'Fixture']);
        $this->assertDatabaseMissing('system_settings', ['setting_key' => 'bank_account_no', 'setting_value' => 'invalid-account']);
    }

    private function financialInvoice(Patient $p, ?Appointment $visit = null, array $data = []): Invoice
    {
        return Invoice::create($data + [
            'invoice_code' => 'HD-FINANCE', 'patient_id' => $p->id, 'appointment_id' => $visit?->id,
            'total_amount' => 100000, 'final_amount' => 100000, 'status' => 'unpaid',
        ]);
    }

    private function pay(User $staff, Invoice $bill, $amount, string $method = 'Tiền mặt')
    {
        return $this->actingAs($staff)->post(route('receptionist.invoices.pay', $bill), ['amount' => $amount, 'payment_method' => $method]);
    }

    public function test_refunded_receipt_should_be_identified_in_reception_history(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $bill = $this->financialInvoice($patient);
        $this->pay($staff, $bill, 40000)->assertSessionHas('success');
        $this->actingAs($admin)->post(route('admin.invoices.refund', $bill))->assertSessionHas('success');
        $this->assertSame('refunded', $bill->payments()->sole()->status);
        $this->actingAs($staff)->get(route('receptionist.invoices.show', $bill))->assertOk()->assertSee('Đã hoàn 40.000 đ');
    }

    public function test_cancelled_invoice_should_not_report_an_amount_still_due(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $bill = $this->financialInvoice($patient);
        $this->pay($staff, $bill, 40000)->assertSessionHas('success');
        $this->actingAs($admin)->post(route('admin.invoices.refund', $bill))->assertSessionHas('success');
        $this->actingAs($p)->getJson(route('invoices.status', $bill->invoice_code))
            ->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('remaining_amount', 0);
    }

    public function test_cash_and_doctor_revenue_should_use_the_same_month_for_cross_month_payment(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $visit = $this->visit($patient, $doctor, $service);
        $bill = $this->financialInvoice($patient, $visit, ['status' => 'paid', 'created_at' => '2032-01-31 12:00:00']);
        $bill->details()->create(['service_id' => $service->id, 'item_name' => $service->name, 'unit_price' => 100000, 'quantity' => 1, 'total_price' => 100000]);
        $bill->payments()->create(['amount' => 100000, 'payment_method' => 'Tiền mặt', 'status' => 'completed', 'created_at' => '2032-02-01 12:00:00']);
        $this->actingAs($admin)->get(route('admin.reports.index', ['month' => 2, 'year' => 2032]))->assertOk()
            ->assertViewHas('totalRevenue', fn ($sum) => (float) $sum === 100000.0)
            ->assertViewHas('doctorStats', fn ($rows) => $rows->sum('revenue') == 100000);
    }

    public function test_reception_should_reject_unlisted_payment_method(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $bill = $this->financialInvoice($patient);
        $this->pay($staff, $bill, 40000, 'fixture unsupported method');
        $this->assertDatabaseCount('payments', 0);
    }

    private function signup(string $phone, ?string $email = null)
    {
        return $this->post(route('patient.register.store'), [
            'name' => 'Account audit', 'phone' => $phone, 'email' => $email, 'password' => 'audit-password', 'password_confirmation' => 'audit-password',
        ]);
    }

    public function test_registration_should_reject_non_phone_text(): void
    {
        $this->signup('no-phone');
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('patients', 0);
    }

    public function test_registration_should_reject_same_phone_with_different_spacing(): void
    {
        $this->signup('0901234567')->assertRedirect();
        $this->post(route('patient.logout'))->assertRedirect();
        $this->signup('090 123 4567');
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('patients', 1);
    }

    public function test_existing_account_can_log_in_with_equivalent_phone_format(): void
    {
        $user = $this->account('Patient');
        $user->update(['phone' => '090 123 4567', 'password' => Hash::make('audit-password')]);
        $this->post(route('patient.login.store'), ['login' => '0901234567', 'password' => 'audit-password']);
        $this->assertAuthenticated();
    }

    public function test_doctor_self_deletion_should_preserve_scheduled_doctor(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $visit = $this->visit($patient, $doctor, $service);
        $this->actingAs($d)->delete(route('profile.destroy'), ['password' => 'password']);
        $this->assertModelExists($d);
        $this->assertEquals($doctor->id, $visit->fresh()->doctor_id);
    }

    public function test_admin_patient_edit_should_reject_duplicate_phone_with_spaces(): void
    {
        [$p,$patient,$d,$doctor,$staff,$admin,$service] = $this->scenario();
        $other = Patient::create(['name' => 'Second record', 'phone' => '0902222222', 'patient_code' => 'BN-OTHER']);
        $this->actingAs($admin)->patch(route('admin.patients.update', $other), ['name' => $other->name, 'phone' => '0900 000 999']);
        $this->assertSame('0902222222', $other->fresh()->phone);
    }
}
