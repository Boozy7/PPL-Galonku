<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('depot_id')->constrained('users')->nullOnDelete();
        });

        Schema::table('depots', function (Blueprint $table) {
            $table->boolean('is_rejected')->default(false)->after('is_approved');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });

        Schema::table('depots', function (Blueprint $table) {
            $table->dropColumn('is_rejected');
        });
    }
};
