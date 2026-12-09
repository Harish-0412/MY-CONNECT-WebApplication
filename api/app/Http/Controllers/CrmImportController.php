<?php

namespace App\Http\Controllers;

use App\Crm\ImportTable;
use App\Crm\LeadImports;
use App\Identity\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use stdClass;

final class CrmImportController
{
    public function __construct(private WorkforceAccess $access, private LeadImports $imports) {}

    public function upload(Request $request): JsonResponse
    {
        $this->actor($request);
        $input = $request->validate(['branch_id' => ['required', 'string', 'max:48'], 'request_id' => ['required', 'uuid'],
            'file' => ['required', 'file', 'max:'.(ImportTable::MAX_BYTES / 1024), 'extensions:csv,xlsx'],
            'columns' => ['nullable', 'string', 'json', 'max:20000']]);
        $mapping = json_decode($input['columns'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        Validator::make(['columns' => $mapping], ['columns' => ['present', 'array', 'max:128'],
            'columns.*' => ['required', 'string', 'max:120']])->validate();
        $input['columns'] = $mapping;
        $contents = $input['file']->get();
        if ($contents === false || $contents === '') {
            throw ValidationException::withMessages(['file' => 'Upload a nonempty CSV or XLSX file.']);
        }
        $id = $this->imports->upload($request->user(), $input, $contents, strtolower($input['file']->getClientOriginalExtension()));

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request);
        $request->validate(['page' => ['integer', 'min:1', 'max:1000000']]);
        $batch = $this->imports->get($actor, $id);
        $page = DB::table('crm_import_rows')->where('import_id', $id)
            ->when($batch->status !== 'ready', fn ($query) => $query->whereRaw('1 = 0'))
            ->orderBy('number')->paginate(50, ['preview']);

        return response()->json(['data' => [
            'id' => $batch->id, 'branch_id' => $batch->branch_id, 'revision' => (int) $batch->revision,
            'status' => $batch->status, 'catalog_version' => $batch->catalog_version, 'error' => $batch->error,
            'expires_at' => Carbon::parse($batch->expires_at, 'UTC')->toISOString(),
            'rows' => array_map(function ($row): array {
                $preview = $this->imports->decode($row->preview);
                $preview['errors'] = (object) $preview['errors'];

                return $preview;
            }, $page->items()),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
            'result' => $batch->result === null ? null : json_decode($batch->result, flags: JSON_THROW_ON_ERROR),
        ]]);
    }

    public function refresh(Request $request, string $id): JsonResponse
    {
        $this->actor($request);
        $input = $request->validate(['revision' => ['required', 'integer', 'min:1']]);
        $this->imports->refresh($request->user(), $id, (int) $input['revision']);

        return response()->json(['data' => ['id' => $id]]);
    }

    public function commit(Request $request, string $id): JsonResponse
    {
        $this->actor($request);
        $input = $request->validate([
            'revision' => ['required', 'integer', 'min:1'], 'decisions' => ['sometimes', 'array', 'list', 'max:1000'],
            'decisions.*' => ['array:row,action,contact_id,contact_row'],
            'decisions.*.row' => ['required', 'integer', 'min:1', 'distinct'],
            'decisions.*.action' => ['required', 'in:create,use_contact,reuse_row,skip'],
            'decisions.*.contact_id' => ['required_if:decisions.*.action,use_contact', 'prohibited_unless:decisions.*.action,use_contact', 'ulid'],
            'decisions.*.contact_row' => ['required_if:decisions.*.action,reuse_row', 'prohibited_unless:decisions.*.action,reuse_row', 'integer', 'min:1'],
        ]);

        return response()->json(['data' => $this->imports->commit($request->user(), $id, $input)]);
    }

    private function actor(Request $request): stdClass
    {
        return $this->access->authorize($request->attributes->get('workforce.employee'), 'crm.intake');
    }
}
