<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_invoices', function (Blueprint $table): void {
            $table->boolean('can_cover_retainer')->default(true);
            $table->boolean('can_cover_expenses')->default(true);
            $table->unsignedBigInteger('purchase_cancelled')->default(0);
            $table->unsignedBigInteger('credit_after_issue')->nullable();
            $table->string('credit_preview', 64)->nullable();
        });
        Schema::table('client_invoice_lines', function (Blueprint $table): void {
            $table->unsignedBigInteger('purchased_settlement')->default(0);
            $table->unsignedBigInteger('settled_net')->default(0);
            $table->unsignedBigInteger('settled_tax')->default(0);
        });
        Schema::create('account_credit_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->unsignedBigInteger('client_company_id');
            $table->char('currency', 3);
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedInteger('revision');
            $table->string('kind', 32);
            $table->string('lot', 90);
            $table->bigInteger('amount');
            $table->json('evidence');
            $table->timestamp('created_at');
            $table->foreign(['workspace_id', 'client_company_id'], 'credit_ws_company_fk')
                ->references(['workspace_id', 'id'])->on('client_companies')->restrictOnDelete();
            $table->foreign(['workspace_id', 'invoice_id'], 'credit_ws_invoice_fk')
                ->references(['workspace_id', 'id'])->on('client_invoices')->restrictOnDelete();
            $table->index(['workspace_id', 'client_company_id', 'currency', 'id'], 'credit_account_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_credit_events');
        Schema::table('client_invoice_lines', function (Blueprint $table): void {
            $table->dropColumn(['purchased_settlement', 'settled_net', 'settled_tax']);
        });
        Schema::table('client_invoices', function (Blueprint $table): void {
            $table->dropColumn(['can_cover_retainer', 'can_cover_expenses', 'purchase_cancelled', 'credit_after_issue', 'credit_preview']);
        });
    }
};
