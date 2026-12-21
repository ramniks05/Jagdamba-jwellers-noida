<?php

use App\Models\Company;
use App\Services\Access\AccessProvisioner;
use App\Support\CompanyContext;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Gives the locked roles the new "Delete gold schemes" permission on shops that already exist.
     */
    public function up(): void
    {
        $access = app(AccessProvisioner::class);
        $context = app(CompanyContext::class);

        foreach (Company::query()->orderBy('id')->get() as $company) {
            $context->set($company);
            $access->syncSystemRoles($company);
        }
    }

    public function down(): void
    {
        //
    }
};
