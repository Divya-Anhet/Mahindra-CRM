<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\CustomerImportRequest;
use App\Models\AutoStand;
use App\Models\CustomerImport;
use App\Models\CustomerImportRow;
use App\Services\CustomerImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CustomerImportController extends Controller
{
    public function index(): View
    {
        return view('master.customers.imports', [
            'imports' => CustomerImport::with('uploadedBy:id,name')->latest('id')->paginate(20),
        ]);
    }

    public function store(CustomerImportRequest $request, CustomerImporter $importer): RedirectResponse
    {
        $import = $importer->read($request->file('file'), $request->user());

        return redirect()->route('admin.customer-imports.show', $import);
    }

    public function show(Request $request, CustomerImport $import, CustomerImporter $importer): View
    {
        $filters = $request->validate(['state' => ['nullable', Rule::in([...array_keys(CustomerImportRow::STATES), 'unmatched'])]]);
        $state = $filters['state'] ?? null;

        return view('master.customers.import', [
            'import' => $import,
            'state' => $state,
            'counts' => $import->rows()->toBase()->select('state')->selectRaw('COUNT(*) as total')->groupBy('state')->pluck('total', 'state'),
            'unmatched' => $importer->unmatchedStands($import),
            'stands' => AutoStand::orderBy('name')->get(['id', 'name', 'locality']),
            'rows' => $import->rows()->with('stand:id,name')
                ->when($state === 'unmatched', fn ($query) => $query->whereNull('stand_id')->whereNotNull('stand_name'))
                ->when($state !== null && $state !== 'unmatched', fn ($query) => $query->where('state', $state))
                ->orderBy('row_number')->paginate(50)->withQueryString(),
        ]);
    }

    public function update(Request $request, CustomerImport $import, CustomerImporter $importer): RedirectResponse
    {
        $input = $request->validate([
            'stand_matches' => ['nullable', 'array'],
            'stand_matches.*' => ['nullable', 'integer', 'exists:auto_stands,id'],
        ]);
        $summary = $importer->save($import, $input['stand_matches'] ?? [], $request->user())->summary;

        return redirect()->route('admin.customers.index')->with('success',
            "{$summary['created']} customers added, {$summary['linked']} linked to existing leads, {$summary['existing']} already present and {$summary['skipped']} skipped.");
    }

    public function destroy(Request $request, CustomerImport $import, CustomerImporter $importer): RedirectResponse
    {
        $importer->discard($import, $request->user());

        return redirect()->route('admin.customer-imports.index')->with('success', 'File discarded. No customers were changed.');
    }
}
