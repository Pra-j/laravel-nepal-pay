<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nepal_pay_payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('gateway', 32);
            $table->boolean('livemode');
            $table->unsignedBigInteger('amount');
            $table->string('status', 32);
            $table->string('description');
            $table->nullableMorphs('payable');
            $table->string('gateway_token')->nullable();
            $table->string('gateway_transaction_id')->nullable();
            $table->text('success_url')->nullable();
            $table->text('failure_url')->nullable();
            $table->json('meta')->nullable();
            $table->json('gateway_response')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('completion_dispatched_at')->nullable();
            $table->timestamp('amount_mismatch_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->unique(['gateway', 'gateway_token']);
            // One gateway transaction can never settle two payments.
            $table->unique(['gateway', 'gateway_transaction_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nepal_pay_payments');
    }
};
