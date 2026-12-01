<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use Illuminate\Http\Request;

class ScheduleController extends Controller
{
    public function index(Request $request)
    {
        $query = DoctorSchedule::with('doctor.user');

        if ($request->has('doctor_id') && $request->doctor_id != '') {
            $query->where('doctor_id', $request->doctor_id);
        }

        if ($request->has('date') && $request->date != '') {
            $query->whereDate('date', $request->date);
        }

        $schedules = $query->orderBy('date', 'desc')->orderBy('start_time')->paginate(15);
        $doctors = Doctor::with('user')->get();

        return view('admin.schedules.index', compact('schedules', 'doctors'));
    }

    public function create()
    {
        $doctors = Doctor::with('user')->get();
        return view('admin.schedules.create', compact('doctors'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'doctor_id' => 'required|exists:doctors,id',
            'date' => 'required|date|after_or_equal:today',
            'shift' => 'required|in:morning,afternoon,evening',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i|after:start_time',
            'status' => 'required|in:available,booked,time_off',
        ]);

        if (!$this->saveSchedule($validated)) {
            return back()->withInput()->withErrors(['shift' => 'Ca trực trùng hoặc chồng giờ với ca đã có.']);
        }

        return redirect()->route('admin.schedules.index')->with('success', 'Đã thêm lịch trực thành công!');
    }

    public function edit(DoctorSchedule $schedule)
    {
        $doctors = Doctor::with('user')->get();
        return view('admin.schedules.edit', compact('schedule', 'doctors'));
    }

    public function update(Request $request, DoctorSchedule $schedule)
    {
        $validated = $request->validate([
            'doctor_id' => 'required|exists:doctors,id',
            'date' => 'required|date',
            'shift' => 'required|in:morning,afternoon,evening',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i|after:start_time',
            'status' => 'required|in:available,booked,time_off',
        ]);

        if (!$this->saveSchedule($validated, $schedule)) {
            return back()->withInput()->withErrors(['shift' => 'Ca trực trùng hoặc chồng giờ với ca đã có.']);
        }

        return redirect()->route('admin.schedules.index')->with('success', 'Đã cập nhật lịch trực!');
    }

    public function destroy(DoctorSchedule $schedule)
    {
        $schedule->delete();
        return redirect()->route('admin.schedules.index')->with('success', 'Đã xóa lịch trực!');
    }

    private function saveSchedule(array $data, ?DoctorSchedule $schedule = null): bool
    {
        return Appointment::withDoctorScheduleLock([$data['doctor_id'], $schedule?->doctor_id], function () use ($data, $schedule) {
            $query = DoctorSchedule::where('doctor_id', $data['doctor_id'])->whereDate('date', $data['date'])
                ->where(function ($shift) use ($data) {
                    $shift->where('shift', $data['shift'])->orWhere(function ($overlap) use ($data) {
                        $overlap->where('start_time', '<', $data['end_time'] . ':00')
                            ->where('end_time', '>', $data['start_time'] . ':00');
                    });
                });
            if ($schedule) {
                $query->whereKeyNot($schedule->id);
            }
            if ($query->exists()) {
                return false;
            }

            ($schedule ?? new DoctorSchedule())->fill($data)->save();

            return true;
        });
    }
}
