<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (['pastoral_visitations', 'visitations'] as $tableName) {
            if (Schema::hasTable($tableName)) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    if (! Schema::hasColumn($tableName, 'latitude')) {
                        $table->decimal('latitude', 10, 7)->nullable();
                    }
                    if (! Schema::hasColumn($tableName, 'longitude')) {
                        $table->decimal('longitude', 10, 7)->nullable();
                    }
                    if (! Schema::hasColumn($tableName, 'location_accuracy')) {
                        $table->float('location_accuracy')->nullable();
                    }
                });
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['pastoral_visitations', 'visitations'] as $tableName) {
            if (Schema::hasTable($tableName)) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    $dropColumns = [];
                    foreach (['latitude', 'longitude', 'location_accuracy'] as $col) {
                        if (Schema::hasColumn($tableName, $col)) {
                            $dropColumns[] = $col;
                        }
                    }
                    if ($dropColumns !== []) {
                        $table->dropColumn($dropColumns);
                    }
                });
            }
        }
    }
};
