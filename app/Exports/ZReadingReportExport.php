<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Events\AfterSheet;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;

use App\Models\Branch;
use App\Models\PaymentType;
use App\Models\DiscountType;
use App\Models\Payment;
use App\Models\Discount;
use App\Models\EndOfDay;
use App\Models\Transaction;
use App\Models\CutOff;
use Faker\Core\Number;

class ZReadingReportExport implements FromCollection, WithHeadings, WithMapping, WithCustomStartCell, WithEvents, ShouldAutoSize
{
    protected $startDate;
    protected $endDate;
    protected $branchId;
    protected $paymentTypes;
    protected $discountTypes;
    protected $numberOfColumns;
    protected $headers;

    public function __construct($branchId, $startDate, $endDate)
    {
        $this->branchId = $branchId;
        $this->startDate = $startDate;
        $this->endDate = $endDate;

        $branch = Branch::find($branchId);
        $this->paymentTypes = PaymentType::where('company_id', $branch->company_id)
            ->orWhere('company_id', null)
            ->orderBy('id')
            ->get();

        $this->discountTypes = DiscountType::where('company_id', $branch->company_id)
            ->orWhere('company_id', null)
            ->orderBy('id')
            ->get();

        $headers =  [
            'Machine #',
            'Date',
            'Z-Read No.',
            'Beginning Official Receipt',
            'Ending Official Receipt',
            'Beginning Balance',
            'Ending Balance',
            'Gross Sales',
            'Net Sales',
            'Vatable Sales',
            'Vat Exempt Sales',
            'Vat Discount',
            'Vat Amount',
            'Service Charge',
            'Short/Over', // CL-054
            'Cash Fund', // CL-054
        ];

        $paymentTypes = [];
        foreach ($this->paymentTypes as $paymentType) {
            $paymentTypes[] = $paymentType->name;
        }

        $headers =  array_merge($headers, $paymentTypes, [
            'Void',
        ]);

        $discountTypes = [];
        foreach ($this->discountTypes as $discountType) {
            $discountTypes[] = $discountType->name;
        }

        $headers = array_merge($headers, $discountTypes, [
            'Cashier Name',
            'X-reading beginning #',
            'X-reading ending #'
        ]);

        $this->numberOfColumns = count($headers);
        $this->headers = $headers;
    }

    /**
     * Return a collection of data for the export.
     *
     * @return \Illuminate\Support\Collection
     */
    public function collection()
    {
        $endOfDays = EndOfDay::where('branch_id', $this->branchId)
            ->whereRaw('COALESCE(generated_date, treg) BETWEEN ? AND ?', [$this->startDate, $this->endDate]) // CL-038: business date
            ->get();

        return new Collection($endOfDays);
    }

    /**
     * Define the headings for the export.
     *
     * @return array
     */
    public function headings(): array
    {
        return $this->headers;
    }

    public function map($endOfDays): array
    {
        $cutOffs = CutOff::where('branch_id', $endOfDays->branch_id)
            ->where([
                'end_of_day_id' => $endOfDays->end_of_day_id,
                'pos_machine_id' => $endOfDays->pos_machine_id, // CL-038: this machine's X readings only
            ])
            ->get();
        $cutOffIds = $cutOffs->pluck('cut_off_id')->unique()->toArray();

        $data = [
            $endOfDays->machine->machine_number, //Machine #
            $endOfDays->generated_date ?? $endOfDays->treg, //Date - CL-038: business date (when the Z was made)
            $endOfDays->reading_number, //Z-Read No.
            $endOfDays->beginning_or, //Beginning Official Receipt.
            $endOfDays->ending_or, //Ending Official Receipt
            number_format($endOfDays->beginning_amount ?: 0, 2), //Beginning Balance
            number_format($endOfDays->ending_amount ?: 0, 2), //Ending Balance
            number_format($endOfDays->gross_sales ?: 0, 2), //Gross Sales
            number_format($endOfDays->net_sales - $endOfDays->vat_amount, 2), //Net Sales
            number_format($endOfDays->vatable_sales ?: 0, 2), //Vatable Sales
            number_format($endOfDays->vat_exempt_sales ?: 0, 2), //Vat Exempt Sales
            number_format($endOfDays->vat_expense ?: 0, 2), //Vat Discount
            number_format($endOfDays->vat_amount ?: 0, 2), //Vat Amount
            number_format($endOfDays->total_service_charge ?: 0, 2), //Service Charge
            number_format((float) ($endOfDays->total_short_over ?? 0), 2), // CL-054 Short/Over (sum of the day's X)
            number_format((float) ($endOfDays->total_cash_fund ?? 0), 2), // CL-054 Cash Fund
        ];

        $split = \App\Support\PaymentSplit::byType($endOfDays->branch_id, $endOfDays->pos_machine_id, $cutOffIds); // CL-055: cash net of change
        foreach ($this->paymentTypes as $paymentType) {
            $data[] = number_format($split[$paymentType->id] ?? 0, 2);
        }

        $data[] = number_format($endOfDays->void_amount ?: 0, 2); //Void

        foreach ($this->discountTypes as $discountType) {
            $discounts = Discount::where([
                'discount_type_id' => $discountType->id,
                'branch_id' => $endOfDays->branch_id,
                'pos_machine_id' => $endOfDays->pos_machine_id, // CL-038
                'is_void' => false
            ])
            ->whereIn('cut_off_id', $cutOffIds)
            ->get();


            $data[] = number_format($discounts->sum('discount_amount') ?: 0, 2);
        }

        $data[] = $endOfDays->cashier_name; //Cashier Name
        $data[] = $endOfDays->beg_reading_number;
        $data[] = $endOfDays->end_reading_number; //Cashier Name

        return $data;
    }

