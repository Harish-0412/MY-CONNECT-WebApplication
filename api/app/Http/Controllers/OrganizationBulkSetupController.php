<?php

namespace App\Http\Controllers;

use App\Identity\OrganizationBulkSetup;
use App\Identity\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use stdClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class OrganizationBulkSetupController
{
    public function __construct(private WorkforceAccess $access, private OrganizationBulkSetup $bulkSetup) {}

    public function template(Request $request): StreamedResponse
    {
        $this->actor($request);
        $input = $request->validate(['format' => ['sometimes', 'string', 'in:csv,xlsx']]);

        return $this->bulkSetup->templateResponse($input['format'] ?? 'xlsx');
    }

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:1000000']]);
        $page = $this->bulkSetup->list($actor, (int) ($input['page'] ?? 1));

        return response()->json([
            'data' => $page->items(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $input = $request->validate([
            'request_id' => ['required', 'uuid'],
            'file' => ['required', 'file'],
        ]);
        $file = $request->file('file');
        abort_unless($file !== null && $file->isValid(), 422, 'Upload a readable CSV or XLSX file.');
        $result = $this->bulkSetup->preview($actor, Arr::except($input, 'file'), $file);

        return response()->json(['data' => $result], $result['replayed'] ? 200 : 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->bulkSetup->show($this->actor($request), $id)]);
    }

    public function rows(Request $request, string $id): JsonResponse
    {
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:1000000']]);

        return response()->json($this->bulkSetup->rows($this->actor($request), $id, (int) ($input['page'] ?? 1)));
    }

    public function commit(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request);

        return response()->json(['data' => $this->bulkSetup->commit($request->user(), $actor, $id)]);
    }

    private function actor(Request $request): stdClass
    {
        $actor = $this->access->authorize($request->attributes->get('workforce.employee'), 'organization.manage');
        abort_unless($actor->role === 'super_admin', 403);

        return $actor;
    }
}
