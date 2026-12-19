<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->string('guid')->nullable()->unique();
            $table->string('hostname')->nullable();
            $table->unsignedInteger('port')->nullable();
            // Addresses of domain computers change and are reused (DHCP, stale DNS).
            $table->dropUnique(['ip']);
            $table->string('ip')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->dropUnique(['guid']);
            $table->dropColumn(['guid', 'hostname', 'port']);
        });
    }
};
