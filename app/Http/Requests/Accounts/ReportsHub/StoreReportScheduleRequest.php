<?php

namespace App\Http\Requests\Accounts\ReportsHub;

use Illuminate\Foundation\Http\FormRequest;

class StoreReportScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth('api')->check();
    }

    public function rules(): array
    {
        return [
            'report_type'                   => 'required|in:system,custom',
            'report_id'                     => 'required|integer',
            'schedule_name'                 => 'nullable|string|max:150',
            'frequency'                     => 'required|in:hourly,daily,weekly,monthly,quarterly,yearly',
            'recurrence_config'             => 'nullable|array',
            'recurrence_config.interval'    => 'nullable|integer|min:1|max:52',
            'recurrence_config.day_of_week' => 'nullable|integer|min:0|max:6',
            'recurrence_config.day_of_month'=> 'nullable|integer|min:1|max:31',
            'recurrence_config.month_of_year'=> 'nullable|integer|min:1|max:12',
            'recurrence_config.send_time'   => 'nullable|date_format:H:i',
            'timezone'                      => 'nullable|timezone',
            'starts_at'                     => 'required|date',
            'ends_at'                       => 'nullable|date|after:starts_at',
            'recipient_user_ids'            => 'nullable|array',
            'recipient_user_ids.*'          => 'integer',
            'external_emails'               => 'nullable|array',
            'external_emails.*'             => 'email:rfc',
            'email_subject'                 => 'nullable|string|max:255',
            'email_body'                    => 'nullable|string|max:5000',
            'file_format'                   => 'required|in:pdf,xlsx,csv',
            'report_filters'                => 'nullable|array',
        ];
    }
}
