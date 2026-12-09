<?php

namespace App\Http\Controllers;

use App\Identity\WorkforceAccess;
use App\Readiness\Readiness;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ReadinessController
{
    public function __construct(private WorkforceAccess $access, private Readiness $readiness) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->readiness->report($this->actor($request))]);
    }

    public function run(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->readiness->run($this->actor($request))], 201);
    }

    public function approve(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $input = $request->validate([
            'scope' => ['required', Rule::in(Readiness::SCOPES)],
            'decision' => ['required', Rule::in(Readiness::DECISIONS)],
            'reference' => ['required', 'string', 'max:200'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json(['data' => $this->readiness->recordApproval($actor, $input)], 201);
    }

    private function actor(Request $request): \stdClass
    {
        return $this->access->authorize($request->attributes->get('workforce.employee'), 'governance.manage');
    }
}
