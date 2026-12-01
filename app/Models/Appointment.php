<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Closure;

class Appointment extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    public const ACTIVE_STATUSES = ['pending', 'confirmed', 'waiting', 'in_progress'];
    public const ADVANCE_STATUSES = ['pending', 'confirmed'];

    public static function fitsClinicHours(\Carbon\Carbon $start, int $duration): bool
    {
        return $start->gte($start->copy()->setTime(8, 0))
            && $start->copy()->addMinutes($duration)->lte($start->copy()->setTime(20, 0));
    }

    public static function hasPatientOverlap(
        int $patientId,
        \Carbon\Carbon $start,
        int $duration,
        ?int $ignoreAppointmentId = null
    ): bool {
        $end = $start->copy()->addMinutes($duration);
        return self::where('patient_id', $patientId)
            ->when($ignoreAppointmentId, fn ($q) => $q->where('id', '!=', $ignoreAppointmentId))
            ->whereDate('appointment_time', $start->toDateString())
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->where('appointment_time', '<', $end)
            ->lockForUpdate()->get()
            ->contains(fn (self $visit) => \Carbon\Carbon::parse($visit->appointment_time)
                ->addMinutes($visit->scheduledDuration())->gt($start));
    }

    protected static function booted(): void
    {
        static::saving(function (Appointment $appointment) {
            if (!$appointment->exists || $appointment->isDirty('service_id')) {
                $appointment->duration_minutes = self::resolveDurationMinutes($appointment->service_id);
            }
        });
    }

    public static function withDoctorScheduleLock(int|array|null $doctorIds, Closure $callback): mixed
    {
        return DB::transaction(function () use ($doctorIds, $callback) {
            $doctorIds = array_values(array_unique(array_filter(array_map(
                'intval',
                is_array($doctorIds) ? $doctorIds : [$doctorIds]
            ))));
            sort($doctorIds);

            foreach ($doctorIds as $doctorId) {
                \App\Models\Doctor::whereKey($doctorId)->lockForUpdate()->firstOrFail();
            }

            return $callback();
        });
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function doctor()
    {
        return $this->belongsTo(Doctor::class);
    }

    public function service()
    {
        return $this->belongsTo(Service::class);
    }

    public function invoice()
    {
        return $this->hasOne(Invoice::class);
    }

    public function medicalRecord()
    {
        return $this->hasOne(MedicalRecord::class);
    }

    public function getReasonAttribute(): ?string
    {
        return $this->attributes['note'] ?? $this->attributes['reason'] ?? null;
    }

    /**
     * Kiểm tra lịch hẹn đã đến khung giờ hẹn chưa (từ 30 phút trước giờ hẹn đến 15 phút sau giờ hẹn)
     */
    public function isDueNow(): bool
    {
        if (!in_array($this->status, ['pending', 'confirmed'])) {
            return false;
        }
        $aptTime = \Carbon\Carbon::parse($this->appointment_time);
        $now = now();
        return $now->between($aptTime->copy()->subMinutes(30), $aptTime->copy()->addMinutes(15));
    }

    /**
     * Kiểm tra lịch hẹn đã quá thời gian hẹn chưa (quá 15 phút sau giờ hẹn mà chưa check-in)
     */
    public function isOverdue(): bool
    {
        if (!in_array($this->status, ['pending', 'confirmed'])) {
            return false;
        }
        $aptTime = \Carbon\Carbon::parse($this->appointment_time);
        return now()->gt($aptTime->copy()->addMinutes(15));
    }

    /**
     * Trả về trạng thái thời gian: 'overdue' | 'due' | 'upcoming' | 'normal'
     */
    public function getTimeStatusAttribute(): string
    {
        if ($this->isOverdue()) {
            return 'overdue';
        }
        if ($this->isDueNow()) {
            return 'due';
        }
        if (in_array($this->status, ['pending', 'confirmed'])) {
            return 'upcoming';
        }
        return 'normal';
    }

    /**
     * Tính thời lượng (phút) của 1 lịch hẹn dựa theo dịch vụ (mặc định 30 phút)
     */
    public static function resolveDurationMinutes(?int $serviceId): int
    {
        if ($serviceId) {
            $service = Service::find($serviceId);
            if ($service && intval($service->duration_minutes) > 0) {
                return max(15, intval($service->duration_minutes));
            }
        }
        return 30;
    }

    /**
     * Tìm lịch hẹn bị chồng lấn khung giờ [start, end) của cùng 1 bác sĩ theo thời lượng thực tế của dịch vụ
     */
    public static function findDoctorConflict(
        int $doctorId,
        \Carbon\Carbon $startTime,
        ?int $serviceId = null,
        ?int $ignoreAppointmentId = null
    ): ?array {
        $previous = $ignoreAppointmentId ? self::find($ignoreAppointmentId) : null;
        $newDuration = $previous && (int) $previous->service_id === (int) $serviceId
            ? $previous->scheduledDuration() : self::resolveDurationMinutes($serviceId);
        $newEnd = $startTime->copy()->addMinutes($newDuration);

        foreach (self::doctorTimeOff($doctorId, $startTime->toDateString()) as [$start, $end]) {
            if ($startTime->lt($end) && $start->lt($newEnd)) {
                return self::slot($start, $end);
            }
        }

        $query = self::with('service')
            ->where('doctor_id', $doctorId)
            ->whereDate('appointment_time', $startTime->toDateString())
            ->whereIn('status', ['pending', 'confirmed', 'waiting', 'in_progress']);

        if ($ignoreAppointmentId) {
            $query->where('id', '!=', $ignoreAppointmentId);
        }

        $existingAppointments = $query->orderBy('appointment_time')->get();

        foreach ($existingAppointments as $existing) {
            $exStart = \Carbon\Carbon::parse($existing->appointment_time);
            $exDuration = $existing->scheduledDuration();
            $exEnd = $exStart->copy()->addMinutes($exDuration);

            if ($startTime->lt($exEnd) && $exStart->lt($newEnd)) {
                return [
                    'appointment' => $existing,
                    'start' => $exStart->format('H:i'),
                    'end' => $exEnd->format('H:i'),
                    'duration' => $exDuration,
                ];
            }
        }

        return null;
    }

    /**
     * Trả về danh sách các khung giờ bác sĩ đã có lịch trong ngày
     */
    public static function getDoctorBusySlots(int $doctorId, string $date): array
    {
        $appointments = self::with('service')
            ->where('doctor_id', $doctorId)
            ->whereDate('appointment_time', $date)
            ->whereIn('status', ['pending', 'confirmed', 'waiting', 'in_progress'])
            ->orderBy('appointment_time')
            ->get();

        $slots = [];
        foreach ($appointments as $apt) {
            $start = \Carbon\Carbon::parse($apt->appointment_time);
            $duration = $apt->scheduledDuration();
            $end = $start->copy()->addMinutes($duration);

            $slots[] = self::slot($start, $end);
        }

        foreach (self::doctorTimeOff($doctorId, $date) as [$start, $end]) {
            $slots[] = self::slot($start, $end);
        }
        usort($slots, fn ($left, $right) => $left['start_minutes'] <=> $right['start_minutes']);

        return $slots;
    }

    public function scheduledDuration(): int
    {
        return $this->duration_minutes ?? self::resolveDurationMinutes($this->service_id);
    }

    private static function doctorTimeOff(int $doctorId, string $date)
    {
        return DoctorSchedule::where('doctor_id', $doctorId)->whereDate('date', $date)
            ->where('status', 'time_off')->get()
            ->map(fn ($shift) => [
                \Carbon\Carbon::parse($date . ' ' . $shift->start_time),
                \Carbon\Carbon::parse($date . ' ' . $shift->end_time),
            ]);
    }

    private static function slot(\Carbon\Carbon $start, \Carbon\Carbon $end): array
    {
        $startMinutes = $start->hour * 60 + $start->minute;
        $duration = (int) $start->diffInMinutes($end);

        return [
            'start' => $start->format('H:i'),
            'end' => $end->format('H:i'),
            'start_minutes' => $startMinutes,
            'end_minutes' => $startMinutes + $duration,
            'duration' => $duration,
        ];
    }
}
