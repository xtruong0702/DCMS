<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\Doctor;
use App\Models\Service;
use Illuminate\Http\Request;

class AppointmentController extends Controller
{
    public function index(Request $request)
    {
        $query = Appointment::with(['patient', 'doctor.user', 'service']);

        if ($request->has('status') && $request->status != '') {
            $query->where('status', $request->status);
        }

        if ($request->has('date') && $request->date != '') {
            $query->whereDate('appointment_time', $request->date);
        }

        $appointments = $query->orderBy('appointment_time', 'desc')->paginate(15);
        return view('admin.appointments.index', compact('appointments'));
    }

    public function create()
    {
        $patients = Patient::all();
        $doctors = Doctor::with('user')->get();
        $services = Service::where('is_active', true)->get();
        return view('admin.appointments.create', compact('patients', 'doctors', 'services'));
    }

    public function store(Request $request)
    {
        $status = $request->input('status', 'pending');
        $dateRule = in_array($status, ['pending', 'confirmed']) ? 'required|date|after_or_equal:tomorrow' : 'required|date|after_or_equal:today';

        $request->validate([
            'patient_id' => 'required|exists:patients,id',
            'doctor_id' => 'nullable|exists:doctors,id',
            'service_id' => 'nullable|exists:services,id',
            'appointment_date' => $dateRule,
            'appointment_time' => 'required|date_format:H:i',
            'status' => 'required|in:pending,confirmed,waiting,in_progress,completed,cancelled,no_show',
            'note' => 'nullable|string',
        ], [
            'appointment_date.after_or_equal' => 'Chỉ nhận đặt lịch hẹn trước từ ngày hôm sau trở đi. Nếu khách khám trực tiếp trong ngày, vui lòng chọn trạng thái "Đang chờ khám (Khách đang ở phòng khám)".',
        ]);

        $dateTime = $request->appointment_date . ' ' . $request->appointment_time . ':00';
        $parsedTime = \Carbon\Carbon::parse($dateTime);

        if (in_array($status, Appointment::ADVANCE_STATUSES, true)
            && !Appointment::fitsClinicHours($parsedTime, Appointment::resolveDurationMinutes($request->service_id))) {
            return back()->withInput()->withErrors([
                'appointment_time' => 'Giờ hẹn phải nằm trong khung giờ làm việc của phòng khám (08:00 - 20:00).'
            ]);
        }

        $duration = Appointment::resolveDurationMinutes($request->service_id);
        $conflict = Appointment::withDoctorScheduleLock(
            $request->doctor_id ? (int) $request->doctor_id : null,
            function () use ($request, $parsedTime, $dateTime, $status, $duration) {
                if (in_array($status, ['pending', 'confirmed', 'waiting', 'in_progress'], true)) {
                    if ($request->doctor_id) {
                        if (!Doctor::canTakeAppointments((int) $request->doctor_id)) {
                            return ['unavailable' => true];
                        }
                        $conflict = Appointment::findDoctorConflict(
                            (int) $request->doctor_id,
                            $parsedTime,
                            $request->filled('service_id') ? (int) $request->service_id : null
                        );
                        if ($conflict) {
                            return $conflict;
                        }
                    }

                    Patient::whereKey((int) $request->patient_id)->lockForUpdate()->firstOrFail();
                    if (Appointment::hasPatientOverlap((int) $request->patient_id, $parsedTime, $duration)) {
                        return ['patient_overlap' => true];
                    }
                }

                Appointment::create([
                    'patient_id' => $request->patient_id,
                    'doctor_id' => $request->doctor_id,
                    'service_id' => $request->service_id,
                    'appointment_time' => $dateTime,
                    'status' => $status,
                    'note' => $request->note,
                ]);
                return null;
            }
        );

        if (!empty($conflict['unavailable'])) {
            return back()->withInput()->withErrors(['doctor_id' => 'Bác sĩ đã chọn hiện không nhận lịch.']);
        }
        if (!empty($conflict['patient_overlap'])) {
            return back()->withInput()->withErrors(['appointment_time' => 'Bệnh nhân đã có lịch hẹn trùng khung giờ này.']);
        }
        if ($conflict) {
            return back()->withInput()->withErrors([
                'doctor_id' => "Bác sĩ đã có lịch hẹn trong khung giờ {$conflict['start']} – {$conflict['end']} ({$conflict['duration']} phút)."
            ]);
        }

        return redirect()->route('admin.appointments.index')->with('success', 'Tạo lịch hẹn thành công!');
    }

    public function edit(Appointment $appointment)
    {
        $patients = Patient::all();
        $doctors = Doctor::with('user')->get();
        $services = Service::where('is_active', true)->get();
        return view('admin.appointments.edit', compact('appointment', 'patients', 'doctors', 'services'));
    }