    /**
     * Define the start cell for the export.
     *
     * @return string
     */
    public function startCell(): string
    {
        return 'A9'; // Data will start from cell A2
    }

    /**
     * Register events to modify the sheet.
     *
     * @return array
     */
    public function registerEvents(): array
    {
        $columnLetter = $this->getColumnLetter($this->numberOfColumns);
        $branch = Branch::find($this->branchId);
        $startDate = $this->startDate;
        $endDate = $this->endDate;

        return [
            AfterSheet::class => function(AfterSheet $event) use($columnLetter, $branch, $startDate, $endDate) {
                $event->sheet->mergeCells('A1:'.$columnLetter.'1');
                $event->sheet->setCellValue('A1', $branch->company->company_name);

                $event->sheet->getStyle('A1')->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
                $event->sheet->getStyle('A1')->getFont()->setBold(true);

                $event->sheet->mergeCells('A2:'.$columnLetter.'2');
                $event->sheet->setCellValue('A2', $branch->name);

                $event->sheet->getStyle('A2')->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);

                $event->sheet->mergeCells('A3:'.$columnLetter.'3');
                $event->sheet->setCellValue('A3', $branch->unit_floor_number . ', ' . $branch->street . ', ' . $branch->city->name . ', ' . $branch->province->name . ', ' . $branch->region->name);

                $event->sheet->getStyle('A3')->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);

                $event->sheet->mergeCells('A4:'.$columnLetter.'4');
                $event->sheet->setCellValue('A4', 'Z Reading Report');
                $event->sheet->getStyle('A4')->getFont()->setBold(true);

                $event->sheet->mergeCells('A5:'.$columnLetter.'5');
                $event->sheet->setCellValue('A5', 'Date range: ' . $startDate . ' - ' . $endDate);

                $event->sheet->mergeCells('A6:Q6');
                $event->sheet->setCellValue('A6', 'Date generated: ' . now()->format('Y-m-d H:i:s'));

                $event->sheet->mergeCells('A7:Q7');
                $event->sheet->setCellValue('A7', 'Created by: ' . auth()->user()->name);

                $totalRows = $event->sheet->getHighestRow();

                $totalColumns = [
                    'D',
                    'E',
                    'F',
                    'G',
                    'H',
                ];

                // $event->sheet->setCellValue('B' . ($totalRows + 1), 'Total');

                foreach ($totalColumns as $column) {
                    // $event->sheet->setCellValue($column . ($totalRows + 1), '=SUM('.$column.'10:' . $column . $totalRows . ')');
                }
            },
        ];
    }

    function getColumnLetter($columnNumber)
    {
        $letter = '';
        while ($columnNumber > 0) {
            $columnNumber--;
            $letter = chr(65 + ($columnNumber % 26)) . $letter;
            $columnNumber = intval($columnNumber / 26);
        }
        return $letter;
    }

}
