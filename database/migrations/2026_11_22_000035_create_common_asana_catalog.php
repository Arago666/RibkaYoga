<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_common_catalog', function (Blueprint $table) {
            $table->unsignedSmallInteger('id')->primary();
            $table->foreignUuid('workspace_id')->unique()->constrained('workspaces')->restrictOnDelete();
            $table->foreignId('manager_user_id')->constrained('users')->restrictOnDelete();
        });

        Schema::table('catalog_asanas', function (Blueprint $table) {
            $table->boolean('superseded_starter')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('catalog_asanas', fn (Blueprint $table) => $table->dropColumn('superseded_starter'));
        Schema::dropIfExists('access_common_catalog');
    }
};
