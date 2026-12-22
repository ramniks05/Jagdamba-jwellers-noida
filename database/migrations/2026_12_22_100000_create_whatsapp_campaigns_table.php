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
        Schema::create('whatsapp_campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->uuid('uuid')->unique();
            $table->string('template', 120);
            $table->string('language', 20);
            $table->json('fields');
            $table->string('button', 500)->nullable();
            $table->json('filters')->nullable();
            $table->unsignedInteger('total')->default(0);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'created_at']);
        });

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->foreignId('whatsapp_campaign_id')->nullable()->after('sale_id')->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->after('whatsapp_campaign_id')->constrained()->nullOnDelete();
            $table->index(['whatsapp_campaign_id', 'status']);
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
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropIndex(['whatsapp_campaign_id', 'status']);
            $table->dropConstrainedForeignId('customer_id');
            $table->dropConstrainedForeignId('whatsapp_campaign_id');
        });

        Schema::dropIfExists('whatsapp_campaigns');
    }
};
