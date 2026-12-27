<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Harness: approval-flow's SharedDbTenantResolver reads users.tenant_id (host-app responsibility).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->string('tenant_id')->nullable());
    }
};
