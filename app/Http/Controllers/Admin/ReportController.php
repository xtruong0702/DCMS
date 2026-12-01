<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Appointment;
use App\Models\Medicine;
use App\Models\Payment;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\Response;

class ReportController extends Controller
{
    protected function resolvePeriod(Request $request): array
    {
        $rawMonth = $request->input('month');
        $rawYear = $request->input('year');

        $month = (is_numeric($rawMonth) && (int) $rawMonth >= 1 && (int) $rawMonth <= 12)
            ? (int) $rawMonth
            : Carbon::now()->month;

        $year = (is_numeric($rawYear) && (int) $rawYear >= 2020 && (int) $rawYear <= 2100)
            ? (int) $rawYear
            : Carbon::now()->year;

        return [$month, $year];
    }

    public function index(Request $request)
    {
        [$month, $year] = $this->resolvePeriod($request);

        $startDate = Carbon::create($year, $month, 1)->startOfMonth();
        $endDate = Carbon::create($year, $month, 1)->endOfMonth();

        $receiptsInPeriod = fn ($query) => $query->where('status', 'completed')
            ->whereBetween('created_at', [$startDate, $endDate]);
        $collectedInvoices = Invoice::with(['details', 'appointment.doctor.user'])
            ->whereHas('payments', $receiptsInPeriod)
            ->withSum(['payments as collected_in_period' => $receiptsInPeriod], 'amount')->get();
        $settledInvoices = Invoice::where('status', 'paid')
            ->where(function ($query) use ($receiptsInPeriod, $startDate, $endDate) {
                $query->where(fn ($invoice) => $invoice->whereHas('payments', $receiptsInPeriod)
                    ->whereDoesntHave('payments', fn ($payment) => $payment->where('status', 'completed')
                        ->where('created_at', '>', $endDate)))
                    ->orWhere(fn ($invoice) => $invoice->where('final_amount', 0)
                        ->whereBetween('created_at', [$startDate, $endDate]));
            });

        $dailyRevenue = $this->dailyReceipts($startDate, $endDate);
        $totalRevenue = $dailyRevenue->sum('total');
        $totalVat = $dailyRevenue->sum('vat_total');
        $totalDiscount = (clone $settledInvoices)->sum('discount');
        $paidInvoiceCount = $settledInvoices->count();

        $unpaidAmount = Invoice::where('status', 'unpaid')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->withSum(['payments as collected_amount' => fn ($query) => $query->where('status', 'completed')], 'amount')
            ->get()->sum(fn ($invoice) => max(0, (float) $invoice->final_amount - (float) $invoice->collected_amount));
        $unpaidInvoiceCount = Invoice::where('status', 'unpaid')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->count();

        $serviceRevenue = 0;
        $medicineRevenue = 0;
        $medicinePrefixes = ['thuốc:', 'đơn thuốc:', 'gói thuốc'];

        $serviceBreakdown = [];
        $doctorBreakdown = [];
        $paymentMethods = [
            'VietQR / Chuyển khoản' => 0,
            'Tiền mặt' => 0,
            'Khác' => 0,
        ];

        foreach ($collectedInvoices as $inv) {
            $collected = (float) $inv->collected_in_period;
            $netCollected = (float) $inv->final_amount > 0
                ? $collected * max(0, 1 - (float) $inv->vat_amount / (float) $inv->final_amount)
                : $collected;
            $detailTotal = (float) $inv->details->sum('total_price');
            foreach ($inv->details as $detail) {
                $lowerName = mb_strtolower(trim($detail->item_name));
                $isMedicine = $detail->medicine_id !== null;
                foreach ($medicinePrefixes as $prefix) {
                    if (str_starts_with($lowerName, $prefix)) {
                        $isMedicine = true;
                        break;
                    }
                }
                $lineTotal = $detailTotal > 0 ? (float) $detail->total_price * $netCollected / $detailTotal : 0;
                if ($isMedicine) {
                    $medicineRevenue += $lineTotal;
                } else {
                    $serviceRevenue += $lineTotal;
                    $cleanServiceName = preg_replace('/^(Dịch vụ\/Thủ thuật:|Dịch vụ:)\s*/iu', '', trim($detail->item_name));
                    if (!isset($serviceBreakdown[$cleanServiceName])) {
                        $serviceBreakdown[$cleanServiceName] = ['name' => $cleanServiceName, 'qty' => 0, 'revenue' => 0];
                    }
                    $serviceBreakdown[$cleanServiceName]['qty'] += max(1, intval($detail->quantity));
                    $serviceBreakdown[$cleanServiceName]['revenue'] += $lineTotal;
                }
            }

            // Hiệu suất doanh thu theo Bác sĩ
            if ($inv->appointment && $inv->appointment->doctor) {
                $doc = $inv->appointment->doctor;
                $docId = $doc->id;
                if (!isset($doctorBreakdown[$docId])) {
                    $doctorBreakdown[$docId] = [
                        'name' => $doc->user->name ?? ('Bác sĩ #' . $docId),
                        'specialty' => $doc->specialty ?? 'Răng Hàm Mặt',
                        'cases' => 0,
                        'revenue' => 0,
                    ];
                }
                $doctorBreakdown[$docId]['cases'] += 1;
                $doctorBreakdown[$docId]['revenue'] += $collected;
            }
        }

        $receiptsByMethod = Payment::where('status', 'completed')->whereBetween('created_at', [$startDate, $endDate])
            ->selectRaw('payment_method, SUM(amount) as total')->groupBy('payment_method')->get();
        foreach ($receiptsByMethod as $receipt) {
            $method = mb_strtolower(trim($receipt->payment_method));
            $category = match (true) {
                \Illuminate\Support\Str::contains($method, ['qr', 'chuyển khoản', 'bank']) => 'VietQR / Chuyển khoản',
                \Illuminate\Support\Str::contains($method, ['cash', 'tiền mặt']) => 'Tiền mặt',
                default => 'Khác',
            };
            $paymentMethods[$category] += (float) $receipt->total;
        }

        $topServices = collect($serviceBreakdown)->sortByDesc('revenue')->take(6)->values();
        $doctorStats = collect($doctorBreakdown)->sortByDesc('revenue')->values();

        // 2. Bệnh nhân mới trong tháng
        $newPatients = Patient::whereBetween('created_at', [$startDate, $endDate])->count();

        // 3. Số lượt khám hoàn thành & tổng lượt khám trong tháng
        $completedAppointments = Appointment::where('status', 'completed')
            ->whereBetween('appointment_time', [$startDate, $endDate])
            ->count();
        $totalAppointmentsMonth = Appointment::whereBetween('appointment_time', [$startDate, $endDate])->count();

        // 4. Doanh thu theo từng ngày trong tháng
        $dailyChartLabels = $dailyRevenue->map(fn ($d) => Carbon::parse($d->date)->format('d/m'))->values()->toArray();
        $dailyChartTotals = $dailyRevenue->map(fn ($d) => round(floatval($d->total)))->values()->toArray();

        // 5. Cảnh báo thuốc sắp hết tồn kho
        $lowStockMedicines = Medicine::where('stock_quantity', '<=', 20)
            ->orderBy('stock_quantity')
            ->get();

        return view('admin.reports.index', compact(
            'month',
            'year',
            'totalRevenue',
            'serviceRevenue',
            'medicineRevenue',
            'totalVat',
            'totalDiscount',
            'paidInvoiceCount',
            'unpaidAmount',
            'unpaidInvoiceCount',
            'newPatients',
            'completedAppointments',
            'totalAppointmentsMonth',
            'dailyRevenue',
            'dailyChartLabels',
            'dailyChartTotals',
            'paymentMethods',
            'topServices',
            'doctorStats',
            'lowStockMedicines'
        ));
    }

