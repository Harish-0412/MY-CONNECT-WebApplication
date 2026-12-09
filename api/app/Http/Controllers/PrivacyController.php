<?php

namespace App\Http\Controllers;

use App\Crm\PrivacyCases;
use App\Identity\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class PrivacyController
{
    public function __construct(private WorkforceAccess $access, private PrivacyCases $cases) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request, 'privacy.read');
        $input = $request->validate(['status' => ['nullable', Rule::in(array_keys(PrivacyCases::TRANSITIONS))],
            'kind' => ['nullable', Rule::in(PrivacyCases::KINDS)], 'page' => ['integer', 'min:1', 'max:1000000']]);
        $page = $this->cases->list($actor, array_filter($input, fn ($value) => $value !== null));

        return response()->json(['data' => $page->items(), 'meta' => [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $this->actor($request, 'privacy.manage');
        $input = $request->validate([
            'branch_id' => ['required', 'string', 'max:48'],
            'kind' => ['required', Rule::in(PrivacyCases::KINDS)],
            'channel' => ['required', Rule::in(PrivacyCases::CHANNELS)],
            'contact_id' => ['nullable', 'ulid', 'prohibits:phone,country'],
            'subject_name' => ['required_without:contact_id', 'nullable', 'string', 'max:150'],
            'phone' => ['required_without:contact_id', 'nullable', 'string', 'max:40', 'regex:/^[+0-9(). \-]+$/D'],
            'country' => ['required_without:contact_id', 'nullable', 'string', 'size:2'],
            'details' => ['nullable', 'string', 'max:2000'],
        ]);

        return response()->json(['data' => $this->cases->open($actor, $input)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->cases->show($this->actor($request, 'privacy.read'), $id)]);
    }

    public function transition(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request, 'privacy.manage');
        $input = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'status' => ['required', Rule::in(['verifying', 'approved', 'rejected'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json(['data' => $this->cases->transition($actor, $id, $input)]);
    }

    public function fulfil(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request, 'privacy.manage');
        $input = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:500'],
            'retention_hold' => ['nullable', 'boolean'],
        ]);

        return response()->json(['data' => $this->cases->fulfil($actor, $id, $input)]);
    }

    public function preferences(Request $request, string $contact): JsonResponse
    {
        return response()->json(['data' => $this->cases->preferences($this->actor($request, 'privacy.read'), $contact)]);
    }

    public function savePreference(Request $request, string $contact): JsonResponse
    {
        $actor = $this->actor($request, 'privacy.manage');
        $input = $request->validate([
            'channel' => ['required', Rule::in(PrivacyCases::CHANNELS)],
            'purpose' => ['required', Rule::in(PrivacyCases::PURPOSES)],
            'state' => ['required', Rule::in(PrivacyCases::STATES)],
            'source' => ['required', 'string', 'max:40'],
            'evidence' => ['nullable', 'string', 'max:500'],
            'expires_at' => ['nullable', 'date'],
        ]);

        return response()->json(['data' => $this->cases->savePreference($actor, $contact, $input)]);
    }

    private function actor(Request $request, string $permission): \stdClass
    {
        return $this->access->authorize($request->attributes->get('workforce.employee'), $permission);
    }
}
