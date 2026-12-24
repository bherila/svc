<?php

namespace App\Support\Tenancy;

/**
 * Every tenant-owned column that names another tenant-owned row.
 *
 * The list is the single description of the invariant "a child row's parent
 * lives in the same workspace". Three things read it, and they disagree loudly
 * if it drifts:
 *
 * - `svc:schema:audit-tenant-fks` counts the rows that break each entry.
 * - `TenantForeignKeyInventoryTest` asserts each enforced entry is a real
 *   composite foreign key in the live schema, and that no tenant-owned column
 *   is missing from the list altogether.
 * - `docs/client-management/tenant-foreign-keys.md` explains the exemptions.
 *
 * Enforcement is a composite foreign key `(workspace_id, <column>)` on the child
 * referencing `(workspace_id, id)` on the parent, added by
 * `2026_08_31_000200_add_composite_tenant_foreign_keys`.
 */
final class TenantReferenceInventory
{
    /**
     * Why a nullable column carrying an existing `ON DELETE SET NULL` rule cannot
     * also carry a composite key.
     *
     * A composite key pairs the column with `workspace_id`, which is NOT NULL on
     * every child table here. InnoDB refuses `ON DELETE SET NULL` on a foreign key
     * containing a NOT NULL column (errno 1830), so the composite key can only be
     * RESTRICT or CASCADE - and either one contradicts the single-column rule that
     * already governs the same column, blocking or over-reaching a parent delete
     * the schema deliberately allows.
     */
    public const REASON_SET_NULL = 'nullable column whose single-column rule is ON DELETE SET NULL; a composite key over the NOT NULL workspace_id cannot express SET NULL (InnoDB errno 1830) and any other rule would contradict it';

    /**
     * Why a nullable attribution column carries no referential constraint at all.
     *
     * These name the agreement, schedule, or recurring item a charge came from.
     * The invoice is the financial record and outlives whatever explains it, so
     * the schema has always allowed the named row to disappear. Adding a composite
     * key would newly refuse that deletion, and the SET NULL that would preserve
     * today's behaviour is barred by errno 1830 exactly as above.
     */
    public const REASON_LINEAGE = 'nullable attribution column with no referential constraint by design: the invoice record outlives the row that explains it, and SET NULL is barred over the NOT NULL workspace_id (InnoDB errno 1830)';

    public const REASON_ELIGIBILITY_ORDER = 'nullable internal commit-order attribution: its parent publishes only at outer commit (an immediate FK would fail with InnoDB errno 1452); history deletion must not delete a business row, and composite SET NULL over NOT NULL workspace_id is barred by errno 1830; LateWork verifies event workspace/company or refuses the pointer';

    /**
     * Why a deferred-work snapshot's frozen project carries no constraint (#610).
     *
     * The row records which project's work an issued document disclosed. The
     * project may later be deleted, and the record must survive that: RESTRICT
     * would newly block the deletion, CASCADE would erase the lineage and so
     * widen who may read the invoice, and SET NULL - which would erase it too -
     * is barred over the NOT NULL workspace_id by InnoDB errno 1830. A row naming
     * a project that is gone matches no grant and keeps the invoice hidden.
     */
    public const REASON_DISCLOSED_LINEAGE = 'frozen deferred-snapshot attribution with no referential constraint by design: RESTRICT would block deleting the project, CASCADE would erase the lineage and widen access, and SET NULL is barred over the NOT NULL workspace_id (InnoDB errno 1830)';

    /**
     * Parent tables that need a unique index on `(workspace_id, id)`.
     *
     * `id` is already the primary key; the extra index exists only so InnoDB has
     * something that can serve the composite foreign keys below.
     *
     * @return list<string>
     */
    public static function parentTables(): array
    {
        $parents = [];

        foreach (self::all() as $reference) {
            if ($reference->enforced) {
                $parents[$reference->parentTable] = true;
            }
        }

        return array_keys($parents);
    }

