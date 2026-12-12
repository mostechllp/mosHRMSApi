<?php

namespace App\Http\Requests\Accounts\ReportsHub;

use Illuminate\Foundation\Http\FormRequest;

class StoreCustomReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth('api')->check();
    }

    public function rules(): array
    {
        return [
            'creation_mode'         => 'required|in:from_existing,from_scratch',
            'parent_report_id'      => 'required_if:creation_mode,from_existing|nullable|integer|exists:accounts_report_definitions,id',
            'base_module'           => 'required_if:creation_mode,from_scratch|nullable|string|max:80',
            'name'                  => 'required|string|max:150',
            'category'              => 'required|string|max:100',
            'description'           => 'nullable|string|max:1000',
            'report_config'         => 'required|array',
            'share'                 => 'nullable|array',
            'share.share_scope'     => 'nullable|in:only_me,specific_users,specific_roles,everyone',
            'share.permission_level'=> 'nullable|in:view_only,view_and_export,view_export_and_edit',
            'share.user_ids'        => 'nullable|array',
            'share.user_ids.*'      => 'integer',
            'share.role_ids'        => 'nullable|array',
            'share.role_ids.*'      => 'integer',
        ];
    }
}
