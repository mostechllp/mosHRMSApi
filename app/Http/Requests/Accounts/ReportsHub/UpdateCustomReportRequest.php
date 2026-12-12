<?php

namespace App\Http\Requests\Accounts\ReportsHub;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCustomReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth('api')->check();
    }

    public function rules(): array
    {
        return [
            'name'          => 'sometimes|required|string|max:150',
            'category'      => 'sometimes|required|string|max:100',
            'description'   => 'nullable|string|max:1000',
            'report_config' => 'sometimes|required|array',
            'is_archived'   => 'sometimes|boolean',
        ];
    }
}
