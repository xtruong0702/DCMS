<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use Carbon\Carbon;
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

        if ($error = $this->saveSchedule($validated)) {
            return back()->withInput()->withErrors(['shift' => $error]);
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

        if ($error = $this->saveSchedule($validated, $schedule)) {
            return back()->withInput()->withErrors(['shift' => $error]);
        }

        return redirect()->route('admin.schedules.index')->with('success', 'Đã cập nhật lịch trực!');
    }

    public function destroy(DoctorSchedule $schedule)
    {
        $schedule->delete();
        return redirect()->route('admin.schedules.index')->with('success', 'Đã xóa lịch trực!');
    }

    private function saveSchedule(array $data, ?DoctorSchedule $schedule = null): ?string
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
                return 'Ca trực trùng hoặc chồng giờ với ca đã có.';
            }

            if ($data['status'] === 'time_off') {
                $start = Carbon::parse($data['date'] . ' ' . $data['start_time']);
                $end = Carbon::parse($data['date'] . ' ' . $data['end_time']);
                $hasVisit = Appointment::where('doctor_id', $data['doctor_id'])
                    ->whereDate('appointment_time', $start->toDateString())
                    ->where('appointment_time', '<', $end)
                    ->whereIn('status', Appointment::ACTIVE_STATUSES)->get()
                    ->contains(fn (Appointment $visit) => Carbon::parse($visit->appointment_time)
                        ->addMinutes($visit->scheduledDuration())->gt($start));
                if ($hasVisit) {
                    return 'Ca nghỉ trùng lịch hẹn. Vui lòng điều phối lịch hẹn trước khi lưu.';
                }
            }

            ($schedule ?? new DoctorSchedule())->fill($data)->save();

            return null;
        });
    }
}
