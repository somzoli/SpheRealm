<?php

use App\Models\Agent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The last known answers of the agents, shown while they are not connected.
        Schema::create('agent_data', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(Agent::class)->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->longText('data');
            $table->timestamp('known_at');
            $table->unique(['agent_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_data');
    }
};