    public function export(Request $request)
    {
        [$month, $year] = $this->resolvePeriod($request);

        $startDate = Carbon::create($year, $month, 1)->startOfMonth();
        $endDate = Carbon::create($year, $month, 1)->endOfMonth();

        $dailyRevenue = $this->dailyReceipts($startDate, $endDate);

        $csvFileName = "baocao_doanhthu_{$month}_{$year}.csv";

        return response()->streamDownload(function () use ($dailyRevenue) {
            $handle = fopen('php://output', 'w');
            fprintf($handle, chr(0xEF) . chr(0xBB) . chr(0xBF));
            fputcsv($handle, ['Ngày', 'Số hóa đơn', 'Thuế VAT (VNĐ)', 'Tổng doanh thu thực thu (VNĐ)']);

            foreach ($dailyRevenue as $day) {
                fputcsv($handle, [
                    Carbon::parse($day->date)->format('d/m/Y'),
                    $day->invoice_count,
                    $day->vat_total,
                    $day->total,
                ]);
            }

            fclose($handle);
        }, $csvFileName, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function dailyReceipts(Carbon $start, Carbon $end)
    {
        return Payment::query()->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->where('payments.status', 'completed')
            ->whereBetween('payments.created_at', [$start, $end])
            ->selectRaw('DATE(payments.created_at) as date, COUNT(DISTINCT invoices.id) as invoice_count')
            ->selectRaw('SUM(payments.amount) as total')
            ->selectRaw('SUM(CASE WHEN invoices.final_amount > 0 THEN invoices.vat_amount * payments.amount / (invoices.final_amount * 1.0) ELSE 0 END) as vat_total')
            ->groupByRaw('DATE(payments.created_at)')->orderBy('date')->get();
    }
}