    public function update(Request $request, Appointment $appointment)
    {
        $request->validate([
            'patient_id' => 'required|exists:patients,id',
            'doctor_id' => 'nullable|exists:doctors,id',
            'service_id' => 'nullable|exists:services,id',
            'appointment_date' => 'required|date',
            'appointment_time' => 'required|date_format:H:i',
            'status' => 'required|in:pending,confirmed,waiting,in_progress,completed,cancelled,no_show',
            'note' => 'nullable|string',
        ]);

        $dateTime = $request->appointment_date . ' ' . $request->appointment_time . ':00';
        $parsedTime = \Carbon\Carbon::parse($dateTime);

        $conflict = Appointment::withDoctorScheduleLock(
            array_filter([$appointment->doctor_id, $request->doctor_id]),
            function () use ($request, $appointment, $parsedTime, $dateTime) {
                $appointment = Appointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();
                if ($appointment->status === 'completed' && $request->status !== 'completed' && $appointment->invoice()->exists()) {
                    return ['history' => true];
                }
                if ((int) $appointment->patient_id !== (int) $request->patient_id
                    && ($appointment->medicalRecord()->exists() || $appointment->invoice()->exists())) {
                    return ['history' => true];
                }
                if ((int) $appointment->doctor_id !== (int) $request->doctor_id && $appointment->medicalRecord()->exists()) {
                    return ['history' => true];
                }
                $sameService = (int) $appointment->service_id === (int) $request->service_id;
                if (in_array($request->status, Appointment::ADVANCE_STATUSES, true)
                    && (!$parsedTime->equalTo(\Carbon\Carbon::parse($appointment->appointment_time)) || !$sameService
                        || !in_array($appointment->status, Appointment::ADVANCE_STATUSES, true))) {
                    $duration = $sameService ? $appointment->scheduledDuration() : Appointment::resolveDurationMinutes($request->service_id);
                    if ($parsedTime->lt(now()) || !Appointment::fitsClinicHours($parsedTime, $duration)) {
                        return ['invalid_time' => true];
                    }
                }
                if (in_array($request->status, ['pending', 'confirmed', 'waiting', 'in_progress'], true)) {
                    if ($request->doctor_id) {
                        if (!Doctor::canTakeAppointments((int) $request->doctor_id)) {
                            return ['unavailable' => true];
                        }
                        $conflict = Appointment::findDoctorConflict(
                            (int) $request->doctor_id,
                            $parsedTime,
                            $request->filled('service_id') ? (int) $request->service_id : null,
                            $appointment->id
                        );
                        if ($conflict) {
                            return $conflict;
                        }
                    }

                    $targetDuration = $sameService ? $appointment->scheduledDuration() : Appointment::resolveDurationMinutes($request->service_id);
                    Patient::whereKey((int) $request->patient_id)->lockForUpdate()->firstOrFail();
                    if (Appointment::hasPatientOverlap((int) $request->patient_id, $parsedTime, $targetDuration, $appointment->id)) {
                        return ['patient_overlap' => true];
                    }
                }

                $appointment->update([
                    'patient_id' => $request->patient_id,
                    'doctor_id' => $request->doctor_id,
                    'service_id' => $request->service_id,
                    'appointment_time' => $dateTime,
                    'status' => $request->status,
                    'note' => $request->note,
                ]);
                return null;
            }
        );

        if (!empty($conflict['history'])) {
            return back()->withInput()->withErrors(['patient_id' => 'Không thể đổi bệnh nhân, đổi bác sĩ hoặc mở lại ca đã có dữ liệu liên quan.']);
        }
        if (!empty($conflict['invalid_time'])) {
            return back()->withInput()->withErrors(['appointment_time' => 'Giờ hẹn mới phải ở tương lai và kết thúc trong giờ làm việc (08:00–20:00).']);
        }
        if (!empty($conflict['unavailable'])) {
            return back()->withInput()->withErrors(['doctor_id' => 'Bác sĩ đã chọn hiện không nhận lịch.']);
        }
        if (!empty($conflict['patient_overlap'])) {
            return back()->withInput()->withErrors(['appointment_time' => 'Bệnh nhân đã có lịch hẹn trùng khung giờ này.']);
        }
        if ($conflict) {
            return back()->withInput()->withErrors([
                'doctor_id' => "Bác sĩ đã có lịch hẹn trong khung giờ {$conflict['start']} – {$conflict['end']} ({$conflict['duration']} phút)."
            ]);
        }

        return redirect()->route('admin.appointments.index')->with('success', 'Cập nhật lịch hẹn thành công!');
    }

    public function destroy(Appointment $appointment)
    {
        $deleted = \Illuminate\Support\Facades\DB::transaction(function () use ($appointment) {
            $appointment = Appointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            if ($appointment->status === 'completed' || $appointment->medicalRecord()->exists() || $appointment->invoice()->exists()) {
                return false;
            }

            return $appointment->delete();
        });
        if (!$deleted) {
            return back()->with('error', 'Không thể xóa lịch đã hoàn tất hoặc có bệnh án, hóa đơn.');
        }
        return redirect()->route('admin.appointments.index')->with('success', 'Đã xóa lịch hẹn!');
    }
}
