<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Patient extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function appointments()
    {
        return $this->hasMany(Appointment::class);
    }

    public function medicalRecords()
    {
        return $this->hasMany(MedicalRecord::class);
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class);
    }

    public function getFullNameAttribute(): ?string
    {
        return $this->attributes['name'] ?? $this->attributes['full_name'] ?? null;
    }

    public static function phoneInUse(string $phone, ?int $exceptId = null): bool
    {
        $digits = preg_replace('/\D+/', '', $phone);

        return self::whereNotNull('phone')->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId))
            ->select(['id', 'phone'])->cursor()->contains(
                fn (Patient $patient) => preg_replace('/\D+/', '', $patient->phone) === $digits
            );
    }
}
