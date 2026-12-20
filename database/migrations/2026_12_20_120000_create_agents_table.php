<?php

use App\Models\Client;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->timestamps();
            $table->foreignIdFor(Client::class)->unique()->constrained()->cascadeOnDelete();
            $table->text('secret');
            $table->string('target');
            $table->string('hostname');
            $table->string('os')->nullable();
            $table->string('version')->nullable();
            $table->string('python')->nullable();
            $table->string('problem', 1000)->nullable();
            $table->boolean('update_requested')->default(false);
            $table->timestamp('seen_at')->nullable();
        });

        Schema::create('agent_enrollments', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
            $table->string('token')->unique();
            $table->foreignIdFor(Client::class)->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('uses');
            $table->timestamp('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_enrollments');
        Schema::dropIfExists('agents');
    }
};
