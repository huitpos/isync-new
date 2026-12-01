<?php

namespace App\DataTables\Branch;

use App\Models\ChargeAccount as Model;
use Yajra\DataTables\Html\Column;
use Yajra\DataTables\EloquentDataTable;
use Yajra\DataTables\Services\DataTable;
use Yajra\DataTables\Html\Builder as HtmlBuilder;
use Illuminate\Database\Eloquent\Builder as QueryBuilder;

class ChargeAccountsDataTable extends DataTable
{
    /**
     * Build the DataTable class.
     *
     * @param QueryBuilder $query Results from query() method.
     */
    private ?array $balances = null;

    private function balanceOf(Model $data): float
    {
        if ($this->balances === null) {
            $this->balances = \App\Support\ChargeBalance::unpaid(Model::where('branch_id', $this->branch_id)->pluck('id')->all());
        }
        return $this->balances[$data->id] ?? 0;
    }

    public function dataTable(QueryBuilder $query): EloquentDataTable
    {
        return (new EloquentDataTable($query))
            // [CL-060] what the customer still owes and what is left of the limit; red when over
            ->addColumn('unpaid', fn (Model $data) => number_format($this->balanceOf($data), 2))
            ->addColumn('available', function (Model $data) {
                $left = (float) $data->credit_limit - $this->balanceOf($data);
                return $left < 0 ? '<span class="text-danger fw-bold">' . number_format($left, 2) . ' OVER</span>' : number_format($left, 2);
            })
            ->rawColumns(['available', 'name', 'actions'])
            ->addColumn('name', function (Model $data) {
                return view('company.datatables._link', [
                    'url' => route('branch.charge-accounts.show', ['companySlug' => $this->company_slug, 'branchSlug' => $this->branch_slug, 'charge_account' => $data->id]),
                    'text' => $data->name,
                ]);
            })
            ->addColumn('actions', function (Model $data) {
                if (!\App\Support\ChargeBalance::isAdmin(auth()->user())) return ''; // CL-060: only Admin edits
                return view('company.datatables._actions', [
                    'param' => ['charge_account' => $data->id, 'companySlug' => $this->company_slug, 'branchSlug' => $this->branch_slug],
                    'route' => 'branch.charge-accounts',
                ]);
            });
    }


    /**
     * Get the query source of dataTable.
     */
    public function query(Model $model): QueryBuilder
    {
        return $model->newQuery()
            ->where('branch_id', $this->branch_id)
            ->with([
                'createdBy',
            ]);
    }

    /**
     * Optional method if you want to use the html builder.
     */
    public function html(): HtmlBuilder
    {
        return $this->builder()
            ->setTableId('clusters-table')
            ->columns($this->getColumns())
            ->minifiedAjax()
            ->dom('rt' . "<'row'<'col-sm-12 col-md-5'l><'col-sm-12 col-md-7'p>i>",)
            ->addTableClass('table align-middle table-striped table-row-bordered fs-6 gy-5 gs-7 dataTable no-footer text-gray-600 fw-semibold')
            ->setTableHeadClass('text-start text-muted fw-bold fs-7 text-uppercase gs-0')
            ->orderBy(0, 'asc')
            ->drawCallback("function() {" . file_get_contents(resource_path('views/datatables/_common-scripts.js')) . "}");
    }

    /**
     * Get the dataTable columns definition.
     */
    public function getColumns(): array
    {
        return [
            Column::make('id')->visible(false),
            Column::make('name'),
            Column::make('credit_limit')->title('limit'),
            Column::computed('unpaid'),
            Column::computed('available'),
            Column::make('contact_number'),
            Column::make('email'),
            Column::make('created_by.name', 'createdBy.name')->title('created by'),
            Column::make('status'),
            Column::computed('actions')
                ->exportable(false)
                ->printable(false),
        ];
    }

    /**
     * Get the filename for export.
     */
    protected function filename(): string
    {
        return 'Users_' . date('YmdHis');
    }
}
