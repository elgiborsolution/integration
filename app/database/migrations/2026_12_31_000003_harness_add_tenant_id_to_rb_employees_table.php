<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Harness: tenant column for report-builder's schedule tenant test (custom SQL `:tenant_id` server parameter).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rb_employees', fn (Blueprint $t) => $t->unsignedBigInteger('tenant_id')->nullable());
    }
};
