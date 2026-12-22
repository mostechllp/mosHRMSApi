<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Models\EmployeeSalaryComponent;
use App\Models\Employee;
use App\Models\RegionalSetting;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class EmployeeSalaryComponentApiController extends ApiController
{
    public function getSalaryComponents($id): JsonResponse
    {
        $employee = Employee::find($id);

        if (!$employee) {
            return $this->error('Employee not found', 404);
        }

        $salaryComponents = EmployeeSalaryComponent::where('employee_id', $id)->get();

        return $this->success([
            'currency' => $employee->currency ?: RegionalSetting::getDefaultCurrency($employee->user?->company_id),
            'payment_cycle' => $employee->payment_cycle,
            'salary_components' => $salaryComponents,
        ], 'Salary components fetched successfully');
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => 'required|integer|exists:employees,id',
            'component_name' => 'required|string|max:255',
            'value' => 'required|numeric|min:0',
        ]);

        $component = EmployeeSalaryComponent::create($validated);

        return $this->success(
            $component,
            'Salary component created successfully'
        );
    }

    public function update(Request $request, $id): JsonResponse
    {
        $component = EmployeeSalaryComponent::findOrFail($id);

        $validated = $request->validate([
            'component_name' => 'required|string|max:255',
            'value' => 'required|numeric|min:0',
        ]);

        $component->update($validated);

        return $this->success($component, 'Salary component updated successfully');
    }

    public function destroy($id): JsonResponse
    {
        $component = EmployeeSalaryComponent::findOrFail($id);
        $component->delete();

        return $this->success(null, 'Salary component deleted successfully');
    }
}
