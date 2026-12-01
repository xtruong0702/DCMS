<?php

namespace App\Http\Controllers\Receptionist;

use App\Exceptions\InvoiceStockException;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoiceDetail;
use App\Models\Payment;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\Service;
use App\Models\Medicine;
use App\Models\SystemSetting;
use App\Support\InvoiceItemCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InvoiceController extends Controller
{
    private function getVatRate(): float
    {
        $vatSetting = SystemSetting::where('setting_key', 'vat_percentage')->first();
        if ($vatSetting && $vatSetting->setting_value !== '' && is_numeric($vatSetting->setting_value)) {
            return max(0, floatval($vatSetting->setting_value));
        }
        return 10.0;
    }
    public function index(Request $request)
    {
        $query = Invoice::with(['patient', 'appointment']);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('invoice_code', 'like', "%{$search}%")
                  ->orWhereHas('patient', function ($pq) use ($search) {
                      $pq->where('name', 'like', "%{$search}%")
                         ->orWhere('phone', 'like', "%{$search}%")
                         ->orWhere('patient_code', 'like', "%{$search}%");
                  });
            });
        }
        
        $invoices = $query->latest()->paginate(15);
        return view('receptionist.invoices.index', compact('invoices'));
    }

    private function ensureDefaultMedicinesAndServices(): void
    {

        if (Medicine::count() === 0) {
            $defaultMedicines = [
                ['name' => 'Gói thuốc kháng viêm - giảm đau cơ bản (3 ngày)', 'category' => 'Gói đơn thuốc', 'unit' => 'Liệu trình', 'import_price' => 60000, 'price' => 120000, 'stock_quantity' => 100],
                ['name' => 'Gói thuốc sau nhổ răng khôn / Tiểu phẫu (5 ngày)', 'category' => 'Gói đơn thuốc', 'unit' => 'Liệu trình', 'import_price' => 130000, 'price' => 250000, 'stock_quantity' => 100],
                ['name' => 'Kháng sinh Amoxicillin + Acid Clavulanic 625mg', 'category' => 'Kháng sinh', 'unit' => 'Hộp (14 viên)', 'import_price' => 65000, 'price' => 95000, 'stock_quantity' => 80],
                ['name' => 'Thuốc giảm đau - kháng viêm Ibuprofen 400mg', 'category' => 'Giảm đau', 'unit' => 'Vỉ (10 viên)', 'import_price' => 15000, 'price' => 30000, 'stock_quantity' => 150],
                ['name' => 'Thuốc chống phù nề Alpha Choay', 'category' => 'Chống viêm', 'unit' => 'Hộp (20 viên)', 'import_price' => 45000, 'price' => 65000, 'stock_quantity' => 120],
                ['name' => 'Nước súc miệng sát khuẩn Chlorhexidine 0.12%', 'category' => 'Chăm sóc răng', 'unit' => 'Chai 250ml', 'import_price' => 55000, 'price' => 85000, 'stock_quantity' => 90],
                ['name' => 'Gel bôi nhiệt miệng & viêm lợi Kamistad-Gel N', 'category' => 'Thuốc bôi', 'unit' => 'Tuýp 10g', 'import_price' => 38000, 'price' => 55000, 'stock_quantity' => 70],
            ];
            foreach ($defaultMedicines as $med) {
                Medicine::firstOrCreate(['name' => $med['name']], $med);
            }
        } else {
            // Đảm bảo thuốc trong kho nếu chưa có giá bán thì có giá mặc định hợp lý
            Medicine::where('price', '<=', 0)->update(['price' => 50000]);
        }
    }

    public function create(Request $request)
    {
        $this->ensureDefaultMedicinesAndServices();

        $appointment = null;
        if ($request->filled('appointment_id')) {
            $appointment = Appointment::with([
                'patient',
                'service',
                'medicalRecord.details.service',
                'medicalRecord.prescription.details.medicine'
            ])->find($request->appointment_id);
        }

        $patients = Patient::orderBy('name')->get();
        $services = Service::where('is_active', true)->orderBy('name')->get();
        $medicines = Medicine::orderBy('name')->get();
        $appointments = Appointment::with([
                'patient',
                'service',
                'medicalRecord.details.service',
                'medicalRecord.prescription.details.medicine'
            ])
            ->whereIn('status', ['completed', 'in_progress', 'waiting', 'confirmed'])
            ->latest('appointment_time')
            ->limit(50)
            ->get();

        $vatRate = $this->getVatRate();
        
        return view('receptionist.invoices.create', compact('appointment', 'patients', 'services', 'medicines', 'appointments', 'vatRate'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'patient_id' => 'required|exists:patients,id',
            'appointment_id' => 'nullable|integer|exists:appointments,id',
            'items' => 'required|array|min:1',
            'items.*.service_id' => 'nullable|integer|exists:services,id',
            'items.*.medicine_id' => 'nullable|integer|exists:medicines,id',
            'items.*.quantity' => 'required|integer|min:1',
            'discount' => 'nullable|numeric|min:0'
        ], [
            'items.required' => 'Vui lòng tích chọn ít nhất 1 Dịch vụ khám hoặc Thuốc để lập hóa đơn.',
            'items.min' => 'Vui lòng tích chọn ít nhất 1 Dịch vụ khám hoặc Thuốc để lập hóa đơn.',
        ]);

        $items = InvoiceItemCatalog::normalize($request->items);
        $vatRate = $this->getVatRate();
        $totalAmount = array_sum(array_column($items, 'total_price'));

        $discount = $request->discount ?? 0;
        $amountAfterDiscount = max(0, $totalAmount - $discount);
        $vatAmount = $amountAfterDiscount * ($vatRate / 100);
        $finalAmount = $amountAfterDiscount + $vatAmount;

        try {
            $invoice = DB::transaction(function () use ($request, $items, $totalAmount, $discount, $vatAmount, $finalAmount) {
                if ($request->filled('appointment_id')) {
                    $appointment = Appointment::whereKey($request->appointment_id)->lockForUpdate()->firstOrFail();
                    if ((int) $appointment->patient_id !== (int) $request->patient_id || $appointment->invoice()->exists()) {
                        throw ValidationException::withMessages(['appointment_id' => 'Lịch hẹn không thuộc bệnh nhân hoặc đã có hóa đơn.']);
                    }
                }

                $invoice = Invoice::create([
                    'invoice_code' => 'HD' . date('YmdHis') . random_int(100, 999),
                    'patient_id' => $request->patient_id,
                    'appointment_id' => $request->appointment_id,
                    'total_amount' => $totalAmount,
                    'discount' => $discount,
                    'vat_amount' => $vatAmount,
                    'final_amount' => $finalAmount,
                    'status' => round($finalAmount, 2) === 0.0 ? 'paid' : 'unpaid'
                ]);

                foreach ($items as $item) {
                    InvoiceDetail::create([
                        'invoice_id' => $invoice->id,
                        'service_id' => $item['service_id'],
                        'medicine_id' => $item['medicine_id'],
                        'item_name' => $item['item_name'],
                        'unit_price' => $item['unit_price'],
                        'quantity' => $item['quantity'],
                        'total_price' => $item['total_price'],
                    ]);
                }

                if ($invoice->status === 'paid') {
                    $invoice->deductMedicineStock();
                }

                return $invoice;
            });
        } catch (InvoiceStockException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()->route('receptionist.invoices.show', $invoice)->with('success', 'Đã tạo hóa đơn tự động thành công.');
    }

    public function show(Invoice $invoice)
    {
        $invoice->load(['patient', 'details', 'payments', 'appointment.doctor.user', 'appointment.medicalRecord.prescription.details.medicine']);

        $settings = SystemSetting::pluck('setting_value', 'setting_key')->toArray();
        $services = Service::where('is_active', true)->orderBy('name')->get();
        $medicines = Medicine::orderBy('name')->get();
        return view('receptionist.invoices.show', compact('invoice', 'settings', 'services', 'medicines'));
    }

    public function update(Request $request, Invoice $invoice)
    {
        $request->validate([
            'items' => 'required|array|min:1',
            'items.*.service_id' => 'nullable|integer|exists:services,id',
            'items.*.medicine_id' => 'nullable|integer|exists:medicines,id',
            'items.*.existing_detail_id' => 'nullable|integer',
            'items.*.quantity' => 'required|integer|min:1',
            'discount' => 'nullable|numeric|min:0',
        ], [
            'items.required' => 'Vui lòng chọn ít nhất 1 Dịch vụ khám hoặc Thuốc.',
            'items.min' => 'Vui lòng chọn ít nhất 1 Dịch vụ khám hoặc Thuốc.',
        ]);

        try {
            $error = DB::transaction(function () use ($request, $invoice) {
                $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
                if ($invoice->status !== 'unpaid') {
                    return 'Không thể chỉnh sửa hóa đơn đã thanh toán hoặc đã hủy.';
                }

                $items = InvoiceItemCatalog::normalize($request->items, $invoice);
                $vatRate = $this->getVatRate();
                $totalAmount = array_sum(array_column($items, 'total_price'));

                $discount = $request->discount ?? 0;
                $amountAfterDiscount = max(0, $totalAmount - $discount);
                $vatAmount = $amountAfterDiscount * ($vatRate / 100);
                $finalAmount = $amountAfterDiscount + $vatAmount;

                $paid = (float) $invoice->payments()->where('status', 'completed')->sum('amount');
                if (round($finalAmount, 2) < round($paid, 2)) {
                    return 'Tổng hóa đơn không thể thấp hơn số tiền đã thu.';
                }

                $settled = round($finalAmount, 2) === round($paid, 2);
                $invoice->update([
                    'total_amount' => $totalAmount,
                    'discount' => $discount,
                    'vat_amount' => $vatAmount,
                    'final_amount' => $finalAmount,
                    'status' => $settled ? 'paid' : 'unpaid',
                ]);

                $invoice->details()->delete();
                foreach ($items as $item) {
                    InvoiceDetail::create([
                        'invoice_id' => $invoice->id,
                        'service_id' => $item['service_id'],
                        'medicine_id' => $item['medicine_id'],
                        'item_name' => $item['item_name'],
                        'unit_price' => $item['unit_price'],
                        'quantity' => $item['quantity'],
                        'total_price' => $item['total_price'],
                    ]);
                }

                if ($settled) {
                    $invoice->deductMedicineStock();
                }

                return null;
            });
        } catch (InvoiceStockException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        if ($error) {
            return back()->with('error', $error);
        }

        return redirect()->route('receptionist.invoices.show', $invoice)->with('success', 'Đã cập nhật Dịch vụ & Thuốc và tự động tính lại số tiền cần thanh toán!');
    }

    public function resetFromDoctor(Invoice $invoice)
    {
        try {
            $error = DB::transaction(fn () => $this->restoreDoctorItems($invoice->id));
        } catch (InvoiceStockException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        if ($error !== null) {
            return back()->with('error', $error);
        }

        return redirect()->route('receptionist.invoices.show', $invoice)
            ->with('success', 'Đã khôi phục toàn bộ Dịch vụ & Thuốc gốc theo đúng đơn Bác sĩ đã kê!');
    }

    private function restoreDoctorItems(int $invoiceId): ?string
    {
        $invoice = Invoice::whereKey($invoiceId)->lockForUpdate()->firstOrFail();
        if ($invoice->status !== 'unpaid') {
            return 'Hóa đơn đã thanh toán hoặc đã hủy, không thể khôi phục.';
        }

        $appointment = $invoice->appointment;
        if (!$appointment || !$appointment->medicalRecord) {
            return 'Không tìm thấy hồ sơ bệnh án của Bác sĩ cho lịch hẹn này.';
        }

        $medicalRecord = $appointment->medicalRecord;
        $items = [];

        if ($appointment->service) {
            $items[] = [
                'service_id' => $appointment->service->id,
                'item_name' => $appointment->service->name,
                'unit_price' => (float) $appointment->service->price,
                'quantity' => 1,
            ];
        }

        // 1. Dịch vụ / thủ thuật khám
        if ($medicalRecord->details && $medicalRecord->details->count() > 0) {
            foreach ($medicalRecord->details as $detail) {
                if ($detail->service) {
                    $itemLabel = 'Dịch vụ/Thủ thuật: ' . $detail->service->name;
                    if (!empty($detail->note)) {
                        $itemLabel .= ' (' . $detail->note . ')';
                    }
                    $items[] = [
                        'service_id' => $detail->service->id,
                        'item_name' => $itemLabel,
                        'unit_price' => floatval($detail->service->price),
                        'quantity' => max(1, intval($detail->quantity)),
                    ];
                }
            }
        }

        // 2. Thuốc kê đơn
        if ($medicalRecord->prescription && $medicalRecord->prescription->details) {
            foreach ($medicalRecord->prescription->details as $presDetail) {
                $medPrice = 0;
                $unitLabel = $presDetail->dosage ?: 'Đơn vị';
                if ($presDetail->medicine && floatval($presDetail->medicine->price) > 0) {
                    $medPrice = floatval($presDetail->medicine->price);
                    $unitLabel = $presDetail->medicine->unit ?: $unitLabel;
                } else {
                    $matchedMed = Medicine::where('name', $presDetail->medicine_name)->first();
                    $medPrice = ($matchedMed && floatval($matchedMed->price) > 0) ? floatval($matchedMed->price) : 15000;
                }
                $items[] = [
                    'medicine_id' => $presDetail->medicine_id,
                    'item_name' => 'Thuốc: ' . $presDetail->medicine_name . ' (' . $unitLabel . ')',
                    'unit_price' => $medPrice,
                    'quantity' => max(1, intval($presDetail->quantity)),
                ];
            }
        }

        if (empty($items)) {
            $consultation = Service::where('service_code', 'SV001')->where('is_active', true)->first();
            if ($consultation) {
                $items[] = [
                    'service_id' => $consultation->id,
                    'item_name' => $consultation->name,
                    'unit_price' => (float) $consultation->price,
                    'quantity' => 1,
                ];
            }
        }

        $totalAmount = 0;
        foreach ($items as $it) {
            $totalAmount += $it['unit_price'] * $it['quantity'];
        }

        $vatRate = $this->getVatRate();
        $vatAmount = $totalAmount * ($vatRate / 100);
        $finalAmount = $totalAmount + $vatAmount;

        $paid = (float) $invoice->payments()->where('status', 'completed')->sum('amount');
        if (round($finalAmount, 2) < round($paid, 2)) {
            return 'Tổng hóa đơn không thể thấp hơn số tiền đã thu.';
        }

        $settled = round($finalAmount, 2) === round($paid, 2);
        $invoice->update([
            'total_amount' => $totalAmount,
            'discount' => 0,
            'vat_amount' => $vatAmount,
            'final_amount' => $finalAmount,
            'status' => $settled ? 'paid' : 'unpaid',
        ]);

        $invoice->details()->delete();
        foreach ($items as $it) {
            InvoiceDetail::create([
                'invoice_id' => $invoice->id,
                'service_id' => $it['service_id'] ?? null,
                'medicine_id' => $it['medicine_id'] ?? null,
                'item_name' => $it['item_name'],
                'unit_price' => $it['unit_price'],
                'quantity' => $it['quantity'],
                'total_price' => $it['unit_price'] * $it['quantity'],
            ]);
        }

        if ($settled) {
            $invoice->deductMedicineStock();
        }

        return null;
    }

    public function print(Invoice $invoice)
    {
        $invoice->load(['patient', 'details', 'payments', 'appointment.doctor.user', 'appointment.medicalRecord.prescription.details.medicine']);
        $settings = SystemSetting::pluck('setting_value', 'setting_key')->toArray();
        return view('receptionist.invoices.print', compact('invoice', 'settings'));
    }

    public function pay(Request $request, Invoice $invoice)
    {
        $request->validate([
            'payment_method' => ['required', 'string', \Illuminate\Validation\Rule::in([
                'Chuyển khoản (VietQR)', 'Tiền mặt', 'Thẻ POS', 'cash', 'bank_transfer', 'pos',
            ])],
            'amount' => 'required|numeric|min:0|decimal:0,2',
        ]);

        try {
            $result = DB::transaction(function () use ($request, $invoice) {
                $lockedInvoice = Invoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();

                if ($lockedInvoice->status !== 'unpaid') {
                    return [
                        'error' => $lockedInvoice->status === 'paid'
                            ? 'Hóa đơn này đã được thanh toán đầy đủ trước đó.'
                            : 'Không thể thanh toán hóa đơn đã hủy.'
                    ];
                }

                $alreadyPaid = (float) $lockedInvoice->payments()
                    ->where('status', 'completed')
                    ->sum('amount');
                $remaining = max(0, round((float) $lockedInvoice->final_amount - $alreadyPaid, 2));
                if ((float) $request->amount === 0.0 && $remaining > 0) {
                    throw ValidationException::withMessages(['amount' => 'Vui lòng nhập số tiền lớn hơn 0.']);
                }
                if ((float) $request->amount > $remaining) {
                    return ['error' => 'Số tiền thanh toán vượt quá số dư còn phải thu (' . number_format($remaining, 0, ',', '.') . ' đ).'];
                }

                if ((float) $request->amount > 0) {
                    Payment::create([
                        'invoice_id' => $lockedInvoice->id,
                        'payment_method' => $request->payment_method,
                        'amount' => $request->amount,
                        'status' => 'completed'
                    ]);
                }

                $totalPaid = floatval($lockedInvoice->payments()->where('status', 'completed')->sum('amount'));
                $stockMsg = '';

                if (round($totalPaid, 2) >= round((float) $lockedInvoice->final_amount, 2)) {
                    $lockedInvoice->update(['status' => 'paid']);
                    $deducted = $lockedInvoice->deductMedicineStock();
                    if ($deducted > 0) {
                        $stockMsg = " Đã tự động trừ tồn kho {$deducted} mặt hàng thuốc.";
                    }
                }

                return ['success' => 'Thanh toán thành công.' . $stockMsg];
            });
        } catch (InvoiceStockException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        if (isset($result['error'])) {
            return redirect()->route('receptionist.invoices.show', $invoice)->with('error', $result['error']);
        }

        return redirect()->route('receptionist.invoices.show', $invoice)->with('success', $result['success']);
    }
}