    /** @return list<TenantReference> */
    public static function all(): array
    {
        return [
            TenantReference::enforcedBy('client_billing_eligibility_counters', 'client_company_id', 'client_companies', 'billing_eligibility_counter_company_fk'),
            TenantReference::enforcedBy('client_billing_eligibility_events', 'client_company_id', 'client_companies', 'billing_eligibility_event_company_fk'),
            TenantReference::exempt('client_time_entries', 'billing_eligibility_event_id', 'client_billing_eligibility_events', self::REASON_ELIGIBILITY_ORDER),
            TenantReference::exempt('client_invoices', 'billing_eligibility_event_id', 'client_billing_eligibility_events', self::REASON_ELIGIBILITY_ORDER),
            // Companies own everything below them.
            TenantReference::enforcedBy('historical_entries', 'historical_record_id', 'historical_records', 'history_entry_record_fk'),
            TenantReference::enforcedBy('historical_entries', 'parent_record_id', 'historical_records', 'history_entry_parent_fk'),
            TenantReference::enforcedBy('historical_entries', 'client_company_id', 'client_companies', 'history_entry_company_fk'),
            TenantReference::enforcedBy('historical_blobs', 'historical_entry_id', 'historical_entries', 'history_blob_entry_fk'),
            TenantReference::enforcedBy('client_contacts', 'client_company_id', 'client_companies', 'contacts_ws_company_fk'),
            TenantReference::enforcedBy('historical_records', 'historical_source_id', 'historical_sources', 'historical_records_ws_source_fk'),
            TenantReference::enforcedBy('client_company_memberships', 'client_company_id', 'client_companies', 'ccm_ws_company_fk'),
            TenantReference::enforcedBy('client_portal_invitations', 'client_company_id', 'client_companies', 'cpi_ws_company_fk'),
            TenantReference::enforcedBy('client_company_activity', 'client_company_id', 'client_companies', 'cca_ws_company_fk'),
            TenantReference::enforcedBy('client_agreement_revisions', 'client_company_id', 'client_companies', 'client_agreement_revisions_company_foreign'),
            TenantReference::enforcedBy('client_projects', 'client_company_id', 'client_companies', 'cp_ws_company_fk'),
            TenantReference::enforcedBy('client_proposals', 'client_company_id', 'client_companies', 'cpr_ws_company_fk'),
            TenantReference::enforcedBy('client_agreements', 'client_company_id', 'client_companies', 'cag_ws_company_fk'),
            TenantReference::enforcedBy('client_billing_schedules', 'client_company_id', 'client_companies', 'cbs_ws_company_fk'),
            TenantReference::enforcedBy('account_credit_events', 'client_company_id', 'client_companies', 'credit_ws_company_fk'),
            TenantReference::enforcedBy('account_credit_events', 'invoice_id', 'client_invoices', 'credit_ws_invoice_fk'),
            TenantReference::enforcedBy('accounting_invoice_entries', 'client_invoice_id', 'client_invoices', 'accounting_invoice_ws_invoice_fk'),
            TenantReference::enforcedBy('client_invoices', 'client_company_id', 'client_companies', 'ci_ws_company_fk'),
            TenantReference::enforcedBy('client_time_entries', 'client_company_id', 'client_companies', 'cte_ws_company_fk'),
            TenantReference::enforcedBy('client_expenses', 'client_company_id', 'client_companies', 'cex_ws_company_fk'),
            TenantReference::enforcedBy('client_expenses', 'client_invoice_line_id', 'client_invoice_lines', 'cex_ws_line_fk'),
            TenantReference::enforcedBy('client_stripe_customers', 'client_company_id', 'client_companies', 'csc_ws_company_fk'),
            TenantReference::enforcedBy('client_stripe_payment_methods', 'client_company_id', 'client_companies', 'cspm_ws_company_fk'),

            TenantReference::enforcedBy('client_expense_schedules', 'client_company_id', 'client_companies', 'ces_ws_company_fk'),
            TenantReference::enforcedBy('client_expense_schedules', 'client_project_id', 'client_projects', 'ces_ws_project_fk'),
            TenantReference::enforcedBy('client_expenses', 'client_expense_schedule_id', 'client_expense_schedules', 'cex_ws_schedule_fk'),

            // Service packages: a version, its components and the package's
            // published version all stay inside the package's workspace.
            TenantReference::enforcedBy('service_package_versions', 'service_package_id', 'service_packages', 'svpkv_ws_package_fk'),
            TenantReference::enforcedBy('service_package_components', 'service_package_version_id', 'service_package_versions', 'svpkc_ws_version_fk'),
            TenantReference::enforcedBy('service_packages', 'published_version_id', 'service_package_versions', 'svpkg_ws_published_version_fk'),
            TenantReference::enforcedBy('service_package_requests', 'service_package_id', 'service_packages', 'svpkr_ws_package_fk'),
            TenantReference::enforcedBy('service_package_requests', 'service_package_version_id', 'service_package_versions', 'svpkr_ws_version_fk'),
            TenantReference::enforcedBy('service_package_requests', 'client_company_id', 'client_companies', 'svpkr_ws_company_fk'),
            TenantReference::enforcedBy('service_package_enrollments', 'service_package_id', 'service_packages', 'svpke_ws_package_fk'),
            TenantReference::enforcedBy('service_package_enrollments', 'service_package_version_id', 'service_package_versions', 'svpke_ws_version_fk'),
            TenantReference::enforcedBy('service_package_enrollments', 'client_company_id', 'client_companies', 'svpke_ws_company_fk'),
            TenantReference::enforcedBy('service_package_enrollments', 'client_project_id', 'client_projects', 'svpke_ws_project_fk'),
            TenantReference::enforcedBy('service_package_enrollments', 'client_agreement_id', 'client_agreements', 'svpke_ws_agreement_fk'),
            TenantReference::enforcedBy('service_package_enrollments', 'service_package_request_id', 'service_package_requests', 'svpke_ws_request_fk'),
            TenantReference::enforcedBy('service_package_enrollments', 'accepted_version_id', 'service_package_versions', 'svpke_ws_accepted_version_fk'),
            TenantReference::enforcedBy('service_package_enrollments', 'signup_invoice_id', 'client_invoices', 'svpke_ws_signup_invoice_fk'),
            TenantReference::enforcedBy('service_package_enrollments', 'auto_invoice_id', 'client_invoices', 'svpke_ws_auto_invoice_fk'),
            TenantReference::enforcedBy('service_package_enrollments', 'current_version_id', 'service_package_versions', 'svpke_ws_current_version_fk'),

            // Moving subscribers to a new version (MIG-1 to MIG-5): a move, its
            // versions and every subscriber's enrollment, company and agreements
            // stay inside the package's workspace.
            TenantReference::enforcedBy('service_package_migrations', 'service_package_id', 'service_packages', 'svpkm_ws_package_fk'),
            TenantReference::enforcedBy('service_package_migrations', 'from_version_id', 'service_package_versions', 'svpkm_ws_from_version_fk'),
            TenantReference::enforcedBy('service_package_migrations', 'to_version_id', 'service_package_versions', 'svpkm_ws_to_version_fk'),
            TenantReference::enforcedBy('service_package_migration_targets', 'service_package_migration_id', 'service_package_migrations', 'svpkt_ws_migration_fk'),
            TenantReference::enforcedBy('service_package_migration_targets', 'service_package_enrollment_id', 'service_package_enrollments', 'svpkt_ws_enrollment_fk'),
            TenantReference::enforcedBy('service_package_migration_targets', 'client_company_id', 'client_companies', 'svpkt_ws_company_fk'),
            TenantReference::enforcedBy('service_package_migration_targets', 'client_agreement_id', 'client_agreements', 'svpkt_ws_agreement_fk'),
            TenantReference::enforcedBy('service_package_migration_targets', 'successor_agreement_id', 'client_agreements', 'svpkt_ws_successor_fk'),

            // Cancellation (CAN-3, CAN-4, EDGE-9): a request and a scheduled
            // end stay inside their agreement's workspace.
            TenantReference::enforcedBy('agreement_cancellation_requests', 'client_company_id', 'client_companies', 'agcr_ws_company_fk'),
            TenantReference::enforcedBy('agreement_cancellation_requests', 'client_agreement_id', 'client_agreements', 'agcr_ws_agreement_fk'),
            TenantReference::enforcedBy('agreement_scheduled_terminations', 'client_agreement_id', 'client_agreements', 'agst_ws_agreement_fk'),
            TenantReference::enforcedBy('agreement_scheduled_terminations', 'agreement_cancellation_request_id', 'agreement_cancellation_requests', 'agst_ws_request_fk'),

            // Projects.
            TenantReference::enforcedBy('client_task_graph_states', 'client_project_id', 'client_projects', 'task_graph_ws_project_fk'),
            TenantReference::enforcedBy('client_tasks', 'client_project_id', 'client_projects', 'ct_ws_project_fk'),
            TenantReference::enforcedBy('client_tasks', 'parent_task_id', 'client_tasks', 'tasks_project_parent_fk', ['client_project_id']),
            TenantReference::enforcedBy('client_tasks', 'client_task_list_id', 'client_task_lists', 'tasks_project_list_fk', ['client_project_id']),
            TenantReference::enforcedBy('client_task_lists', 'client_project_id', 'client_projects', 'task_lists_ws_project_fk'),
            TenantReference::enforcedBy('client_task_assignments', 'client_task_id', 'client_tasks', 'task_assignments_ws_task_fk'),
            TenantReference::enforcedBy('client_task_label_assignments', 'client_task_id', 'client_tasks', 'task_label_assignment_task_fk'),
            TenantReference::enforcedBy('client_task_label_assignments', 'client_task_label_id', 'client_task_labels', 'task_label_assignment_label_fk'),
            TenantReference::enforcedBy('client_task_dependencies', 'client_project_id', 'client_projects', 'task_dependency_project_fk'),
            TenantReference::enforcedBy('client_task_dependencies', 'client_task_id', 'client_tasks', 'task_dependency_source_fk', ['client_project_id']),
            TenantReference::enforcedBy('client_task_dependencies', 'prerequisite_task_id', 'client_tasks', 'task_dependency_prerequisite_fk', ['client_project_id']),
            TenantReference::enforcedBy('client_task_contact_responsibilities', 'client_company_id', 'client_companies', 'task_contact_responsibility_company_fk'),
            TenantReference::enforcedBy('client_task_contact_responsibilities', 'client_project_id', 'client_projects', 'task_contact_responsibility_project_fk', ['client_company_id']),
            TenantReference::enforcedBy('client_task_contact_responsibilities', 'client_task_id', 'client_tasks', 'task_contact_responsibility_task_fk', ['client_project_id']),
            TenantReference::enforcedBy('client_task_contact_responsibilities', 'client_contact_id', 'client_contacts', 'task_contact_responsibility_contact_fk', ['client_company_id']),
            TenantReference::enforcedBy('client_collaboration_topics', 'client_company_id', 'client_companies', 'cct_ws_company_fk'),
            TenantReference::enforcedBy('client_collaboration_topics', 'client_project_id', 'client_projects', 'cct_ws_project_fk'),
            TenantReference::enforcedBy('client_comments', 'client_company_id', 'client_companies', 'cc_ws_company_fk'),
            TenantReference::enforcedBy('client_comments', 'client_project_id', 'client_projects', 'cc_ws_project_fk'),
            TenantReference::enforcedBy('client_comments', 'client_task_id', 'client_tasks', 'cc_ws_task_fk'),
            TenantReference::enforcedBy('client_comments', 'client_collaboration_topic_id', 'client_collaboration_topics', 'cc_ws_topic_fk'),
            TenantReference::enforcedBy('client_time_entries', 'client_project_id', 'client_projects', 'cte_ws_project_fk'),

            // Client requests (docs/client-requests.md): a request, its
            // conversation and its history stay inside the company's workspace.
            TenantReference::enforcedBy('client_requests', 'client_company_id', 'client_companies', 'creq_ws_company_fk'),
            TenantReference::enforcedBy('client_requests', 'client_project_id', 'client_projects', 'creq_ws_project_fk'),
            TenantReference::enforcedBy('client_requests', 'client_proposal_id', 'client_proposals', 'creq_ws_proposal_fk'),
            TenantReference::enforcedBy('client_request_comments', 'client_request_id', 'client_requests', 'creqc_ws_request_fk'),
            TenantReference::enforcedBy('client_request_events', 'client_request_id', 'client_requests', 'creqe_ws_request_fk'),
            TenantReference::enforcedBy('client_request_upload_batches', 'client_request_id', 'client_requests', 'crub_ws_request_fk'),
            TenantReference::enforcedBy('client_request_files', 'client_request_id', 'client_requests', 'crf_ws_request_fk'),
            TenantReference::enforcedBy('client_request_files', 'client_request_comment_id', 'client_request_comments', 'crf_ws_comment_fk'),
            TenantReference::enforcedBy('client_request_files', 'upload_batch_id', 'client_request_upload_batches', 'crf_ws_batch_fk'),
            TenantReference::enforcedBy('client_request_participants', 'client_request_id', 'client_requests', 'creqp_ws_request_fk'),
            TenantReference::enforcedBy('client_project_memberships', 'client_project_id', 'client_projects', 'cpm_ws_project_fk'),
            TenantReference::enforcedBy('client_portal_project_access', 'client_project_id', 'client_projects', 'cppa_ws_project_fk'),

            // Portal memberships.
            TenantReference::enforcedBy('client_portal_project_access', 'client_company_membership_id', 'client_company_memberships', 'cppa_ws_membership_fk'),

            // Proposals and agreements.
            TenantReference::enforcedBy('client_proposal_items', 'client_proposal_id', 'client_proposals', 'cpi_ws_proposal_fk'),
            TenantReference::enforcedBy('client_agreement_recurring_items', 'client_agreement_id', 'client_agreements', 'cari_ws_agreement_fk'),
            TenantReference::enforcedBy('client_billing_schedules', 'client_agreement_id', 'client_agreements', 'cbs_ws_agreement_fk'),

            // Invoices and money.
            TenantReference::enforcedBy('client_invoice_corrections', 'client_invoice_id', 'client_invoices', 'invoice_correction_tenant_fk'),
            TenantReference::enforcedBy('client_invoice_lines', 'client_invoice_id', 'client_invoices', 'cil_ws_invoice_fk'),
            TenantReference::enforcedBy('client_invoice_payments', 'client_invoice_id', 'client_invoices', 'cip_ws_invoice_fk'),
            TenantReference::enforcedBy('client_invoice_email_deliveries', 'client_invoice_id', 'client_invoices', 'cied_ws_invoice_fk'),
            TenantReference::enforcedBy('client_invoice_administrator_notifications', 'client_invoice_id', 'client_invoices', 'cian_ws_invoice_fk'),
            TenantReference::enforcedBy('payment_reconciliations', 'client_invoice_payment_id', 'client_invoice_payments', 'pr_ws_payment_fk'),
            TenantReference::enforcedBy('processor_movements', 'client_invoice_payment_id', 'client_invoice_payments', 'pm_ws_payment_fk'),
            TenantReference::enforcedBy('client_invoice_payment_refunds', 'client_invoice_payment_id', 'client_invoice_payments', 'cipr_ws_payment_fk'),
            TenantReference::enforcedBy('client_invoice_payment_refunds', 'reverses_refund_id', 'client_invoice_payment_refunds', 'cipr_ws_reverses_fk'),
            TenantReference::enforcedBy('client_invoice_line_time_entries', 'client_invoice_line_id', 'client_invoice_lines', 'cilte_ws_line_fk'),
            TenantReference::enforcedBy('client_invoice_line_time_entries', 'client_time_entry_id', 'client_time_entries', 'cilte_ws_time_entry_fk'),

            // Square (#438): SVC's links to records held in Square.
            TenantReference::enforcedBy('company_square_customers', 'client_company_id', 'client_companies', 'csqc_ws_company_fk'),
            TenantReference::enforcedBy('invoice_square_links', 'client_invoice_id', 'client_invoices', 'isql_ws_invoice_fk'),
            TenantReference::enforcedBy('square_invoice_coverages', 'client_invoice_id', 'client_invoices', 'sqic_ws_invoice_fk'),
            TenantReference::enforcedBy('invoice_reminder_logs', 'client_invoice_id', 'client_invoices', 'irl_ws_invoice_fk'),
            TenantReference::enforcedBy('client_invoice_deferred_projects', 'client_invoice_id', 'client_invoices', 'cidp_ws_invoice_fk'),

            // Autopay (#636).
            TenantReference::enforcedBy('invoice_autopay_attempts', 'client_invoice_id', 'client_invoices', 'iaa_ws_invoice_fk'),
            TenantReference::enforcedBy('invoice_autopay_attempts', 'client_company_id', 'client_companies', 'iaa_ws_company_fk'),
            TenantReference::enforcedBy('client_autopay_consents', 'client_company_id', 'client_companies', 'aco_ws_company_fk'),

            // Stripe.
            TenantReference::enforcedBy('client_stripe_payment_methods', 'client_stripe_customer_id', 'client_stripe_customers', 'cspm_ws_customer_fk'),

            // Exemptions. Each one is still counted by the audit command.
            TenantReference::exempt('client_proposals', 'client_project_id', 'client_projects', self::REASON_SET_NULL),
            TenantReference::exempt('client_agreements', 'client_project_id', 'client_projects', self::REASON_SET_NULL),
            TenantReference::exempt('client_agreements', 'source_proposal_id', 'client_proposals', self::REASON_SET_NULL),
            TenantReference::exempt('client_invoice_lines', 'client_project_id', 'client_projects', self::REASON_SET_NULL),
            TenantReference::exempt('client_expenses', 'client_project_id', 'client_projects', self::REASON_SET_NULL),
            TenantReference::exempt('client_tasks', 'client_invoice_line_id', 'client_invoice_lines', self::REASON_SET_NULL),
            TenantReference::exempt('client_time_entries', 'client_task_id', 'client_tasks', self::REASON_SET_NULL),
            TenantReference::exempt('client_time_entries', 'split_from_time_entry_id', 'client_time_entries', self::REASON_SET_NULL),
            TenantReference::exempt('external_import_attachment_copies', 'client_attachment_id', 'client_attachments', self::REASON_SET_NULL),
            // Declared as lineage rather than plain exemptions: the row these
            // name may legitimately be deleted, so the audit asks whether an
            // existing parent is in the wrong workspace instead of treating a
            // permitted deletion as a violation it can never clear.
            TenantReference::lineage('client_invoices', 'client_agreement_id', 'client_agreements', self::REASON_LINEAGE),
            TenantReference::lineage('client_invoices', 'client_billing_schedule_id', 'client_billing_schedules', self::REASON_LINEAGE),
            TenantReference::lineage('client_invoice_lines', 'client_agreement_id', 'client_agreements', self::REASON_LINEAGE),
            TenantReference::lineage('client_invoice_lines', 'client_agreement_recurring_item_id', 'client_agreement_recurring_items', self::REASON_LINEAGE),
            // The project a deferred-work snapshot disclosed (#610). Frozen
            // attribution like a line's: a vanished project matches no grant,
            // so the invoice stays hidden from project-scoped viewers.
            TenantReference::lineage('client_invoice_deferred_projects', 'client_project_id', 'client_projects', self::REASON_DISCLOSED_LINEAGE),

            // stripe_payment_method_states is a webhook-ordering cache whose own
            // workspace_id is nullable: a payment-method event can arrive before
            // anything in this system knows which tenant it belongs to. Every
            // tenant column on it is nullable and SET NULL, so both bars above
            // apply at once.
            TenantReference::exempt('stripe_payment_method_states', 'client_company_id', 'client_companies', self::REASON_SET_NULL),
            TenantReference::exempt('stripe_payment_method_states', 'client_stripe_customer_id', 'client_stripe_customers', self::REASON_SET_NULL),
        ];
    }
}
