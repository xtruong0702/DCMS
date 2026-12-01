<?php

namespace App\Http\Controllers\Doctor;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Appointment;

class QueueController extends Controller
{
    public function index()
    {
        $doctor = auth()->user()->doctor;

        if (!$doctor) {
            return redirect()->route('doctor.dashboard')->with('error', 'Chưa tìm thấy hồ sơ Bác sĩ liên kết.');
        }

        $doctorId = $doctor->id;

        // Bệnh nhân đang khám (hiển thị mọi ca đang in_progress của bác sĩ này, kể cả check-in sớm)
        $inProgressAppointments = Appointment::with(['patient', 'service'])
            ->where('doctor_id', $doctorId)
            ->where('status', 'in_progress')
            ->orderBy('updated_at', 'desc')
            ->get();

        // Danh sách đang chờ vào khám (status = waiting: của bác sĩ này hoặc chưa phân bác sĩ, không giới hạn chỉ ngày hôm nay)
        $waitingList = Appointment::with(['patient', 'service'])
            ->where(function ($q) use ($doctorId) {
                $q->where('doctor_id', $doctorId)
                  ->orWhereNull('doctor_id');
            })
            ->where('status', 'waiting')
            ->orderBy('appointment_time', 'asc')
            ->get();

        // Các lịch đã xác nhận trong ngày nhưng chưa check-in
        $confirmedList = Appointment::with(['patient', 'service'])
            ->where(function ($q) use ($doctorId) {
                $q->where('doctor_id', $doctorId)
                  ->orWhereNull('doctor_id');
            })
            ->whereDate('appointment_time', today())
            ->whereIn('status', ['confirmed', 'pending'])
            ->orderBy('appointment_time', 'asc')
            ->get();

        // Các ca đã hoàn thành trong ngày
        $completedList = Appointment::with(['patient', 'service'])
            ->where('doctor_id', $doctorId)
            ->where('status', 'completed')
            ->where(function ($q) {
                $q->whereDate('appointment_time', today())
                  ->orWhereDate('updated_at', today());
            })
            ->orderBy('updated_at', 'desc')
            ->get();

        return view('doctor.queue.index', compact(
            'doctor',
            'inProgressAppointments',
            'waitingList',
            'confirmedList',
            'completedList'
        ));
    }
}
