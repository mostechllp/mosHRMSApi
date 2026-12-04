<?php

namespace App\Http\Controllers\Api\Admin\Accounts;

use App\Http\Controllers\Api\ApiController;
use App\Models\AccountsDocument;
use App\Models\AccountsDocumentFolder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DocumentFolderApiController extends ApiController
{
    private const VALID_PERMISSION_TYPES = [
        'all_users',
        'custom',
    ];

    /**
     * List folders visible to the authenticated user.
     */
    public function index(): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $folders = AccountsDocumentFolder::query()
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->visibleTo($user)
            ->with('users:id,username,email')
            ->withCount('documents')
            ->orderBy('name')
            ->get();

        return $this->success($folders, 'Document folders retrieved successfully');
    }

    /**
     * Create a new document folder.
     */
    public function store(Request $request): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $userExistsRule = Rule::exists('users', 'id');
        if ($companyId) {
            $userExistsRule = $userExistsRule->where(fn ($q) => $q->where('company_id', $companyId));
        }

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('accounts_document_folders', 'name')
                    ->where(fn ($q) => $q->where('company_id', $companyId)->whereNull('deleted_at')),
            ],
            'permission_type' => ['required', Rule::in(self::VALID_PERMISSION_TYPES)],
            'user_ids' => 'nullable|array',
            'user_ids.*' => ['integer', $userExistsRule],
        ]);

        $folder = DB::transaction(function () use ($validated, $user, $companyId) {
            $folder = AccountsDocumentFolder::create([
                'company_id' => $companyId,
                'name' => trim($validated['name']),
                'permission_type' => $validated['permission_type'],
                'created_by' => $user?->id,
                'updated_by' => $user?->id,
            ]);

            if ($validated['permission_type'] === 'custom' && !empty($validated['user_ids'])) {
                $folder->users()->sync(array_values(array_unique($validated['user_ids'])));
            }

            return $folder->load('users:id,username,email')->loadCount('documents');
        });

        return $this->success($folder, 'Folder created successfully', 201);
    }

    /**
     * Update a folder's name or permissions.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $this->normalizeRequestInputs($request);

        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $folder = AccountsDocumentFolder::query()
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->visibleTo($user)
            ->find($id);

        if (!$folder) {
            return $this->error('Folder not found', 404);
        }

        if (!AccountsDocumentFolder::userIsWorkspaceAdmin($user) && (int) $folder->created_by !== (int) $user?->id) {
            return $this->error('Only workspace admins or the folder creator can update this folder', 403);
        }

        $userExistsRule = Rule::exists('users', 'id');
        if ($companyId) {
            $userExistsRule = $userExistsRule->where(fn ($q) => $q->where('company_id', $companyId));
        }

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('accounts_document_folders', 'name')
                    ->ignore($folder->id)
                    ->where(fn ($q) => $q->where('company_id', $companyId)->whereNull('deleted_at')),
            ],
            'permission_type' => ['sometimes', 'required', Rule::in(self::VALID_PERMISSION_TYPES)],
            'user_ids' => 'nullable|array',
            'user_ids.*' => ['integer', $userExistsRule],
        ]);

        DB::transaction(function () use ($folder, $validated, $user) {
            $permissionType = $validated['permission_type'] ?? $folder->permission_type;

            $folder->update([
                'name' => isset($validated['name']) ? trim($validated['name']) : $folder->name,
                'permission_type' => $permissionType,
                'updated_by' => $user?->id,
            ]);

            if ($permissionType === 'all_users') {
                $folder->users()->detach();
            } elseif (array_key_exists('user_ids', $validated)) {
                $folder->users()->sync(array_values(array_unique($validated['user_ids'] ?? [])));
            }
        });

        return $this->success(
            $folder->fresh(['users:id,username,email'])->loadCount('documents'),
            'Folder updated successfully'
        );
    }

    /**
     * Soft-delete a folder and move its documents back to the Files inbox.
     */
    public function destroy(int $id): JsonResponse
    {
        $user = auth('api')->user();
        $companyId = $user?->company_id;

        $folder = AccountsDocumentFolder::query()
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId), fn ($q) => $q->whereNull('company_id'))
            ->visibleTo($user)
            ->find($id);

        if (!$folder) {
            return $this->error('Folder not found', 404);
        }

        if (!AccountsDocumentFolder::userIsWorkspaceAdmin($user) && (int) $folder->created_by !== (int) $user?->id) {
            return $this->error('Only workspace admins or the folder creator can delete this folder', 403);
        }

        DB::transaction(function () use ($folder, $companyId, $user) {
            AccountsDocument::query()
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->where('folder_id', $folder->id)
                ->update([
                    'inbox_type' => 'files',
                    'folder_id' => null,
                    'updated_by' => $user?->id,
                ]);

            $folder->update(['updated_by' => $user?->id]);
            $folder->delete();
        });

        return $this->success(null, 'Folder deleted and contained documents moved to Files inbox');
    }

    private function normalizeRequestInputs(Request $request): void
    {
        $aliases = [
            'folderName' => 'name',
            'folder_name' => 'name',
            'permissionType' => 'permission_type',
            'folderPermissions' => 'permission_type',
            'folder_permissions' => 'permission_type',
            'userIds' => 'user_ids',
            'users' => 'user_ids',
        ];

        $merge = [];
        foreach ($aliases as $from => $to) {
            if ($request->has($from) && !$request->has($to)) {
                $merge[$to] = $request->input($from);
            }
        }

        if (!empty($merge)) {
            $request->merge($merge);
        }
    }
}
