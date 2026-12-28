<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Claim-to-Cash 6-Lock schema additions (PostgreSQL-safe, zero duplicate ledgers).
 *
 * Cause:
 *  - Contract pricing model (Lump Sum / Unit Price / T&M / GMP-NTE / Milestone) and CO-level overrides
 *    were missing from project_contracts and contract_changes, causing cost vs. claimable revenue confusion.
 *  - Pre-approval CO costs had no canonical FK to contract_changes, hiding unapproved CO spend.
 *  - Cross-channel duplicate expenses (equipment invoice + card receipt, PO + email PDF) had only a warning
 *    text suffix, with no canonical transaction_group_key or supporting_evidence deduplication role.
 *  - Overdue PayApplications lacked explicit collection owner and next collection action tracking.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_contracts', function (Blueprint $table): void {
            if (! Schema::hasColumn('project_contracts', 'pricing_model')) {
                $table->string('pricing_model', 32)->default('lump_sum')->after('contract_type');
            }
            if (! Schema::hasColumn('project_contracts', 'nte_cap_amount')) {
                $table->decimal('nte_cap_amount', 14, 2)->nullable()->after('current_amount');
            }
            if (! Schema::hasColumn('project_contracts', 'markup_percent')) {
                $table->decimal('markup_percent', 6, 2)->nullable()->after('retainage_percent');
            }
            if (! Schema::hasColumn('project_contracts', 'collection_owner_user_id')) {
                $table->foreignId('collection_owner_user_id')->nullable()->after('manager_employee_id')
                    ->constrained('users')->nullOnDelete();
            }
        });

        Schema::table('contract_changes', function (Blueprint $table): void {
            if (! Schema::hasColumn('contract_changes', 'pricing_model')) {
                $table->string('pricing_model', 32)->nullable()->after('kind');
            }
            if (! Schema::hasColumn('contract_changes', 'nte_cap_amount')) {
                $table->decimal('nte_cap_amount', 14, 2)->nullable()->after('amount');
            }
            if (! Schema::hasColumn('contract_changes', 'markup_percent')) {
                $table->decimal('markup_percent', 6, 2)->nullable()->after('nte_cap_amount');
            }
        });

        Schema::table('mobile_expenses', function (Blueprint $table): void {
            if (! Schema::hasColumn('mobile_expenses', 'contract_change_id')) {
                $table->foreignId('contract_change_id')->nullable()->after('project_id')
                    ->constrained('contract_changes')->nullOnDelete();
            }
            if (! Schema::hasColumn('mobile_expenses', 'transaction_group_key')) {
                $table->string('transaction_group_key', 120)->nullable()->index()->after('source_ref');
            }
            if (! Schema::hasColumn('mobile_expenses', 'cost_dedup_role')) {
                $table->string('cost_dedup_role', 32)->default('canonical')->index()->after('transaction_group_key');
            }
            if (! Schema::hasColumn('mobile_expenses', 'canonical_expense_id')) {
                $table->foreignId('canonical_expense_id')->nullable()->after('cost_dedup_role')
                    ->constrained('mobile_expenses')->nullOnDelete();
            }
        });

        Schema::table('pay_applications', function (Blueprint $table): void {
            if (! Schema::hasColumn('pay_applications', 'collection_owner_user_id')) {
                $table->foreignId('collection_owner_user_id')->nullable()->after('paid_by_user_id')
                    ->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('pay_applications', 'next_collection_action_on')) {
                $table->date('next_collection_action_on')->nullable()->after('collection_owner_user_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('pay_applications', function (Blueprint $table): void {
            if (Schema::hasColumn('pay_applications', 'collection_owner_user_id')) {
                $table->dropConstrainedForeignId('collection_owner_user_id');
            }
            if (Schema::hasColumn('pay_applications', 'next_collection_action_on')) {
                $table->dropColumn('next_collection_action_on');
            }
        });

        Schema::table('mobile_expenses', function (Blueprint $table): void {
            if (Schema::hasColumn('mobile_expenses', 'canonical_expense_id')) {
                $table->dropConstrainedForeignId('canonical_expense_id');
            }
            if (Schema::hasColumn('mobile_expenses', 'contract_change_id')) {
                $table->dropConstrainedForeignId('contract_change_id');
            }
            $drop = array_values(array_filter(
                ['transaction_group_key', 'cost_dedup_role'],
                fn (string $col): bool => Schema::hasColumn('mobile_expenses', $col)
            ));
            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });

        Schema::table('contract_changes', function (Blueprint $table): void {
            $drop = array_values(array_filter(
                ['pricing_model', 'nte_cap_amount', 'markup_percent'],
                fn (string $col): bool => Schema::hasColumn('contract_changes', $col)
            ));
            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });

        Schema::table('project_contracts', function (Blueprint $table): void {
            if (Schema::hasColumn('project_contracts', 'collection_owner_user_id')) {
                $table->dropConstrainedForeignId('collection_owner_user_id');
            }
            $drop = array_values(array_filter(
                ['pricing_model', 'nte_cap_amount', 'markup_percent'],
                fn (string $col): bool => Schema::hasColumn('project_contracts', $col)
            ));
            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }
};
