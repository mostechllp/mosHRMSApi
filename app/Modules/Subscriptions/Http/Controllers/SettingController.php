<?php

namespace App\Modules\Subscriptions\Http\Controllers;

use App\Http\Controllers\Api\ApiController;
use App\Modules\Subscriptions\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SettingController extends ApiController
{
    public function show(): JsonResponse
    {
        return $this->success(Setting::current());
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'upi_id' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9._-]+@[A-Za-z0-9.-]+$/'],
            'payee_name' => 'nullable|string|max:255',
            'qr_code' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'grace_days' => 'sometimes|required|integer|min:0|max:365',
            'reminder_days' => 'sometimes|array|max:10',
            'reminder_days.*' => 'integer|distinct|min:0|max:365',
            'block_employee_login' => 'sometimes|required|boolean',
            'keep_admin_billing_access' => 'sometimes|required|boolean',
            'allow_read_only' => 'sometimes|required|boolean',
            'disable_payroll' => 'sometimes|required|boolean',
        ]);
        unset($data['qr_code']);

        if (isset($data['reminder_days'])) {
            $data['reminder_days'] = collect($data['reminder_days'])->map(fn ($d) => (int) $d)->sortDesc()->values()->all();
        }

        $settings = Setting::current();
        $oldQr = $settings->qr_code_path;
        if ($request->hasFile('qr_code')) {
            $data['qr_code_path'] = $request->file('qr_code')->store('subscriptions/settings', 'private');
        }
        $settings->fill($data)->save();

        if ($oldQr && $oldQr !== $settings->qr_code_path) {
            Storage::disk('private')->delete($oldQr);
        }

        return $this->success($settings, 'Settings saved successfully');
    }

    public function qrCode(): StreamedResponse
    {
        $path = Setting::current()->qr_code_path;
        abort_unless($path && Storage::disk('private')->exists($path), 404);

        return Storage::disk('private')->response($path);
    }
}
