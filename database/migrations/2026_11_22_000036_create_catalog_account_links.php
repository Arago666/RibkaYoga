<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_catalog_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recipient_user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('recipient_workspace_id')->unique()->constrained('workspaces')->restrictOnDelete();
            $table->foreignId('source_owner_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('source_workspace_id')->unique()->constrained('workspaces')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('access_catalog_link_codes', function (Blueprint $table) {
            $table->foreignId('recipient_user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('recipient_workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->char('code_hash', 64)->unique();
            $table->timestamp('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_catalog_link_codes');
        Schema::dropIfExists('access_catalog_links');
    }
};
