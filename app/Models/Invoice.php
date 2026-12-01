<?php

namespace App\Models;

use App\Exceptions\InvoiceStockException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function appointment()
    {
        return $this->belongsTo(Appointment::class);
    }

    public function details()
    {
        return $this->hasMany(InvoiceDetail::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function recordedVatRate(): float
    {
        $taxable = (float) $this->total_amount - (float) $this->discount;
        return $taxable > 0 ? round((float) $this->vat_amount * 100 / $taxable, 2) : 0.0;
    }

    /**
     * Tự động trừ số lượng tồn kho thuốc khi hóa đơn được thanh toán hoàn tất
     * (Bỏ qua những thuốc đã được trừ kho trực tiếp lúc Bác sĩ kê đơn có gắn medicine_id)
     */
    public function deductMedicineStock(): int
    {
        $this->loadMissing(['details.medicine', 'appointment.medicalRecord.prescription.details']);

        $alreadyDeducted = [];
        $prescription = $this->appointment->medicalRecord->prescription ?? null;
        if ($prescription && $prescription->details) {
            foreach ($prescription->details as $pDetail) {
                if (!empty($pDetail->medicine_id)) {
                    $id = (int) $pDetail->medicine_id;
                    $alreadyDeducted[$id] = ($alreadyDeducted[$id] ?? 0) + (int) $pDetail->quantity;
                }
            }
        }

        $quantities = [];
        foreach ($this->details as $detail) {
            $medicineId = (int) $detail->medicine_id;
            if (!$medicineId) {
                continue;
            }
            $quantities[$medicineId] = ($quantities[$medicineId] ?? 0) + max(1, (int) $detail->quantity);
        }

        $deductedCount = 0;
        ksort($quantities);
        foreach ($quantities as $medicineId => $quantity) {
            $quantity -= $alreadyDeducted[$medicineId] ?? 0;
            if ($quantity <= 0) {
                continue;
            }
            $medicine = Medicine::whereKey($medicineId)->lockForUpdate()->first();
            if (!$medicine) {
                continue;
            }
            if ($medicine->expiry_date && \Illuminate\Support\Carbon::parse($medicine->expiry_date)->lt(today())) {
                throw new InvoiceStockException("Thuốc [{$medicine->name}] đã hết hạn.");
            }
            if ((int) $medicine->stock_quantity < $quantity) {
                throw new InvoiceStockException("Không đủ tồn kho thuốc [{$medicine->name}] để hoàn tất hóa đơn.");
            }
            $medicine->decrement('stock_quantity', $quantity);
            $deductedCount++;
        }

        return $deductedCount;
    }
}
