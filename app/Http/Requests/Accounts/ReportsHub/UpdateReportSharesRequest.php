<?php

namespace App\Http\Requests\Accounts\ReportsHub;

use Illuminate\Foundation\Http\FormRequest;

class UpdateReportSharesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth('api')->check();
    }

    public function rules(): array
    {
        return [
            'share_scope'      => 'required|in:only_me,specific_users,specific_roles,everyone',
            'permission_level' => 'required_unless:share_scope,only_me|in:view_only,view_and_export,view_export_and_edit',
            'user_ids'         => 'required_if:share_scope,specific_users|array',
            'user_ids.*'       => 'integer',
            'role_ids'         => 'required_if:share_scope,specific_roles|array',
            'role_ids.*'       => 'integer',
        ];
    }
}
