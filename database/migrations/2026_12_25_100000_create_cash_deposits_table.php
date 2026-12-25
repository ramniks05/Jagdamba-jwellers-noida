<?php

use App\Models\Company;
use App\Services\Access\AccessProvisioner;
use App\Support\CompanyContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_deposits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->uuid('uuid')->unique();
            $table->date('deposited_on');
            $table->decimal('amount', 14, 2);
            $table->string('bank', 120);
            $table->string('reference', 80)->nullable();
            $table->string('note', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'deposited_on']);
        });

        $access = app(AccessProvisioner::class);
        $context = app(CompanyContext::class);

        foreach (Company::query()->orderBy('id')->get() as $company) {
            $context->set($company);
            $access->syncSystemRoles($company);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_deposits');
    }
};
