<?php

namespace App\Models\Concerns;

use App\Models\AccountsDocument;
use App\Models\AccountsDocumentAssociation;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

trait HasAccountsDocumentAttachments
{
    public function documentAssociations(): MorphMany
    {
        return $this->morphMany(AccountsDocumentAssociation::class, 'associable');
    }

    public function documents(): MorphToMany
    {
        return $this->morphToMany(
            AccountsDocument::class,
            'associable',
            'accounts_document_associations',
            'associable_id',
            'document_id'
        )->withTimestamps();
    }

    public function toArray(): array
    {
        $data = parent::toArray();

        if ($this->relationLoaded('attachments') || $this->relationLoaded('documents')) {
            $uploadedAttachments = $this->relationLoaded('attachments')
                ? $this->attachments->map(fn ($attachment) => [
                    'id' => $attachment->id,
                    'document_id' => null,
                    'type' => 'upload',
                    'file_name' => $attachment->original_name ?? $attachment->file_name,
                    'file_path' => $attachment->file_path,
                    'mime_type' => $attachment->mime_type,
                    'file_size' => $attachment->file_size,
                    'url' => $attachment->url,
                    'uploaded_by' => $attachment->uploaded_by ?? null,
                    'created_at' => $attachment->created_at?->toISOString(),
                ])->values()->all()
                : [];

            $linkedDocuments = $this->relationLoaded('documents')
                ? $this->documents->map(fn (AccountsDocument $doc) => [
                    'id' => $doc->id,
                    'document_id' => $doc->id,
                    'type' => 'document',
                    'file_name' => $doc->file_name,
                    'file_path' => $doc->file_path,
                    'file_extension' => $doc->file_extension,
                    'file_category' => $doc->file_category,
                    'mime_type' => $doc->mime_type,
                    'file_size' => $doc->file_size,
                    'url' => $doc->url,
                    'source' => $doc->source,
                    'inbox_type' => $doc->inbox_type,
                    'folder_id' => $doc->folder_id,
                    'uploaded_by' => $doc->uploaded_by,
                    'created_at' => $doc->created_at?->toISOString(),
                ])->values()->all()
                : [];

            $data['attachments'] = array_merge($uploadedAttachments, $linkedDocuments);
        }

        return $data;
    }
}
