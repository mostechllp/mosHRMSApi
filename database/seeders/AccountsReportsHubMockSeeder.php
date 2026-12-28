<?php

namespace Database\Seeders;

use App\Models\AccountsCustomReport;
use App\Models\AccountsCustomReportShare;
use App\Models\AccountsReportDefinition;
use App\Models\AccountsReportFavorite;
use App\Models\AccountsReportSchedule;
use App\Models\AccountsReportVisit;
use App\Models\User;
use Illuminate\Database\Seeder;

class AccountsReportsHubMockSeeder extends Seeder
{
    /**
     * Seed sample custom reports, shares, favorites, visits, and schedules
     * for the Accounts Reports Hub (/api/{admin|employee}/accounts/reports/hub/*).
     */
    public function run(): void
    {
        if (AccountsReportDefinition::count() === 0) {
            $this->call(AccountsReportDefinitionSeeder::class);
        }

        $users = User::query()->orderBy('id')->take(5)->get();
        if ($users->isEmpty()) {
            return;
        }

        $primaryUser = $users->first();
        $secondaryUser = $users->count() > 1 ? $users->get(1) : $primaryUser;

        $profitAndLoss = AccountsReportDefinition::where('slug', 'profit-and-loss')->first();
        $balanceSheet = AccountsReportDefinition::where('slug', 'balance-sheet')->first();
        $cashFlow = AccountsReportDefinition::where('slug', 'cash-flow-statement')->first();

        $primaryScopeId = $primaryUser->company_id ?? 0;

        // 1. Sample Custom Reports (from existing & from scratch)
        $customReportSpecs = [
            [
                'name'             => 'Monthly Executive P&L',
                'creation_mode'    => 'from_existing',
                'parent_report_id' => $profitAndLoss?->id,
                'base_module'      => null,
                'category'         => 'Business Overview',
                'description'      => 'Customized monthly Profit & Loss summary for management review.',
                'share_scope'      => 'everyone',
                'report_config'    => [
                    'filters' => ['date_range' => 'this_month', 'basis' => 'accrual'],
                    'columns' => ['account', 'total', 'previous_period', 'variance'],
                ],
                'owner'            => $primaryUser,
            ],
            [
                'name'             => 'Quarterly Cash Flow Snapshot',
                'creation_mode'    => 'from_existing',
                'parent_report_id' => $cashFlow?->id,
                'base_module'      => null,
                'category'         => 'Business Overview',
                'description'      => 'Quarterly operating, investing, and financing cash flow breakdown.',
                'share_scope'      => 'only_me',
                'report_config'    => [
                    'filters' => ['date_range' => 'this_quarter'],
                    'columns' => ['category', 'amount'],
                ],
                'owner'            => $primaryUser,
            ],
            [
                'name'             => 'Overdue Customer Invoices Watchlist',
                'creation_mode'    => 'from_scratch',
                'parent_report_id' => null,
                'base_module'      => 'invoices',
                'category'         => 'Receivables',
                'description'      => 'Open invoices past due date grouped by customer.',
                'share_scope'      => 'everyone',
                'report_config'    => [
                    'filters' => ['status' => 'overdue'],
                    'columns' => ['invoice_number', 'customer_name', 'due_date', 'balance_due'],
                ],
                'owner'            => $secondaryUser,
            ],
        ];

        $seededCustomReports = [];
        foreach ($customReportSpecs as $spec) {
            $owner = $spec['owner'];
            $scopeId = $owner->company_id ?? 0;

            $report = AccountsCustomReport::updateOrCreate(
                [
                    'company_scope_id' => $scopeId,
                    'created_by'       => $owner->id,
                    'name'             => $spec['name'],
                ],
                [
                    'company_id'       => $owner->company_id,
                    'creation_mode'    => $spec['creation_mode'],
                    'parent_report_id' => $spec['parent_report_id'],
                    'base_module'      => $spec['base_module'],
                    'category'         => $spec['category'],
                    'description'      => $spec['description'],
                    'report_config'    => $spec['report_config'],
                    'share_scope'      => $spec['share_scope'],
                    'is_archived'      => false,
                ]
            );

            if ($spec['share_scope'] === 'everyone') {
                AccountsCustomReportShare::updateOrCreate(
                    [
                        'custom_report_id' => $report->id,
                        'target_type'      => 'everyone',
                        'target_id'        => 0,
                    ],
                    [
                        'company_id'       => $owner->company_id,
                        'company_scope_id' => $scopeId,
                        'shared_by'        => $owner->id,
                        'permission_level' => 'view_and_export',
                    ]
                );
            }

            $seededCustomReports[] = $report;
        }

        // 2. Sample Favorites & Recent Visits for up to 5 users
        $systemDefs = collect([$profitAndLoss, $balanceSheet, $cashFlow])->filter()->values();

        foreach ($users as $user) {
            $scopeId = $user->company_id ?? 0;

            foreach ($systemDefs->take(2) as $index => $def) {
                $targetKey = "system:{$def->id}";

                AccountsReportFavorite::firstOrCreate(
                    [
                        'user_id'          => $user->id,
                        'company_scope_id' => $scopeId,
                        'target_key'       => $targetKey,
                    ],
                    [
                        'company_id'           => $user->company_id,
                        'report_type'          => 'system',
                        'report_definition_id' => $def->id,
                        'custom_report_id'     => null,
                    ]
                );

                AccountsReportVisit::updateOrCreate(
                    [
                        'user_id'          => $user->id,
                        'company_scope_id' => $scopeId,
                        'target_key'       => $targetKey,
                    ],
                    [
                        'company_id'           => $user->company_id,
                        'report_type'          => 'system',
                        'report_definition_id' => $def->id,
                        'custom_report_id'     => null,
                        'last_visited_at'      => now()->subHours($index + 1),
                        'visit_count'          => 3 - $index,
                    ]
                );
            }
        }

        // 3. Sample Scheduled Reports
        if ($profitAndLoss) {
            AccountsReportSchedule::updateOrCreate(
                [
                    'company_scope_id'     => $primaryScopeId,
                    'scheduled_by'         => $primaryUser->id,
                    'report_type'          => 'system',
                    'report_definition_id' => $profitAndLoss->id,
                    'schedule_name'        => 'Weekly P&L Digest',
                ],
                [
                    'company_id'         => $primaryUser->company_id,
                    'custom_report_id'   => null,
                    'frequency'          => 'weekly',
                    'recurrence_config'  => ['day_of_week' => 'monday', 'time' => '09:00'],
                    'timezone'           => 'Asia/Kolkata',
                    'starts_at'          => now()->startOfWeek(),
                    'ends_at'            => null,
                    'next_run_at'        => now()->next('Monday')->setTime(9, 0),
                    'last_run_at'        => now()->subWeek(),
                    'recipient_user_ids' => [$primaryUser->id],
                    'external_emails'    => [],
                    'email_subject'      => 'Weekly Profit & Loss Report',
                    'email_body'         => 'Please find attached the weekly Profit & Loss report.',
                    'file_format'        => 'pdf',
                    'report_filters'     => ['date_range' => 'this_month'],
                    'status'             => 'active',
                ]
            );
        }

        if (!empty($seededCustomReports)) {
            $firstCustom = $seededCustomReports[0];
            AccountsReportSchedule::updateOrCreate(
                [
                    'company_scope_id' => $primaryScopeId,
                    'scheduled_by'     => $primaryUser->id,
                    'report_type'      => 'custom',
                    'custom_report_id' => $firstCustom->id,
                    'schedule_name'    => 'Monthly Executive P&L Export',
                ],
                [
                    'company_id'           => $primaryUser->company_id,
                    'report_definition_id' => null,
                    'frequency'            => 'monthly',
                    'recurrence_config'    => ['day_of_month' => 1, 'time' => '08:30'],
                    'timezone'             => 'Asia/Kolkata',
                    'starts_at'            => now()->startOfMonth(),
                    'ends_at'              => null,
                    'next_run_at'          => now()->addMonth()->startOfMonth()->setTime(8, 30),
                    'last_run_at'          => null,
                    'recipient_user_ids'   => [$primaryUser->id],
                    'external_emails'      => [],
                    'email_subject'        => 'Monthly Executive P&L',
                    'email_body'           => 'Automated monthly executive P&L export.',
                    'file_format'          => 'xlsx',
                    'report_filters'       => ['date_range' => 'last_month'],
                    'status'               => 'active',
                ]
            );
        }
    }
}
