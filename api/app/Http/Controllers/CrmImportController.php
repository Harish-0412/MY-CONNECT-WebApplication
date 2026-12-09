<?php

namespace App\Http\Controllers;

use App\Crm\ImportErrorExport;
use App\Crm\SpreadsheetImport;
use App\Identity\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CrmImportController
{
    public function __construct(private WorkforceAccess $access, private SpreadsheetImport $imports) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $input = $request->validate(['branch_id' => ['nullable', 'string', 'max:48'],
            'page' => ['integer', 'min:1', 'max:1000000']]);
        $page = $this->imports->list($actor, Arr::except($input, 'page'));

        return response()->json(['data' => $page->items(), 'meta' => $this->meta($page)]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $input = $request->validate([
            'branch_id' => ['required', 'string', 'max:48'],
            'request_id' => ['required', 'uuid'],
            'catalog_version' => ['nullable', 'string', 'size:64'],
            'file' => ['required', 'file'],
        ]);
        abort_unless(in_array($input['branch_id'], $this->access->branches($actor)->pluck('id')->all(), true), 404);
        $file = $request->file('file');
        abort_unless($file !== null && $file->isValid(), 422, 'Upload a readable CSV or XLSX file.');
        $result = $this->imports->preview($actor, $input['branch_id'], Arr::except($input, 'file'), $file);

        return response()->json(['data' => $result], $result['replayed'] ? 200 : 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->imports->show($this->actor($request), $id)]);
    }

    public function rows(Request $request, string $id): JsonResponse
    {
        $input = $request->validate(['page' => ['integer', 'min:1', 'max:1000000']]);
        $page = $this->imports->rows($this->actor($request), $id, (int) ($input['page'] ?? 1));

        return response()->json(['data' => $page['data'], 'meta' => $page['meta']]);
    }

    public function errors(Request $request, ImportErrorExport $export, string $id): StreamedResponse
    {
        return $export->response($this->imports->errorRows($this->actor($request), $id));
    }

    public function commit(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->imports->commit($this->actor($request), $id)]);
    }

    private function actor(Request $request): \stdClass
    {
        return $this->access->authorize($request->attributes->get('workforce.employee'), 'crm.import');
    }

    private function meta($page): array
    {
        return ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()];
    }
}
