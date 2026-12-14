<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Add company_id & branch_id to production_machines (Plants) and detach legacy section_id
        if (Schema::hasTable('production_machines')) {
            if (Schema::hasIndex('production_machines', 'pm_tenant_section_idx')) {
                Schema::table('production_machines', function (Blueprint $table): void {
                    $table->dropIndex('pm_tenant_section_idx');
                });
            }

            if (Schema::hasColumn('production_machines', 'section_id')) {
                $this->dropForeignAndColumnSafely('production_machines', 'section_id');
            }

            Schema::table('production_machines', function (Blueprint $table): void {
                if (! Schema::hasColumn('production_machines', 'company_id')) {
                    $table->foreignId('company_id')->nullable()->after('tenant_id')->constrained('companies')->nullOnDelete();
                }
                if (! Schema::hasColumn('production_machines', 'branch_id')) {
                    $table->foreignId('branch_id')->nullable()->after('company_id')->constrained('branches')->nullOnDelete();
                }
            });

            if (Schema::hasColumn('production_machines', 'default_warehouse_id')) {
                $plants = DB::table('production_machines')->whereNotNull('default_warehouse_id')->get(['id', 'default_warehouse_id']);
                foreach ($plants as $plant) {
                    $wh = DB::table('warehouses')->where('id', $plant->default_warehouse_id)->first(['company_id', 'branch_id']);
                    if ($wh) {
                        DB::table('production_machines')
                            ->where('id', $plant->id)
                            ->update([
                                'company_id' => $wh->company_id,
                                'branch_id' => $wh->branch_id,
                            ]);
                    }
                }
            }
        }

        // 2. Detach foreign keys on retained tables pointing at tables being dropped
        foreach ([
            ['employees', 'attendance_penalty_id'],
            ['employees', 'leave_plan_id'],
            ['employees', 'salary_structure_id'],
            ['sales_orders', 'quotation_id'],
            ['sales_orders', 'crm_deal_id'],
            ['invoices', 'project_id'],
            ['journals', 'project_id'],
            ['journal_entries', 'project_id'],
            ['purchase_orders', 'production_order_id'],
            ['purchase_orders', 'purchase_requisition_id'],
            ['purchase_order_items', 'production_batch_id'],
            ['purchase_order_items', 'production_order_id'],
            ['purchase_order_items', 'production_order_operation_id'],
            ['goods_receipt_notes', 'production_order_id'],
            ['goods_receipt_note_items', 'production_batch_id'],
            ['goods_receipt_note_items', 'production_order_id'],
            ['goods_receipt_note_items', 'production_order_operation_id'],
            ['inventory_remnants', 'source_production_order_id'],
            ['inventory_remnants', 'source_production_order_operation_id'],
            ['inventory_remnant_consumptions', 'production_order_id'],
            ['inventory_remnant_consumptions', 'production_order_operation_id'],
        ] as [$table, $column]) {
            $this->dropForeignKeySafely($table, $column);
        }

        // 3. Drop obsolete module tables cleanly
        Schema::disableForeignKeyConstraints();
        try {
            foreach ($this->obsoleteTables() as $table) {
                Schema::dropIfExists($table);
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('production_machines')) {
            $this->dropForeignAndColumnSafely('production_machines', 'branch_id');
            $this->dropForeignAndColumnSafely('production_machines', 'company_id');
        }
    }

    private function dropForeignKeySafely(string $table, string $column): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        try {
            $driver = DB::getDriverName();
            if ($driver !== 'sqlite') {
                $fkNames = [];
                foreach (Schema::getForeignKeys($table) as $fk) {
                    if (in_array($column, $fk['columns'] ?? [], true) && ! empty($fk['name'])) {
                        $fkNames[] = $fk['name'];
                    }
                }

                if ($fkNames !== []) {
                    Schema::table($table, function (Blueprint $blueprint) use ($fkNames): void {
                        foreach ($fkNames as $fkName) {
                            $blueprint->dropForeign($fkName);
                        }
                    });

                    return;
                }
            }

            Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                $blueprint->dropForeign([$column]);
            });
        } catch (\Throwable) {
            // Constraint already absent; safe to continue
        }
    }

    private function dropForeignAndColumnSafely(string $table, string $column): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        try {
            Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                $blueprint->dropConstrainedForeignId($column);
            });
        } catch (\Throwable) {
            $this->dropForeignKeySafely($table, $column);
            if (Schema::hasColumn($table, $column)) {
                try {
                    Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                        $blueprint->dropColumn($column);
                    });
                } catch (\Throwable) {
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private function obsoleteTables(): array
    {
        return [
            // Projects
            'project_time_logs',
            'project_task_dependencies',
            'project_sub_tasks',
            'project_tasks',
            'project_task_lists',
            'project_milestones',
            'project_issues',
            'project_change_requests',
            'project_documents',
            'project_members',
            'project_reviews',
            'project_activity_logs',
            'projects',

            // CRM pipeline & quotations
            'meta_lead_logs',
            'meta_configurations',
            'lead_followups',
            'lead_histories',
            'lead_documents',
            'leads',
            'lead_statuses',
            'quotation_items',
            'quotations',
            'crm_deals',
            'deal_statuses',
            'crm_contacts',
            'crm_accounts',

            // Visitor management
            'visitor_belongings',
            'visitor_passes',
            'visitors',

            // HRMS operational modules (attendance, payroll, leaves, performance, recruitment, helpdesk, SOP, broadcasts)
            'attendance_location_logs',
            'attendance_corrections',
            'attendance_breaks',
            'attendance_penalties',
            'attendance_rules',
            'attendances',
            'biometric_punch_logs',
            'biometric_devices',
            'leave_encashments',
            'leave_requests',
            'leave_balances',
            'leave_plans',
            'leave_types',
            'payroll_statutory_lines',
            'payroll_retroactive_adjustments',
            'payroll_payslips',
            'payroll_holds',
            'payroll_runs',
            'employee_adhoc_components',
            'salary_revisions',
            'salary_structure_items',
            'salary_structures',
            'salary_components',
            'overtime_requests',
            'shift_change_requests',
            'shift_rosters',
            'wfh_requests',
            'travel_requests',
            'expense_reports',
            'expense_claims',
            'expense_approval_workflows',
            'expense_policy_rules',
            'expense_policies',
            'expense_categories',
            'cash_advances',
            'employee_exit_clearances',
            'employee_exit_documents',
            'employee_fnf_settlements',
            'employee_exits',
            'exit_clearance_templates',
            'employee_penalties',
            'employee_probation_evaluations',
            'employee_profile_update_requests',
            'employee_employment_histories',
            'feedback_360_responses',
            'feedback_360_questions',
            'feedback_360_participants',
            'feedback_360_nominations',
            'feedback_360_competencies',
            'feedback_360_cycles',
            'appraisal_reviews',
            'appraisal_cycles',
            'pip_checkins',
            'pip_objectives',
            'performance_improvement_plans',
            'pip_categories',
            'pip_policy_templates',
            'goal_progress_logs',
            'goal_check_ins',
            'goal_key_results',
            'goal_employees',
            'employee_goal_items',
            'employee_goal_plans',
            'goals',
            'goal_cycles',
            'goal_categories',
            'kpi_template_items',
            'kpi_templates',
            'kpi_masters',
            'kra_categories',
            'interview_scorecards',
            'candidate_interviews',
            'candidate_applications',
            'job_offers',
            'job_requisitions',
            'candidates',
            'helpdesk_satisfaction_ratings',
            'helpdesk_ticket_attachments',
            'helpdesk_ticket_replies',
            'helpdesk_tickets',
            'helpdesk_kb_articles',
            'helpdesk_categories',
            'sop_version_histories',
            'sop_assignments',
            'sop_sections',
            'sop_documents',
            'sop_categories',
            'broadcast_comments',
            'broadcast_receipts',
            'broadcasts',
            'holiday_calendars',
            'hrms_notifications',

            // Legacy Production (BOM, Routing, ECO, WorkCenters, Sections, MES, WIP, Quality, Maintenance, Subcontracting)
            'production_quality_inspection_results',
            'production_quality_inspection_plans',
            'production_quality_inspections',
            'production_quality_plan_parameters',
            'production_quality_plan_approvals',
            'production_quality_plans',
            'production_ncr_decisions',
            'production_ncrs',
            'production_capas',
            'production_deviations',
            'production_rework_operations',
            'production_rework_orders',
            'production_scrap_disposals',
            'production_order_operation_quality_plans',
            'production_routing_operation_quality_plans',
            'production_maintenance_work_order_spares',
            'production_maintenance_work_order_logs',
            'production_maintenance_work_order_assignments',
            'production_maintenance_work_orders',
            'production_pm_schedules',
            'production_schedule_change_logs',
            'production_schedule_optimization_runs',
            'production_schedule_scenario_operations',
            'production_schedule_scenarios',
            'production_schedule_operations',
            'production_schedules',
            'production_plan_operations',
            'production_plan_requirements',
            'production_plans',
            'production_order_remnant_allocations',
            'production_order_composition_items',
            'production_order_compositions',
            'production_order_issue_batches',
            'production_order_issues',
            'production_order_operation_dependencies',
            'production_order_operations',
            'production_order_progress_logs',
            'production_order_receipts',
            'production_order_reservations',
            'production_order_reworks',
            'production_order_scraps',
            'production_orders',
            'production_order_requests',
            'production_requisition_slip_items',
            'production_requisition_slips',
            'production_wip_transactions',
            'production_wips',
            'production_batch_genealogies',
            'production_batches',
            'production_lot_traces',
            'production_serial_numbers',
            'production_scan_logs',
            'production_subcontract_receipts',
            'production_operator_assignment_logs',
            'production_operator_assignments',
            'production_operator_skills',
            'production_external_worker_allocations',
            'production_external_worker_pay_grades',
            'production_internal_worker_allocations',
            'production_eco_approvals',
            'production_eco_items',
            'production_ecos',
            'production_bom_approvals',
            'production_bom_items_new',
            'production_bom_items',
            'production_boms',
            'production_routing_approvals',
            'production_routing_operation_alternate_machines',
            'production_routing_operation_materials',
            'production_routing_operations',
            'routings',
            'production_work_center_activity_logs',
            'production_work_center_section_calculations',
            'production_work_center_calculations',
            'production_work_center_employees',
            'production_work_center_section_shifts',
            'production_work_center_shifts',
            'production_section_manual_production_employees',
            'production_section_manual_productions',
            'production_section_shifts',
            'production_work_center_sections',
            'production_work_centers',
            'production_calendar_holidays',
            'production_calendars',
            'production_machine_downtime_logs',
            'production_machine_downtimes',
            'production_machine_state_histories',
            'production_kpi_targets',
            'production_alert_configurations',
            'production_cost_adjustments',
            'production_event_timelines',
            'production_dashboard_preferences',

            // Legacy Inventory & Purchase RFQs & Requisitions
            'stock_reservations',
            'product_families',
            'purchase_rfq_vendor_rates',
            'purchase_rfq_item_vendors',
            'purchase_rfq_vendors',
            'purchase_rfq_items',
            'purchase_rfqs',
            'purchase_requisition_items',
            'purchase_requisitions',
        ];
    }
};
