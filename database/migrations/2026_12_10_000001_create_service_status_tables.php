<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_status_checks', function (Blueprint $table) {
            $table->id();
            $table->string('service_key', 64)->index();
            $table->string('status', 40);
            $table->timestamp('checked_at')->index();
            $table->timestamps();
        });

        Schema::create('service_incidents', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('status', 40)->default('investigating');
            $table->string('impact', 40)->default('partial_outage');
            $table->json('affected_services')->nullable();
            $table->text('message')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_incidents');
        Schema::dropIfExists('service_status_checks');
    }
};
