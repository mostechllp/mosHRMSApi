<?php

namespace App\Http\Controllers\Api\Admin\Accounts\Concerns;

use App\Models\AccountsDocument;
use App\Models\AccountsDocumentAssociation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

trait HandlesDocumentAttachments
{
    protected function normalizeDocumentAttachmentInput(Request $request): void
    {
        if ($request->has('attachmentDocumentId') && !$request->has('attachment_document_id')) {
            $request->merge(['attachment_document_id' => $request->input('attachmentDocumentId')]);
        }
    }

    protected function resolveAccessibleDocument(int $documentId, $user): ?AccountsDocument
    {
        $query = AccountsDocument::query();
        if ($user && $user->company_id) {
            $query->where(function ($q) use ($user) {
                $q->where('company_id', $user->company_id)->orWhereNull('company_id');
            });
        }

        return $query->find($documentId);
    }

    protected function syncAttachmentDocument(
        Model $associable,
        ?int $documentId,
        ?int $userId,
        bool $replaceExisting = false
    ): void {
        $morphType = get_class($associable);

        if ($replaceExisting) {
            AccountsDocumentAssociation::where('associable_type', $morphType)
                ->where('associable_id', $associable->getKey())
                ->when($documentId !== null, fn ($q) => $q->where('document_id', '!=', $documentId))
                ->delete();
        }

        if ($documentId === null) {
            return;
        }

        AccountsDocumentAssociation::firstOrCreate(
            [
                'document_id' => $documentId,
                'associable_type' => $morphType,
                'associable_id' => $associable->getKey(),
            ],
            [
                'created_by' => $userId,
            ]
        );
    }

    protected function unlinkDocumentAttachment(Model $associable, $documentId): bool
    {
        $association = AccountsDocumentAssociation::where('associable_type', get_class($associable))
            ->where('associable_id', $associable->getKey())
            ->where('document_id', $documentId)
            ->first();

        if (!$association) {
            return false;
        }

        $association->delete();
        return true;
    }
}
